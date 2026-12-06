<?php

namespace App\Support\Timetable;

/**
 * جدولة تلقائية (نقية): بتحط حصص "طلبات" (start=0, end=المدة, day=0) على شبكة أسبوعية من غير ما تكسر أي قاعدة block،
 * وبتفضّل أقل تحذيرات + أقل فجوات + توزيع الأيام. حتمية (deterministic) — نفس المدخلات = نفس الناتج.
 * الأداء: فهرس (يوم+قاعة/دكتور/دفعة) بيجيب الحصص المتأثرة بس وبعدين المحرك يقيّم المجموعة الصغيرة دي.
 */
final class TtScheduler
{
    public function __construct(private TtContext $ctx, private int $step = 30)
    {
    }

    /**
     * @param array<int,TtSession> $fixed حصص ثابتة موجودة (بتتحط كما هي)
     * @param array<int,TtSession> $requests حصص عايزة تتحط (duration = end-start، start/day تتجاهل)
     * @return array{placed:array<int,TtSession>, unplaced:array<int,array{id:string,reason:string}>}
     */
    public function run(array $fixed, array $requests): array
    {
        $engine = new TtEngine($this->ctx);
        $index = [];
        $add = function (TtSession $s) use (&$index) {
            foreach ($this->keys($s) as $k) {
                $index[$k][$s->id] = $s;
            }
        };
        foreach ($fixed as $f) {
            $add($f);
        }

        $ds = TtSession::minutes((string) $this->ctx->rules->param('outside_window', 'day_start', '09:00'));
        $de = TtSession::minutes((string) $this->ctx->rules->param('outside_window', 'day_end', '15:00'));
        $days = array_map('intval', (array) $this->ctx->rules->param('outside_window', 'study_days', [6, 7, 1, 2, 3, 4]));

        // الأصعب الأول: مدة أطول، عدد أكبر، معمل، وبعدين id للثبات.
        usort($requests, function (TtSession $a, TtSession $b) {
            return [$b->kind === 'lab' ? 1 : 0, $b->size, $b->duration(), $a->id] <=> [$a->kind === 'lab' ? 1 : 0, $a->size, $a->duration(), $b->id];
        });

        $dayLoad = array_fill_keys($days, 0);
        $placed = [];
        $unplaced = [];
        foreach ($requests as $req) {
            $dur = $req->duration();
            if ($dur <= 0) {
                $unplaced[] = ['id' => $req->id, 'reason' => 'duration'];
                continue;
            }
            $best = null;
            $bestScore = PHP_INT_MAX;
            $rooms = $req->roomId ? [$this->ctx->room($req->roomId)] : $this->candidateRooms($req);
            if (!$rooms || $rooms[0] === null) {
                $rooms = [null];
            }
            $dayOrder = $days;
            usort($dayOrder, fn ($a, $b) => [$dayLoad[$a], $a] <=> [$dayLoad[$b], $b]);
            foreach ($dayOrder as $d) {
                for ($st = $ds; $st + $dur <= $de; $st += $this->step) {
                    foreach ($rooms as $room) {
                        $c = clone $req;
                        $c->day = $d;
                        $c->start = $st;
                        $c->end = $st + $dur;
                        if ($room) {
                            $c->roomId = $room->id;
                        }
                        $subset = [];
                        foreach ($this->keys($c) as $k) {
                            foreach ($index[$k] ?? [] as $o) {
                                $subset[$o->id] = $o;
                            }
                        }
                        $vs = $engine->violationsFor($c, array_values($subset));
                        $score = $dayLoad[$d] * 2 + intdiv($st - $ds, $this->step);
                        $bad = false;
                        foreach ($vs as $v) {
                            if ($v->severity === 'block') {
                                $bad = true;
                                break;
                            }
                            $score += $v->severity === 'warn' ? 1000 : 10;
                        }
                        if ($bad) {
                            continue;
                        }
                        if ($room) {
                            $score += max(0, $room->capacity - $req->size); // أصغر قاعة مناسبة
                        }
                        if ($score < $bestScore) {
                            $bestScore = $score;
                            $best = $c;
                        }
                    }
                }
            }
            if ($best) {
                $placed[] = $best;
                $add($best);
                $dayLoad[$best->day] += $dur;
            } else {
                $unplaced[] = ['id' => $req->id, 'reason' => 'no_slot'];
            }
        }
        usort($placed, fn ($a, $b) => strcmp($a->id, $b->id));
        return ['placed' => $placed, 'unplaced' => $unplaced];
    }

    /** @return array<int,string> مفاتيح الفهرس للحصة */
    private function keys(TtSession $s): array
    {
        $k = [];
        if ($s->roomKey()) {
            $k[] = 'r|' . $s->day . '|' . $s->roomKey();
        }
        if ($s->staffId) {
            $k[] = 's|' . $s->day . '|' . $s->staffId;
        }
        if ($s->cohortKey()) {
            $k[] = 'c|' . $s->day . '|' . $s->cohortKey();
        }
        return $k;
    }

    /** @return array<int,TtRoom> قاعات مناسبة (نوع + سعة + كلية) من الأصغر للأكبر. */
    private function candidateRooms(TtSession $s): array
    {
        $out = [];
        foreach ($this->ctx->rooms as $r) {
            if (!$r->active || ($r->capacity > 0 && $s->size > $r->capacity)) {
                continue;
            }
            if ($r->facultyId && $s->facultyId && $r->facultyId !== $s->facultyId) {
                continue;
            }
            $ok = match ($s->kind) {
                'lab' => in_array($r->kind, ['lab', 'computer_lab', 'studio', 'other'], true),
                'lecture' => in_array($r->kind, ['lecture_hall', 'classroom', 'other'], true),
                default => !in_array($r->kind, ['lab', 'computer_lab'], true),
            };
            if ($ok) {
                $out[] = $r;
            }
        }
        usort($out, fn ($a, $b) => [$a->capacity, $a->id] <=> [$b->capacity, $b->id]);
        return $out;
    }
}
