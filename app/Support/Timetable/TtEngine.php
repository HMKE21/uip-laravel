<?php

namespace App\Support\Timetable;

/**
 * محرك القواعد (نقي — مفيهوش DB). بياخد قايمة حصص + سياق ويرجّع مخالفات.
 * الأداء: التعارضات بتتفحص جوه buckets (يوم+قاعة / يوم+دكتور / يوم+دفعة) فالتكلفة قريبة من الخطي حتى لآلاف الحصص.
 * إضافة قاعدة جديدة = دالة جديدة هنا + سطر في TtRuleSet::DEFAULTS (من غير تغيير DB).
 */
final class TtEngine
{
    public function __construct(private TtContext $ctx)
    {
    }

    /** @param array<int,TtSession> $sessions @return array<int,TtViolation> مرتّبة حسب الشدّة */
    public function evaluate(array $sessions): array
    {
        $sessions = array_values($sessions);
        $out = [];
        foreach ($sessions as $s) {
            foreach ($this->single($s) as $v) {
                $out[] = $v;
            }
        }
        foreach ($this->pairwise($sessions) as $v) {
            $out[] = $v;
        }
        foreach ($this->loads($sessions) as $v) {
            $out[] = $v;
        }
        $out = $this->dedupe($out);
        usort($out, fn (TtViolation $a, $b) => [TtViolation::RANK[$a->severity], $a->rule, $a->fingerprint()] <=> [TtViolation::RANK[$b->severity], $b->rule, $b->fingerprint()]);
        return $out;
    }

    /** مخالفات حصة معيّنة فقط مقابل باقي الحصص (للجدولة التلقائية والسحب والإفلات). */
    public function violationsFor(TtSession $cand, array $others): array
    {
        $subset = [$cand];
        foreach ($others as $o) {
            if ($o->id !== $cand->id && $o->day === $cand->day) {
                $subset[] = $o;
            }
        }
        return array_values(array_filter($this->evaluate($subset), fn (TtViolation $v) => $v->involves($cand->id)));
    }

    /** المخالفات الجديدة بعد تغيير (مقارنة بالبصمة). */
    public function introduced(array $before, array $after): array
    {
        $seen = [];
        foreach ($before as $v) {
            $seen[$v->fingerprint()] = true;
        }
        return array_values(array_filter($after, fn (TtViolation $v) => !isset($seen[$v->fingerprint()])));
    }

    public function blocking(array $violations): array
    {
        return array_values(array_filter($violations, fn (TtViolation $v) => $v->severity === 'block'));
    }

    // ------------------------------------------------------------------ helpers

    private function make(string $rule, array $ids, string $ar, string $en, array $meta = [], array $sessions = []): ?TtViolation
    {
        if (!$this->ctx->rules->enabled($rule)) {
            return null;
        }
        $sev = $this->ctx->rules->severity($rule);
        $ack = false;
        if ($sessions && $sev !== 'info') {
            $ack = true;
            foreach ($sessions as $s) {
                if (!$s->acked($rule)) {
                    $ack = false;
                    break;
                }
            }
            if ($ack) {
                $sev = 'info';
            }
        }
        return new TtViolation($rule, $sev, $ids, $ar, $en, $meta, $ack);
    }

    private function dedupe(array $vs): array
    {
        $m = [];
        foreach ($vs as $v) {
            if ($v) {
                $m[$v->fingerprint()] = $v;
            }
        }
        return array_values($m);
    }

    private function lbl(TtSession $s): string
    {
        return $s->label !== '' ? $s->label : ('#' . $s->id);
    }

    // ------------------------------------------------------------------ single-session rules

