<?php

namespace App\Services;

use App\Support\Timetable\TtContext;
use App\Support\Timetable\TtEngine;
use App\Support\Timetable\TtRoom;
use App\Support\Timetable\TtRuleSet;
use App\Support\Timetable\TtScheduler;
use App\Support\Timetable\TtSession;
use App\Support\Timetable\TtViolation;
use Illuminate\Support\Facades\DB;

/**
 * مخطّط الجداول — الطبقة اللي بتربط المحرك النقي (App\Support\Timetable) بالـ DB.
 *
 *  - الجدول الحي (course_sessions) مبيتلمسش غير عند النشر؛ كل التعديلات بتتسجّل في مسودة (change-set) وبتتعاين قبل النشر.
 *  - النشر: لقطة قبل التغيير + فحص تعارض تعديلات (version) + منع أي مخالفة block + سجل تدقيق، والتراجع بيرجّع اللقطة.
 *  - الصلاحيات: الجامعة (كل الكليات) والكلية (كليتها بس). باقي الأدوار مالهاش وصول للمخطّط.
 */
class TimetablePlannerService
{
    public const DRAFT_STATUSES = ['draft', 'review', 'approved', 'rejected', 'published', 'archived'];

    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function fail(string $l, string $ar, string $en, int $code = 422, $data = null): array
    {
        return ['success' => false, 'message' => $this->ar($l) ? $ar : $en, 'code' => $code, 'data' => $data];
    }

    private function ok($data = null, string $msg = 'OK'): array
    {
        return ['success' => true, 'data' => $data, 'message' => $msg];
    }

    private function allowed(array $scope): bool
    {
        return in_array($scope['role'] ?? '', ['university', 'faculty'], true) && !empty($scope['universityId'])
            && (($scope['role'] === 'university') || !empty($scope['facultyId']));
    }

    private function denied(string $l): array
    {
        return $this->fail($l, 'غير مسموح لك بإدارة الجداول.', 'You are not allowed to manage timetables.', 403);
    }

    /** الكلية اللي المستخدم مقيّد بيها (null = الجامعة كلها). */
    private function lockedFaculty(array $scope): ?int
    {
        return $scope['role'] === 'faculty' ? (int) $scope['facultyId'] : null;
    }

    // ------------------------------------------------------------------ rules

    public function ruleSet(array $scope, ?int $facultyId = null): TtRuleSet
    {
        $fid = $facultyId ?: $this->lockedFaculty($scope);
        $set = new TtRuleSet();
        // 1) نافذة الدراسة القديمة (timetable_settings) كأساس — عشان الإعدادات الحالية تفضل شغّالة.
        $win = app(TimetableSettingsService::class)->effective($fid, (int) $scope['universityId']);
        $set->apply([
            ['code' => 'outside_window', 'params' => ['day_start' => $win['day_start'], 'day_end' => $win['day_end'], 'study_days' => $win['study_days']]],
            ['code' => 'duration', 'params' => ['min' => $win['min_minutes'], 'max' => $win['max_minutes']]],
        ]);
        // 2) تخصيص الجامعة ثم الكلية (الأخص يكسب).
        $set->apply(DB::table('timetable_rules')->where('scope_type', 'university')->where('scope_id', $scope['universityId'])->get()->map(fn ($r) => $this->ruleRow($r)));
        if ($fid) {
            $set->apply(DB::table('timetable_rules')->where('scope_type', 'faculty')->where('scope_id', $fid)->get()->map(fn ($r) => $this->ruleRow($r)));
        }
        return $set;
    }

    private function ruleRow(object $r): array
    {
        return ['code' => $r->code, 'enabled' => (bool) $r->enabled, 'severity' => $r->severity, 'params' => $r->params ? (json_decode($r->params, true) ?: []) : []];
    }

    public function rulesShow(array $scope, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        return $this->ok(['rules' => $this->ruleSet($scope)->toArray(), 'level' => $scope['role']]);
    }

    /** $d['rules'] = [{code, enabled?, severity?, params?, reset?}] — reset=true يمسح الـ override ويرجّع الميراث. */
    public function rulesSave(array $scope, array $d, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $type = $scope['role'] === 'faculty' ? 'faculty' : 'university';
        $sid = $type === 'faculty' ? (int) $scope['facultyId'] : (int) $scope['universityId'];
        $n = 0;
        DB::transaction(function () use ($d, $type, $sid, $scope, &$n) {
            foreach ((array) ($d['rules'] ?? []) as $r) {
                $code = (string) ($r['code'] ?? '');
                if (!isset(TtRuleSet::DEFAULTS[$code])) {
                    continue;
                }
                $key = ['scope_type' => $type, 'scope_id' => $sid, 'code' => $code];
                if (!empty($r['reset'])) {
                    DB::table('timetable_rules')->where($key)->delete();
                } else {
                    $sev = in_array($r['severity'] ?? null, TtRuleSet::SEVERITIES, true) ? $r['severity'] : null;
                    $params = isset($r['params']) && is_array($r['params']) ? array_intersect_key($r['params'], TtRuleSet::DEFAULTS[$code]['params']) : null;
                    DB::table('timetable_rules')->updateOrInsert($key, [
                        'enabled' => array_key_exists('enabled', $r) ? (bool) $r['enabled'] : true,
                        'severity' => $sev, 'params' => $params ? json_encode($params) : null,
                        'updated_by_user_id' => $scope['userId'], 'updated_at' => now(), 'created_at' => now(),
                    ]);
                }
                $n++;
            }
        });
        $this->audit($scope, 'rules.save', null, null, ['count' => $n]);
        return $this->rulesShow($scope, $l);
    }