    /** @return array<int,TtViolation> */
    private function single(TtSession $s): array
    {
        $r = $this->ctx->rules;
        $o = [];
        $L = $this->lbl($s);

        if ($r->enabled('outside_window')) {
            $ds = TtSession::minutes((string) $r->param('outside_window', 'day_start', '09:00'));
            $de = TtSession::minutes((string) $r->param('outside_window', 'day_end', '15:00'));
            $days = (array) $r->param('outside_window', 'study_days', [6, 7, 1, 2, 3, 4]);
            if (!in_array($s->day, array_map('intval', $days), true)) {
                $o[] = $this->make('outside_window', [$s->id], "$L: يوم غير دراسي", "$L: not a study day", ['fp' => 'day'], [$s]);
            } elseif ($s->start < $ds || $s->end > $de) {
                $o[] = $this->make('outside_window', [$s->id], "$L: خارج نافذة الدراسة (" . TtSession::hm($ds) . '–' . TtSession::hm($de) . ')', "$L: outside study window", ['fp' => 'time'], [$s]);
            }
        }

        if ($r->enabled('duration')) {
            $d = $s->duration();
            $min = (int) $r->param('duration', 'min', 30);
            $max = (int) $r->param('duration', 'max', 240);
            if ($d <= 0 || $d < $min || $d > $max) {
                $o[] = $this->make('duration', [$s->id], "$L: مدة الحصة {$d} دقيقة خارج المسموح ($min–$max)", "$L: duration {$d}m not within $min–$max", [], [$s]);
            }
        }

        // قاعة
        $room = $this->ctx->room($s->roomId);
        if ($s->roomKey() === null) {
            $o[] = $this->make('no_room', [$s->id], "$L: بدون قاعة", "$L: no room", [], [$s]);
        }
        if ($room) {
            if (!$room->active) {
                $o[] = $this->make('room_inactive', [$s->id], "$L: القاعة {$room->code} غير مفعّلة", "$L: room {$room->code} is inactive", [], [$s]);
            }
            if ($s->size > 0 && $room->capacity > 0) {
                $slack = (int) $r->param('room_capacity', 'slack_pct', 0);
                $cap = (int) floor($room->capacity * (100 + $slack) / 100);
                if ($s->size > $cap) {
                    $o[] = $this->make('room_capacity', [$s->id], "$L: العدد {$s->size} أكبر من سعة {$room->code} ({$room->capacity})", "$L: {$s->size} students exceed {$room->code} capacity ({$room->capacity})", ['size' => $s->size, 'capacity' => $room->capacity], [$s]);
                }
            }
            if (!$this->kindFits($s->kind, $room->kind)) {
                $o[] = $this->make('room_kind', [$s->id], "$L: {$room->code} ({$room->kind}) لا تناسب حصة {$s->kind}", "$L: {$room->code} ({$room->kind}) unsuited for {$s->kind}", [], [$s]);
            }
            if ($room->facultyId && $s->facultyId && $room->facultyId !== $s->facultyId) {
                $o[] = $this->make('room_faculty', [$s->id], "$L: القاعة {$room->code} تابعة لكلية أخرى", "$L: room {$room->code} belongs to another faculty", [], [$s]);
            }
        }

        if ($s->staffId === null) {
            $o[] = $this->make('no_staff', [$s->id], "$L: بدون دكتور", "$L: no instructor", [], [$s]);
        }

        // blackouts + availability
        if ($r->enabled('blackout')) {
            foreach ($this->ctx->blackouts as $i => $b) {
                if (!$this->blackoutHits($b, $s)) {
                    continue;
                }
                $o[] = $this->make('blackout', [$s->id], "$L: يقع في فترة ممنوعة ({$b['label']})", "$L: falls in blackout ({$b['label']})", ['fp' => 'b' . $i], [$s]);
            }
        }
        if ($r->enabled('staff_unavailable') && $s->staffId) {
            foreach ($this->ctx->availability[$s->staffId] ?? [] as $i => $a) {
                if (($a['kind'] ?? '') !== 'unavailable' || (int) $a['day'] !== $s->day) {
                    continue;
                }
                if ($s->start < (int) $a['end'] && $s->end > (int) $a['start'] && TtSession::datesIntersect($s->from, $s->to, $a['from'] ?? null, $a['to'] ?? null)) {
                    $o[] = $this->make('staff_unavailable', [$s->id], "$L: الدكتور غير متاح في هذا الوقت", "$L: instructor unavailable then", ['fp' => 'a' . $i], [$s]);
                }
            }
        }
        return array_values(array_filter($o));
    }

    private function kindFits(string $sessionKind, string $roomKind): bool
    {
        if ($roomKind === 'other') {
            return true;
        }
        return match ($sessionKind) {
            'lab' => in_array($roomKind, ['lab', 'computer_lab', 'studio'], true),
            'lecture' => in_array($roomKind, ['lecture_hall', 'classroom'], true),
            default => !in_array($roomKind, ['lab', 'computer_lab'], true),
        };
    }

    private function blackoutHits(array $b, TtSession $s): bool
    {
        $t = $b['scope_type'] ?? 'university';
        $sid = isset($b['scope_id']) ? (int) $b['scope_id'] : null;
        if ($t === 'faculty' && $sid && $s->facultyId !== $sid) {
            return false;
        }
        if ($t === 'room' && (!$sid || $s->roomId !== $sid)) {
            return false;
        }
        if ($t === 'staff' && (!$sid || $s->staffId !== $sid)) {
            return false;
        }
        if (!empty($b['day']) && (int) $b['day'] !== $s->day) {
            return false;
        }
        if (isset($b['start'], $b['end']) && $b['start'] !== null && $b['end'] !== null) {
            if (!($s->start < (int) $b['end'] && $s->end > (int) $b['start'])) {
                return false;
            }
        }
        return TtSession::datesIntersect($s->from, $s->to, $b['from'] ?? null, $b['to'] ?? null);
    }

    // ------------------------------------------------------------------ pairwise (bucketed)

    /** @return array<int,TtViolation> */
    private function pairwise(array $sessions): array
    {
        $r = $this->ctx->rules;
        $buckets = ['room' => [], 'staff' => [], 'cohort' => []];
        foreach ($sessions as $s) {
            if ($r->enabled('room_conflict') && ($k = $s->roomKey())) {
                $buckets['room'][$s->day . '|' . $k][] = $s;
            }
            if ($r->enabled('staff_conflict') && $s->staffId) {
                $buckets['staff'][$s->day . '|' . $s->staffId][] = $s;
            }
            if ($r->enabled('cohort_conflict') && ($k = $s->cohortKey())) {
                $buckets['cohort'][$s->day . '|' . $k][] = $s;
            }
        }
        $o = [];
        foreach (['room' => 'room_conflict', 'staff' => 'staff_conflict', 'cohort' => 'cohort_conflict'] as $kind => $rule) {
            foreach ($buckets[$kind] as $list) {
                $n = count($list);
                if ($n < 2) {
                    continue;
                }
                usort($list, fn ($a, $b) => $a->start <=> $b->start);
                for ($i = 0; $i < $n; $i++) {
                    for ($j = $i + 1; $j < $n; $j++) {
                        if ($list[$j]->start >= $list[$i]->end) {
                            break; // مرتّبة بالبداية: الباقي كله بعد نهاية i
                        }
                        $a = $list[$i];
                        $b = $list[$j];
                        if (!$a->overlaps($b) || $a->sharesJoint($b)) {
                            continue;
                        }
                        if ($kind === 'cohort') {
                            if (!$a->groupCompatible($b) || !$a->departmentCompatible($b)) {
                                continue;
                            }
                            if ($a->courseId === $b->courseId && $a->kind === $b->kind && $a->groupKey !== null && $b->groupKey !== null && $a->groupId !== $b->groupId) {
                                // مجموعتين مختلفتين لنفس المادة بنفس الرقم = نفس الدفعة مش بتتقابل
                                continue;
                            }
                        }
                        $A = $this->lbl($a);
                        $B = $this->lbl($b);
                        $when = $a->range() . ' / ' . $b->range();
                        [$ar, $en] = match ($kind) {
                            'room' => ["تعارض قاعة بين $A و$B ($when)", "Room clash between $A and $B ($when)"],
                            'staff' => ["تعارض دكتور بين $A و$B ($when)", "Instructor clash between $A and $B ($when)"],
                            default => ["تعارض دفعة بين $A و$B ($when)", "Cohort clash between $A and $B ($when)"],
                        };
                        $o[] = $this->make($rule, [$a->id, $b->id], $ar, $en, ['day' => $a->day], [$a, $b]);
                    }
                }
            }
        }
        return array_values(array_filter($o));
    }

    // ------------------------------------------------------------------ load / gap / turnover