    // ------------------------------------------------------------------ rooms / buildings / blackouts / availability

    public function roomsList(array $scope, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $rooms = DB::table('campus_rooms')->where('university_id', $scope['universityId'])
            ->when($this->lockedFaculty($scope), fn ($q, $f) => $q->where(fn ($w) => $w->whereNull('faculty_id')->orWhere('faculty_id', $f)))
            ->orderBy('code')->get()->map(fn ($r) => $this->roomOut($r))->all();
        $buildings = DB::table('campus_buildings')->where('university_id', $scope['universityId'])->orderBy('code')->get()->all();
        return $this->ok(['rooms' => $rooms, 'buildings' => $buildings, 'kinds' => TtRoom::KINDS]);
    }

    private function roomOut(object $r): array
    {
        return ['id' => (int) $r->id, 'code' => $r->code, 'name_ar' => $r->name_ar, 'name_en' => $r->name_en, 'building_id' => $r->building_id ? (int) $r->building_id : null,
            'kind' => $r->kind, 'capacity' => (int) $r->capacity, 'floor' => $r->floor, 'features' => $r->features ? json_decode($r->features, true) : [],
            'faculty_id' => $r->faculty_id ? (int) $r->faculty_id : null, 'active' => (bool) $r->active, 'notes' => $r->notes];
    }

    public function roomSave(array $scope, ?int $id, array $d, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $fac = $this->lockedFaculty($scope);
        $row = [
            'code' => trim((string) ($d['code'] ?? '')), 'name_ar' => trim((string) ($d['name_ar'] ?? $d['code'] ?? '')),
            'name_en' => $d['name_en'] ?? null, 'building_id' => $d['building_id'] ?? null,
            'kind' => in_array($d['kind'] ?? 'classroom', TtRoom::KINDS, true) ? ($d['kind'] ?? 'classroom') : 'classroom',
            'capacity' => max(0, (int) ($d['capacity'] ?? 0)), 'floor' => $d['floor'] ?? null,
            'features' => isset($d['features']) ? json_encode(array_values((array) $d['features'])) : null,
            'faculty_id' => $fac ?: ($d['faculty_id'] ?? null), 'active' => (bool) ($d['active'] ?? true), 'notes' => $d['notes'] ?? null,
            'updated_at' => now(),
        ];
        if ($row['code'] === '') {
            return $this->fail($l, 'كود القاعة مطلوب.', 'Room code is required.');
        }
        $dup = DB::table('campus_rooms')->where('university_id', $scope['universityId'])->where('code', $row['code'])->when($id, fn ($q) => $q->where('id', '!=', $id))->exists();
        if ($dup) {
            return $this->fail($l, 'كود القاعة مستخدم قبل كده.', 'Room code already exists.', 409);
        }
        if ($id) {
            $cur = DB::table('campus_rooms')->where('id', $id)->where('university_id', $scope['universityId'])->first();
            if (!$cur || ($fac && $cur->faculty_id && (int) $cur->faculty_id !== $fac)) {
                return $this->fail($l, 'القاعة غير موجودة.', 'Room not found.', 404);
            }
            DB::table('campus_rooms')->where('id', $id)->update($row);
        } else {
            $id = DB::table('campus_rooms')->insertGetId($row + ['university_id' => $scope['universityId'], 'created_at' => now()]);
        }
        $this->audit($scope, 'room.save', null, null, ['room_id' => $id]);
        return $this->ok($this->roomOut(DB::table('campus_rooms')->find($id)));
    }

    public function roomDelete(array $scope, int $id, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $r = DB::table('campus_rooms')->where('id', $id)->where('university_id', $scope['universityId'])->first();
        if (!$r) {
            return $this->fail($l, 'القاعة غير موجودة.', 'Room not found.', 404);
        }
        if (DB::table('course_sessions')->where('room_id', $id)->exists()) {
            DB::table('campus_rooms')->where('id', $id)->update(['active' => false]); // مستخدمة: نعطّلها بدل المسح
            return $this->ok(['deactivated' => true], 'deactivated');
        }
        DB::table('campus_rooms')->where('id', $id)->delete();
        $this->audit($scope, 'room.delete', null, null, ['room_id' => $id]);
        return $this->ok(['deleted' => true]);
    }

    public function blackoutsList(array $scope, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        return $this->ok(DB::table('timetable_blackouts')->where('university_id', $scope['universityId'])
            ->when($this->lockedFaculty($scope), fn ($q, $f) => $q->where(fn ($w) => $w->where('scope_type', 'university')->orWhere(fn ($x) => $x->where('scope_type', 'faculty')->where('scope_id', $f))->orWhereIn('scope_type', ['room', 'staff'])))
            ->orderByDesc('id')->get()->all());
    }