    /** @return array<int,TtViolation> */
    private function loads(array $sessions): array
    {
        $r = $this->ctx->rules;
        $o = [];

        if ($r->enabled('staff_daily_load')) {
            $max = (int) $r->param('staff_daily_load', 'max_minutes', 360);
            $maxN = (int) $r->param('staff_daily_load', 'max_sessions', 5);
            $by = [];
            foreach ($sessions as $s) {
                if ($s->staffId) {
                    $by[$s->staffId . '|' . $s->day][] = $s;
                }
            }
            foreach ($by as $list) {
                $mins = $this->unionMinutes($list);
                if (($max > 0 && $mins > $max) || ($maxN > 0 && count($list) > $maxN)) {
                    $ids = array_map(fn ($x) => $x->id, $list);
                    $o[] = $this->make('staff_daily_load', $ids, "حمل الدكتور في يوم {$list[0]->day}: {$mins} دقيقة / " . count($list) . ' حصص', "Instructor load day {$list[0]->day}: {$mins}m / " . count($list) . ' sessions', ['fp' => 'st' . $list[0]->staffId . 'd' . $list[0]->day], $list);
                }
            }
        }

        if ($r->enabled('cohort_daily_load') || $r->enabled('cohort_gap')) {
            $max = (int) $r->param('cohort_daily_load', 'max_minutes', 420);
            $gapMax = (int) $r->param('cohort_gap', 'max_gap', 120);
            $by = [];
            foreach ($sessions as $s) {
                if ($k = $s->cohortKey()) {
                    $by[$k . '|' . ($s->groupKey ?? '*') . '|' . $s->day][] = $s;
                }
            }
            foreach ($by as $key => $list) {
                // المجموعة "*" (كل المجموعات) بتتحسب مع كل مجموعة — نكتفي بتجميع نفس المفتاح (تقريب مقصود).
                $ids = array_map(fn ($x) => $x->id, $list);
                $mins = $this->unionMinutes($list);
                if ($r->enabled('cohort_daily_load') && $max > 0 && $mins > $max) {
                    $o[] = $this->make('cohort_daily_load', $ids, "حمل الدفعة اليومي {$mins} دقيقة (الحد $max)", "Cohort daily load {$mins}m (limit $max)", ['fp' => 'c' . $key], $list);
                }
                if ($r->enabled('cohort_gap') && $gapMax > 0) {
                    usort($list, fn ($a, $b) => $a->start <=> $b->start);
                    $reach = $list[0]->end;
                    for ($i = 1, $n = count($list); $i < $n; $i++) {
                        $gap = $list[$i]->start - $reach;
                        if ($gap > $gapMax) {
                            $o[] = $this->make('cohort_gap', [$list[$i - 1]->id, $list[$i]->id], "فجوة {$gap} دقيقة بين حصص الدفعة", "{$gap}m gap between cohort sessions", ['gap' => $gap], []);
                        }
                        $reach = max($reach, $list[$i]->end);
                    }
                }
            }
        }

        if ($r->enabled('turnover')) {
            $min = (int) $r->param('turnover', 'min_minutes', 10);
            $by = [];
            foreach ($sessions as $s) {
                if ($k = $s->roomKey()) {
                    $by['r|' . $s->day . '|' . $k][] = $s;
                }
                if ($s->staffId) {
                    $by['s|' . $s->day . '|' . $s->staffId][] = $s;
                }
            }
            foreach ($by as $key => $list) {
                usort($list, fn ($a, $b) => $a->start <=> $b->start);
                for ($i = 1, $n = count($list); $i < $n; $i++) {
                    $gap = $list[$i]->start - $list[$i - 1]->end;
                    if ($gap >= 0 && $gap < $min && !$list[$i]->sharesJoint($list[$i - 1])) {
                        $o[] = $this->make('turnover', [$list[$i - 1]->id, $list[$i]->id], "الفاصل بين حصتين {$gap} دقيقة فقط (الحد $min)", "Only {$gap}m between sessions (min $min)", ['fp' => $key], [$list[$i - 1], $list[$i]]);
                    }
                }
            }
        }
        return array_values(array_filter($o));
    }

    /** مجموع الدقايق بعد دمج المتداخل (عشان تعارض مثلًا مايتحسبش مرتين). */
    private function unionMinutes(array $list): int
    {
        usort($list, fn ($a, $b) => $a->start <=> $b->start);
        $sum = 0;
        $curS = null;
        $curE = null;
        foreach ($list as $s) {
            if ($curS === null) {
                [$curS, $curE] = [$s->start, $s->end];
            } elseif ($s->start <= $curE) {
                $curE = max($curE, $s->end);
            } else {
                $sum += $curE - $curS;
                [$curS, $curE] = [$s->start, $s->end];
            }
        }
        return $sum + ($curS === null ? 0 : $curE - $curS);
    }
}