    public function blackoutSave(array $scope, ?int $id, array $d, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $type = in_array($d['scope_type'] ?? 'university', ['university', 'faculty', 'room', 'staff'], true) ? ($d['scope_type'] ?? 'university') : 'university';
        $sid = $d['scope_id'] ?? null;
        if ($scope['role'] === 'faculty') {
            if ($type === 'university') {
                return $this->fail($l, 'الكلية مش بتقدر تضيف فترة ممنوعة على مستوى الجامعة.', 'Faculties cannot add university-wide blackouts.', 403);
            }
            if ($type === 'faculty') {
                $sid = (int) $scope['facultyId'];
            }
        }
        $row = ['scope_type' => $type, 'scope_id' => $type === 'university' ? null : $sid, 'label' => mb_substr(trim((string) ($d['label'] ?? '')), 0, 160) ?: 'Blackout',
            'day_of_week' => !empty($d['day_of_week']) ? (int) $d['day_of_week'] : null,
            'start_time' => $d['start_time'] ?? null, 'end_time' => $d['end_time'] ?? null,
            'starts_on' => $d['starts_on'] ?? null, 'ends_on' => $d['ends_on'] ?? null, 'active' => (bool) ($d['active'] ?? true), 'updated_at' => now()];
        if (($row['start_time'] === null) !== ($row['end_time'] === null) || ($row['start_time'] && TtSession::minutes($row['start_time']) >= TtSession::minutes($row['end_time']))) {
            return $this->fail($l, 'وقت البداية والنهاية غير صالحين.', 'Invalid start/end time.');
        }
        if ($id) {
            DB::table('timetable_blackouts')->where('id', $id)->where('university_id', $scope['universityId'])->update($row);
        } else {
            $id = DB::table('timetable_blackouts')->insertGetId($row + ['university_id' => $scope['universityId'], 'created_by_user_id' => $scope['userId'], 'created_at' => now()]);
        }
        $this->audit($scope, 'blackout.save', null, null, ['id' => $id]);
        return $this->ok(DB::table('timetable_blackouts')->find($id));
    }

    public function blackoutDelete(array $scope, int $id, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        DB::table('timetable_blackouts')->where('id', $id)->where('university_id', $scope['universityId'])->delete();
        $this->audit($scope, 'blackout.delete', null, null, ['id' => $id]);
        return $this->ok(['deleted' => true]);
    }

    public function availabilitySave(array $scope, int $staffId, array $items, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $staff = DB::table('academic_staff')->where('id', $staffId)->where('university_id', $scope['universityId'])->first();
        if (!$staff) {
            return $this->fail($l, 'عضو هيئة التدريس غير موجود.', 'Staff member not found.', 404);
        }
        DB::transaction(function () use ($staffId, $items) {
            DB::table('staff_availability')->where('academic_staff_id', $staffId)->delete();
            foreach ($items as $i) {
                if (!in_array($i['kind'] ?? '', ['unavailable', 'preferred'], true) || empty($i['day_of_week']) || empty($i['start_time']) || empty($i['end_time'])) {
                    continue;
                }
                DB::table('staff_availability')->insert(['academic_staff_id' => $staffId, 'kind' => $i['kind'], 'day_of_week' => (int) $i['day_of_week'],
                    'start_time' => $i['start_time'], 'end_time' => $i['end_time'], 'starts_on' => $i['starts_on'] ?? null, 'ends_on' => $i['ends_on'] ?? null,
                    'note' => isset($i['note']) ? mb_substr((string) $i['note'], 0, 200) : null, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        $this->audit($scope, 'availability.save', null, null, ['staff_id' => $staffId]);
        return $this->ok(['saved' => true]);
    }

    // ------------------------------------------------------------------ model loading

    public function context(array $scope, ?int $facultyId = null): TtContext
    {
        $rooms = [];
        foreach (DB::table('campus_rooms')->where('university_id', $scope['universityId'])->get() as $r) {
            $rooms[(int) $r->id] = new TtRoom((int) $r->id, $r->code, $r->name_ar, $r->building_id ? (int) $r->building_id : null, $r->kind, (int) $r->capacity, (bool) $r->active, $r->faculty_id ? (int) $r->faculty_id : null, $r->features ? (json_decode($r->features, true) ?: []) : []);
        }
        $blackouts = DB::table('timetable_blackouts')->where('university_id', $scope['universityId'])->where('active', true)->get()->map(fn ($b) => [
            'scope_type' => $b->scope_type, 'scope_id' => $b->scope_id, 'label' => $b->label, 'day' => $b->day_of_week,
            'start' => $b->start_time ? TtSession::minutes($b->start_time) : null, 'end' => $b->end_time ? TtSession::minutes($b->end_time) : null,
            'from' => $b->starts_on, 'to' => $b->ends_on,
        ])->all();
        $avail = [];
        $staffIds = DB::table('academic_staff')->where('university_id', $scope['universityId'])->pluck('id');
        foreach (DB::table('staff_availability')->whereIn('academic_staff_id', $staffIds)->get() as $a) {
            $avail[(int) $a->academic_staff_id][] = ['kind' => $a->kind, 'day' => (int) $a->day_of_week, 'start' => TtSession::minutes($a->start_time), 'end' => TtSession::minutes($a->end_time), 'from' => $a->starts_on, 'to' => $a->ends_on];
        }
        return new TtContext($this->ruleSet($scope, $facultyId), $rooms, $blackouts, $avail);
    }

    /**
     * الحصص الحية كنموذج. $f: faculty_id, department_id, academic_year, semester.
     * الحجم (size) = عدد المسجّلين في المجموعة (أو في المادة لو الحصة عامة).
     * @return array<string,TtSession> id => session
     */
    public function liveModel(array $scope, array $f = []): array
    {
        $fac = $this->lockedFaculty($scope) ?: (!empty($f['faculty_id']) ? (int) $f['faculty_id'] : null);
        $rows = DB::table('course_sessions as s')->join('courses as c', 'c.id', '=', 's.course_id')
            ->leftJoin('course_groups as g', 'g.id', '=', 's.group_id')
            ->where('c.university_id', $scope['universityId'])
            ->when($fac, fn ($q) => $q->where('c.faculty_id', $fac))
            ->when(!empty($f['department_id']), fn ($q) => $q->where('c.department_id', (int) $f['department_id']))
            ->when(!empty($f['academic_year']), fn ($q) => $q->where('c.academic_year', (int) $f['academic_year']))
            ->when(!empty($f['semester']), fn ($q) => $q->where('c.semester', (int) $f['semester']))
            ->select('s.*', 'c.code as course_code', 'c.faculty_id as c_faculty', 'c.department_id as c_dept', 'c.academic_year as c_year', 'c.semester as c_sem', 'g.name as group_name')
            ->get();
        $courseIds = $rows->pluck('course_id')->unique()->all();
        $sizes = [];
        foreach (array_chunk($courseIds, 500) as $chunk) {
            foreach (DB::table('course_enrollments')->whereIn('course_id', $chunk)->select('course_id', 'group_id', DB::raw('count(*) as n'))->groupBy('course_id', 'group_id')->get() as $e) {
                $sizes[$e->course_id][(int) ($e->group_id ?? 0)] = (int) $e->n;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $attrs = $r->attrs ? (json_decode($r->attrs, true) ?: []) : [];
            $size = $r->group_id ? ($sizes[$r->course_id][(int) $r->group_id] ?? 0) : array_sum($sizes[$r->course_id] ?? []);
            $out['s' . $r->id] = new TtSession('s' . $r->id, (int) $r->course_id, $r->group_id ? (int) $r->group_id : null,
                \App\Services\ScheduleRegistrationService::groupKey($r->group_name), $r->kind, (int) $r->day_of_week,
                TtSession::minutes($r->start_time), TtSession::minutes($r->end_time), $r->room_id ? (int) $r->room_id : null, $r->room,
                $r->academic_staff_id ? (int) $r->academic_staff_id : null, $r->starts_on, $r->ends_on, (array) ($attrs['acks'] ?? []),
                $attrs['joint'] ?? null, $size, $r->c_faculty ? (int) $r->c_faculty : null, $r->c_dept ? (int) $r->c_dept : null,
                $r->c_year ? (int) $r->c_year : null, $r->c_sem ? (int) $r->c_sem : null, trim($r->course_code . ($r->group_name ? ' · ' . $r->group_name : '')));
        }
        return $out;
    }

    /** يحط تغييرات المسودة فوق النموذج الحي (بدون DB write). */
    public function applyChanges(array $model, iterable $changes, array $courseMeta = []): array
    {
        foreach ($changes as $c) {
            $p = is_array($c->payload ?? null) ? $c->payload : (json_decode($c->payload ?? '[]', true) ?: []);
            if ($c->op === 'delete') {
                unset($model['s' . $c->session_id]);
            } elseif ($c->op === 'update' && isset($model['s' . $c->session_id])) {
                $cur = $model['s' . $c->session_id]->toArray();
                $model['s' . $c->session_id] = TtSession::fromArray(array_replace($cur, $p, ['id' => 's' . $c->session_id]));
            } elseif ($c->op === 'create') {
                $meta = $courseMeta[(int) $c->course_id] ?? [];
                $model[$c->tmp_ref] = TtSession::fromArray(array_replace($meta, $p, ['id' => $c->tmp_ref, 'course_id' => (int) $c->course_id]));
            }
        }
        return $model;
    }

    private function courseMeta(array $scope, array $courseIds): array
    {
        $out = [];
        foreach (DB::table('courses')->where('university_id', $scope['universityId'])->whereIn('id', array_unique($courseIds))->get() as $c) {
            $out[(int) $c->id] = ['faculty_id' => $c->faculty_id, 'department_id' => $c->department_id, 'year' => $c->academic_year, 'semester' => $c->semester, 'label' => $c->code];
        }
        return $out;
    }

    // ------------------------------------------------------------------ overview / check

    public function overview(array $scope, array $f, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $model = $this->liveModel($scope, $f);
        $engine = new TtEngine($this->context($scope, !empty($f['faculty_id']) ? (int) $f['faculty_id'] : null));
        $vs = $engine->evaluate($model);
        return $this->ok($this->report($model, $vs, $l, (int) ($f['limit'] ?? 300)));
    }

    /** فحص حصة مقترحة (سحب/إفلات) من غير حفظ: يرجّع المخالفات الجديدة اللي هتسببها. */
    public function checkCandidate(array $scope, array $d, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $model = $this->liveModel($scope, ['faculty_id' => $d['faculty_id'] ?? null]);
        $meta = $this->courseMeta($scope, [(int) ($d['course_id'] ?? 0)]);
        $id = !empty($d['session_id']) ? 's' . (int) $d['session_id'] : 'n0';
        $base = isset($model[$id]) ? $model[$id]->toArray() : ($meta[(int) ($d['course_id'] ?? 0)] ?? []);
        $cand = TtSession::fromArray(array_replace($base, $d, ['id' => $id]));
        $engine = new TtEngine($this->context($scope));
        $before = isset($model[$id]) ? $engine->violationsFor($model[$id], $model) : [];
        $after = $engine->violationsFor($cand, $model);
        $new = $engine->introduced($before, $after);
        return $this->ok(['violations' => array_map(fn (TtViolation $v) => $v->toArray(), $after), 'new' => array_map(fn (TtViolation $v) => $v->toArray(), $new),
            'blocked' => (bool) $engine->blocking($new)]);
    }

    private function report(array $model, array $vs, string $l, int $limit = 300): array
    {
        $by = ['block' => 0, 'warn' => 0, 'info' => 0];
        $rules = [];
        foreach ($vs as $v) {
            $by[$v->severity]++;
            $rules[$v->rule] = ($rules[$v->rule] ?? 0) + 1;
        }
        return ['sessions' => count($model), 'summary' => $by + ['total' => count($vs)], 'by_rule' => $rules,
            'violations' => array_map(fn (TtViolation $v) => $v->toArray(), array_slice($vs, 0, max(1, min(2000, $limit)))),
            'truncated' => count($vs) > $limit, 'can_publish' => $by['block'] === 0];
    }

    // ------------------------------------------------------------------ drafts

    private function draftFor(array $scope, int $id): ?object
    {
        return DB::table('timetable_drafts')->where('id', $id)->where('university_id', $scope['universityId'])
            ->when($this->lockedFaculty($scope), fn ($q, $f) => $q->where('faculty_id', $f))->first();
    }

    public function draftsList(array $scope, array $f, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $rows = DB::table('timetable_drafts')->where('university_id', $scope['universityId'])
            ->when($this->lockedFaculty($scope), fn ($q, $x) => $q->where('faculty_id', $x))
            ->when(!empty($f['status']), fn ($q) => $q->where('status', $f['status']))
            ->orderByDesc('id')->limit(200)->get();
        $counts = DB::table('timetable_draft_changes')->whereIn('draft_id', $rows->pluck('id'))->select('draft_id', DB::raw('count(*) n'))->groupBy('draft_id')->pluck('n', 'draft_id');
        return $this->ok($rows->map(fn ($r) => (array) $r + ['changes' => (int) ($counts[$r->id] ?? 0)])->all());
    }

    public function draftCreate(array $scope, array $d, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            return $this->fail($l, 'اسم المسودة مطلوب.', 'Draft name is required.');
        }
        $fac = $this->lockedFaculty($scope) ?: (!empty($d['faculty_id']) ? (int) $d['faculty_id'] : null);
        $id = DB::table('timetable_drafts')->insertGetId(['university_id' => $scope['universityId'], 'faculty_id' => $fac, 'name' => mb_substr($name, 0, 160),
            'term' => $d['term'] ?? null, 'academic_year' => $d['academic_year'] ?? null, 'semester' => $d['semester'] ?? null, 'status' => 'draft', 'notes' => $d['notes'] ?? null,
            'created_by_user_id' => $scope['userId'], 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($scope, 'draft.create', $id, null, ['name' => $name]);
        return $this->ok(['id' => $id]);
    }

    public function draftShow(array $scope, int $id, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $d = $this->draftFor($scope, $id);
        if (!$d) {
            return $this->fail($l, 'المسودة غير موجودة.', 'Draft not found.', 404);
        }
        $changes = DB::table('timetable_draft_changes')->where('draft_id', $id)->orderBy('seq')->get();
        $scopeF = ['faculty_id' => $d->faculty_id, 'academic_year' => $d->academic_year, 'semester' => $d->semester];
        $live = $this->liveModel($scope, $scopeF);
        $engine = new TtEngine($this->context($scope, $d->faculty_id ? (int) $d->faculty_id : null));
        $before = $engine->evaluate($live);
        $after = $engine->evaluate($this->applyChanges($live, $changes, $this->courseMeta($scope, $changes->pluck('course_id')->all())));
        $new = $engine->introduced($before, $after);
        $conflicts = $this->staleChanges($changes);
        return $this->ok(['draft' => (array) $d, 'changes' => $changes->map(fn ($c) => (array) $c)->all(), 'stale' => $conflicts,
            'before' => $before ? $this->report($live, $before, $l, 50)['summary'] : ['block' => 0, 'warn' => 0, 'info' => 0, 'total' => 0],
            'after' => $this->report([], $after, $l, 500), 'introduced' => array_map(fn (TtViolation $v) => $v->toArray(), $new),
            'can_publish' => !$engine->blocking($new) && !$conflicts]);
    }

    /** تعديلات اتسجّلت على نسخة حصة اتغيّرت بعدها (version مختلفة) = تعارض تعديلات. */
    private function staleChanges($changes): array
    {
        $ids = $changes->whereIn('op', ['update', 'delete'])->pluck('session_id')->filter()->unique()->all();
        $live = DB::table('course_sessions')->whereIn('id', $ids)->pluck('version', 'id');
        $out = [];
        foreach ($changes as $c) {
            if (!in_array($c->op, ['update', 'delete'], true)) {
                continue;
            }
            $b = $c->before ? json_decode($c->before, true) : null;
            if (!isset($live[$c->session_id]) || ($b && (int) ($b['version'] ?? 1) !== (int) $live[$c->session_id])) {
                $out[] = (int) $c->session_id;
            }
        }
        return array_values(array_unique($out));
    }

    /** يضيف تغيير للمسودة. $c: op=create|update|delete, session_id?, course_id, payload{}. */
    public function changeAdd(array $scope, int $draftId, array $c, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $d = $this->draftFor($scope, $draftId);
        if (!$d) {
            return $this->fail($l, 'المسودة غير موجودة.', 'Draft not found.', 404);
        }
        if (!in_array($d->status, ['draft', 'rejected'], true)) {
            return $this->fail($l, 'المسودة مش قابلة للتعديل في حالتها الحالية.', 'Draft is not editable in its current status.', 409);
        }
        $op = (string) ($c['op'] ?? '');
        if (!in_array($op, ['create', 'update', 'delete'], true)) {
            return $this->fail($l, 'نوع التغيير غير صالح.', 'Invalid change type.');
        }
        $row = ['draft_id' => $draftId, 'op' => $op, 'created_by_user_id' => $scope['userId'], 'created_at' => now(), 'updated_at' => now(),
            'seq' => (int) DB::table('timetable_draft_changes')->where('draft_id', $draftId)->max('seq') + 1, 'note' => isset($c['note']) ? mb_substr((string) $c['note'], 0, 300) : null];
        $payload = array_intersect_key((array) ($c['payload'] ?? []), array_flip(['group_id', 'kind', 'day', 'start', 'end', 'room_id', 'room', 'staff_id', 'from', 'to', 'acks', 'joint']));
        if ($op === 'create') {
            $course = DB::table('courses')->where('id', (int) ($c['course_id'] ?? 0))->where('university_id', $scope['universityId'])
                ->when($this->lockedFaculty($scope), fn ($q, $f) => $q->where('faculty_id', $f))->first();
            if (!$course) {
                return $this->fail($l, 'المادة غير موجودة أو خارج نطاقك.', 'Course not found or out of scope.', 404);
            }
            $n = DB::table('timetable_draft_changes')->where('draft_id', $draftId)->where('op', 'create')->count() + 1;
            $row += ['course_id' => $course->id, 'tmp_ref' => 'n' . $n, 'payload' => json_encode($payload)];
        } else {
            $live = DB::table('course_sessions as s')->join('courses as c', 'c.id', '=', 's.course_id')->where('s.id', (int) ($c['session_id'] ?? 0))
                ->where('c.university_id', $scope['universityId'])->when($this->lockedFaculty($scope), fn ($q, $f) => $q->where('c.faculty_id', $f))->select('s.*')->first();
            if (!$live) {
                return $this->fail($l, 'الحصة غير موجودة أو خارج نطاقك.', 'Session not found or out of scope.', 404);
            }
            $row += ['course_id' => $live->course_id, 'session_id' => $live->id, 'payload' => json_encode($payload), 'before' => json_encode((array) $live)];
        }
        $id = DB::table('timetable_draft_changes')->insertGetId($row);
        DB::table('timetable_drafts')->where('id', $draftId)->update(['updated_at' => now()]);
        $this->audit($scope, 'draft.change', $draftId, (int) $row['course_id'], ['op' => $op, 'change_id' => $id]);
        return $this->ok(['id' => $id, 'tmp_ref' => $row['tmp_ref'] ?? null]);
    }

    public function changeRemove(array $scope, int $draftId, int $changeId, string $l): array
    {
        $d = $this->allowed($scope) ? $this->draftFor($scope, $draftId) : null;
        if (!$d) {
            return $this->allowed($scope) ? $this->fail($l, 'المسودة غير موجودة.', 'Draft not found.', 404) : $this->denied($l);
        }
        if (!in_array($d->status, ['draft', 'rejected'], true)) {
            return $this->fail($l, 'المسودة مش قابلة للتعديل.', 'Draft is not editable.', 409);
        }
        DB::table('timetable_draft_changes')->where('draft_id', $draftId)->where('id', $changeId)->delete();
        return $this->ok(['deleted' => true]);
    }

    /** جدولة تلقائية لطلبات [{course_id, kind, minutes, group_id?, staff_id?, count?}] وتتسجّل كتغييرات create في المسودة. */
    public function autoSchedule(array $scope, int $draftId, array $requests, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $d = $this->draftFor($scope, $draftId);
        if (!$d) {
            return $this->fail($l, 'المسودة غير موجودة.', 'Draft not found.', 404);
        }
        if (!in_array($d->status, ['draft', 'rejected'], true)) {
            return $this->fail($l, 'المسودة مش قابلة للتعديل.', 'Draft is not editable.', 409);
        }
        $changes = DB::table('timetable_draft_changes')->where('draft_id', $draftId)->orderBy('seq')->get();
        $ctx = $this->context($scope, $d->faculty_id ? (int) $d->faculty_id : null);
        $meta = $this->courseMeta($scope, array_merge(array_column($requests, 'course_id'), $changes->pluck('course_id')->all()));
        $model = $this->applyChanges($this->liveModel($scope, ['faculty_id' => $d->faculty_id]), $changes, $meta);
        $reqs = [];
        $i = 0;
        foreach ($requests as $r) {
            $cid = (int) ($r['course_id'] ?? 0);
            if (!isset($meta[$cid])) {
                continue;
            }
            for ($k = 0; $k < max(1, min(10, (int) ($r['count'] ?? 1))); $k++) {
                $i++;
                $size = DB::table('course_enrollments')->where('course_id', $cid)->when(!empty($r['group_id']), fn ($q) => $q->where('group_id', (int) $r['group_id']))->count();
                $reqs[] = TtSession::fromArray($meta[$cid] + ['id' => "a$i", 'course_id' => $cid, 'group_id' => $r['group_id'] ?? null, 'kind' => $r['kind'] ?? 'lecture', 'day' => 0,
                    'start' => 0, 'end' => max(30, (int) ($r['minutes'] ?? 90)), 'staff_id' => $r['staff_id'] ?? null, 'size' => $size, 'room_id' => $r['room_id'] ?? null]);
            }
        }
        $res = (new TtScheduler($ctx))->run($model, $reqs);
        DB::transaction(function () use ($res, $scope, $draftId) {
            foreach ($res['placed'] as $s) {
                $this->changeAdd($scope, $draftId, ['op' => 'create', 'course_id' => $s->courseId, 'payload' => [
                    'group_id' => $s->groupId, 'kind' => $s->kind, 'day' => $s->day, 'start' => TtSession::hm($s->start), 'end' => TtSession::hm($s->end),
                    'room_id' => $s->roomId, 'staff_id' => $s->staffId], 'note' => 'auto'], 'ar');
            }
        });
        $this->audit($scope, 'draft.auto', $draftId, null, ['placed' => count($res['placed']), 'unplaced' => count($res['unplaced'])]);
        return $this->ok(['placed' => count($res['placed']), 'unplaced' => $res['unplaced']]);
    }

    public function submit(array $scope, int $id, string $l): array
    {
        return $this->transition($scope, $id, $l, ['draft', 'rejected'], 'review', 'draft.submit', ['submitted_at' => now()]);
    }

    /** الاعتماد/الرفض: الجامعة بس (والكلية لمسودات كليتها لو معتمدها الجامعة مش مطلوب — نخليها للجامعة). */
    public function review(array $scope, int $id, bool $approve, ?string $note, string $l): array
    {
        if (($scope['role'] ?? '') !== 'university') {
            return $this->fail($l, 'الاعتماد للجامعة فقط.', 'Only the university can review drafts.', 403);
        }
        return $this->transition($scope, $id, $l, ['review'], $approve ? 'approved' : 'rejected', $approve ? 'draft.approve' : 'draft.reject',
            ['reviewed_by_user_id' => $scope['userId'], 'reviewed_at' => now(), 'review_note' => $note]);
    }

    private function transition(array $scope, int $id, string $l, array $from, string $to, string $action, array $extra = []): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $d = $this->draftFor($scope, $id);
        if (!$d) {
            return $this->fail($l, 'المسودة غير موجودة.', 'Draft not found.', 404);
        }
        if (!in_array($d->status, $from, true)) {
            return $this->fail($l, 'الحالة الحالية لا تسمح بالإجراء ده.', 'Current status does not allow this action.', 409);
        }
        DB::table('timetable_drafts')->where('id', $id)->update(['status' => $to, 'updated_at' => now()] + $extra);
        $this->audit($scope, $action, $id, null, ['to' => $to]);
        return $this->ok(['status' => $to]);
    }

    public function discard(array $scope, int $id, string $l): array
    {
        return $this->transition($scope, $id, $l, ['draft', 'review', 'approved', 'rejected'], 'archived', 'draft.archive');
    }

    // ------------------------------------------------------------------ publish / rollback

    public function publish(array $scope, int $id, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $d = $this->draftFor($scope, $id);
        if (!$d) {
            return $this->fail($l, 'المسودة غير موجودة.', 'Draft not found.', 404);
        }
        // الجامعة تنشر أي مسودة معتمدة أو مسودتها؛ الكلية تنشر مسودة كليتها بعد اعتماد الجامعة.
        if ($d->status !== 'approved' && !($scope['role'] === 'university' && in_array($d->status, ['draft', 'review'], true))) {
            return $this->fail($l, 'لازم المسودة تتعتمد قبل النشر.', 'The draft must be approved before publishing.', 409);
        }
        $changes = DB::table('timetable_draft_changes')->where('draft_id', $id)->orderBy('seq')->get();
        if ($changes->isEmpty()) {
            return $this->fail($l, 'المسودة فاضية.', 'The draft has no changes.');
        }
        $stale = $this->staleChanges($changes);
        if ($stale) {
            return $this->fail($l, 'في حصص اتغيّرت بعد تسجيل التعديل — راجع المسودة.', 'Some sessions changed after being edited — review the draft.', 409, ['stale' => $stale]);
        }
        $live = $this->liveModel($scope, ['faculty_id' => $d->faculty_id]);
        $engine = new TtEngine($this->context($scope, $d->faculty_id ? (int) $d->faculty_id : null));
        $meta = $this->courseMeta($scope, $changes->pluck('course_id')->all());
        $after = $this->applyChanges($live, $changes, $meta);
        $new = $engine->blocking($engine->introduced($engine->evaluate($live), $engine->evaluate($after)));
        if ($new) {
            return $this->fail($l, 'النشر مرفوض: في مخالفات مانعة.', 'Publish refused: blocking violations.', 422, array_map(fn (TtViolation $v) => $v->toArray(), array_slice($new, 0, 50)));
        }

        $snapshotId = null;
        DB::transaction(function () use ($changes, $d, $scope, $id, &$snapshotId, $meta) {
            $before = [];
            $created = [];
            foreach ($changes as $c) {
                $p = json_decode($c->payload ?? '[]', true) ?: [];
                if ($c->op === 'delete') {
                    $before[] = (array) DB::table('course_sessions')->where('id', $c->session_id)->lockForUpdate()->first();
                    DB::table('course_sessions')->where('id', $c->session_id)->delete();
                } elseif ($c->op === 'update') {
                    $cur = DB::table('course_sessions')->where('id', $c->session_id)->lockForUpdate()->first();
                    $before[] = (array) $cur;
                    DB::table('course_sessions')->where('id', $c->session_id)->update($this->dbRow($p, $cur) + ['version' => (int) $cur->version + 1, 'updated_at' => now()]);
                } else {
                    $created[] = DB::table('course_sessions')->insertGetId($this->dbRow($p, null) + ['course_id' => $c->course_id, 'created_by_user_id' => $scope['userId'], 'created_at' => now(), 'updated_at' => now(), 'version' => 1]);
                }
            }
            $snapshotId = DB::table('timetable_publish_snapshots')->insertGetId(['draft_id' => $id, 'university_id' => $scope['universityId'], 'before_rows' => json_encode($before),
                'created_ids' => json_encode($created), 'published_by_user_id' => $scope['userId'], 'created_at' => now(), 'updated_at' => now()]);
            DB::table('timetable_drafts')->where('id', $id)->update(['status' => 'published', 'published_by_user_id' => $scope['userId'], 'published_at' => now(), 'updated_at' => now()]);
        });
        $this->audit($scope, 'draft.publish', $id, null, ['snapshot_id' => $snapshotId, 'changes' => $changes->count()]);
        return $this->ok(['snapshot_id' => $snapshotId, 'applied' => $changes->count()]);
    }

    /** ثوابت الحصة في الـ DB من payload (على نفس شكل toArray). $cur = الصف القديم لو update. */
    private function dbRow(array $p, ?object $cur): array
    {
        $row = [];
        $map = ['kind' => 'kind', 'day' => 'day_of_week', 'start' => 'start_time', 'end' => 'end_time', 'staff_id' => 'academic_staff_id', 'group_id' => 'group_id', 'from' => 'starts_on', 'to' => 'ends_on', 'room_id' => 'room_id', 'room' => 'room'];
        foreach ($map as $k => $col) {
            if (array_key_exists($k, $p)) {
                $row[$col] = ($p[$k] === '' ? null : $p[$k]);
            }
        }
        if (isset($row['room_id']) && $row['room_id']) {
            $row['room'] = DB::table('campus_rooms')->where('id', $row['room_id'])->value('code'); // التوافق مع الشاشات القديمة اللي بتعرض room كنص
        }
        if (!$cur) {
            $row += ['kind' => 'lecture'];
        }
        if (array_key_exists('acks', $p) || array_key_exists('joint', $p)) {
            $attrs = $cur && $cur->attrs ? (json_decode($cur->attrs, true) ?: []) : [];
            if (array_key_exists('acks', $p)) {
                $attrs['acks'] = array_values((array) $p['acks']);
            }
            if (array_key_exists('joint', $p)) {
                $attrs['joint'] = $p['joint'];
            }
            $row['attrs'] = json_encode($attrs);
        }
        return $row;
    }

    public function snapshots(array $scope, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $rows = DB::table('timetable_publish_snapshots as s')->join('timetable_drafts as d', 'd.id', '=', 's.draft_id')->where('s.university_id', $scope['universityId'])
            ->when($this->lockedFaculty($scope), fn ($q, $f) => $q->where('d.faculty_id', $f))->orderByDesc('s.id')->limit(50)
            ->select('s.id', 's.draft_id', 'd.name', 's.created_at', 's.rolled_back_at')->get();
        return $this->ok($rows->all());
    }

    public function rollback(array $scope, int $snapshotId, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $snap = DB::table('timetable_publish_snapshots as s')->join('timetable_drafts as d', 'd.id', '=', 's.draft_id')->where('s.id', $snapshotId)->where('s.university_id', $scope['universityId'])
            ->when($this->lockedFaculty($scope), fn ($q, $f) => $q->where('d.faculty_id', $f))->select('s.*')->first();
        if (!$snap) {
            return $this->fail($l, 'اللقطة غير موجودة.', 'Snapshot not found.', 404);
        }
        if ($snap->rolled_back_at) {
            return $this->fail($l, 'تم التراجع عن النشر ده قبل كده.', 'This publish was already rolled back.', 409);
        }
        $latest = DB::table('timetable_publish_snapshots')->where('university_id', $scope['universityId'])->whereNull('rolled_back_at')->max('id');
        if ((int) $latest !== (int) $snap->id) {
            return $this->fail($l, 'ينفع التراجع عن آخر نشر فقط (عشان مفيش حاجة تتكسر).', 'Only the latest publish can be rolled back.', 409);
        }
        DB::transaction(function () use ($snap, $scope) {
            DB::table('course_sessions')->whereIn('id', json_decode($snap->created_ids, true) ?: [])->delete();
            foreach (json_decode($snap->before_rows, true) ?: [] as $row) {
                if (empty($row['id'])) {
                    continue;
                }
                $id = $row['id'];
                unset($row['id']);
                $exists = DB::table('course_sessions')->where('id', $id)->exists();
                $exists ? DB::table('course_sessions')->where('id', $id)->update($row) : DB::table('course_sessions')->insert($row + ['id' => $id]);
            }
            DB::table('timetable_publish_snapshots')->where('id', $snap->id)->update(['rolled_back_at' => now(), 'rolled_back_by_user_id' => $scope['userId']]);
            DB::table('timetable_drafts')->where('id', $snap->draft_id)->update(['status' => 'approved', 'published_at' => null, 'updated_at' => now()]);
        });
        $this->audit($scope, 'draft.rollback', (int) $snap->draft_id, null, ['snapshot_id' => $snap->id]);
        return $this->ok(['rolled_back' => true]);
    }

    // ------------------------------------------------------------------ audit

    public function auditList(array $scope, array $f, string $l): array
    {
        if (!$this->allowed($scope)) {
            return $this->denied($l);
        }
        $rows = DB::table('timetable_audit_logs')->where('university_id', $scope['universityId'])
            ->when($this->lockedFaculty($scope), fn ($q, $x) => $q->where('faculty_id', $x))
            ->when(!empty($f['draft_id']), fn ($q) => $q->where('draft_id', (int) $f['draft_id']))
            ->orderByDesc('id')->limit(min(500, (int) ($f['limit'] ?? 100)))->get()
            ->map(fn ($r) => (array) $r + ['meta' => $r->meta ? json_decode($r->meta, true) : null]);
        return $this->ok($rows->all());
    }

    private function audit(array $scope, string $action, ?int $draftId, ?int $courseId, array $meta = []): void
    {
        try {
            DB::table('timetable_audit_logs')->insert(['university_id' => $scope['universityId'], 'faculty_id' => $scope['facultyId'] ?? null, 'draft_id' => $draftId, 'course_id' => $courseId,
                'actor_user_id' => $scope['userId'] ?? null, 'actor_role' => $scope['role'] ?? null, 'action' => $action, 'meta' => $meta ? json_encode($meta) : null,
                'ip' => request()?->ip(), 'created_at' => now()]);
        } catch (\Throwable $e) {
            report($e); // التدقيق مبيوقفش العملية
        }
    }
}
