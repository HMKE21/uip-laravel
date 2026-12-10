<?php

namespace App\Services;

use App\Models\Course;
use Illuminate\Support\Facades\DB;

/**
 * مجموعات المادة (Groups / Sections).
 *
 * الفكرة: مش كل طلاب المادة بنفس الجدول. المادة ممكن يبقى ليها حصص عامة (group_id = null: كل المسجّلين)
 * وحصص خاصة بكل مجموعة. الطالب بيتسجّل في مجموعة، وجدوله = حصص المادة العامة + حصص مجموعته.
 *
 * الإدارة (إنشاء / تعديل / حذف مجموعة، توزيع الطلاب): مديرو المادة (CourseService::manageableCourse).
 * الدوال العامة اللي بتستخدمها الخدمات التانية: studentSessions / groupSessions / clash / clashesBetween.
 */
class CourseGroupService
{
    public function __construct(
        private CourseService $courses,
        private NotificationService $notifications
    ) {
    }

    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function fail(string $l, string $ar, string $en, int $code = 422): array
    {
        return ['success' => false, 'message' => $this->ar($l) ? $ar : $en, 'code' => $code];
    }

    // ------------------------------------------------------------------ shared helpers

    /** تداخل حصتين (نفس اليوم + تداخل وقت + تداخل تواريخ). الأوقات "HH:MM[:SS]". */
    public static function clash(object $a, object $b): bool
    {
        if ((int) $a->day_of_week !== (int) $b->day_of_week) {
            return false;
        }
        $as = substr((string) $a->start_time, 0, 5);
        $ae = substr((string) $a->end_time, 0, 5);
        $bs = substr((string) $b->start_time, 0, 5);
        $be = substr((string) $b->end_time, 0, 5);
        if (!($as < $be && $ae > $bs)) {
            return false;
        }
        $aFrom = $a->starts_on ?: '0000-01-01';
        $aTo = $a->ends_on ?: '9999-12-31';
        $bFrom = $b->starts_on ?: '0000-01-01';
        $bTo = $b->ends_on ?: '9999-12-31';
        return $aFrom <= $bTo && $bFrom <= $aTo;
    }

    /**
     * حصص الطالب الفعلية: كل حصص المواد المسجّل فيها اللي تخصه (عامة + مجموعته).
     * $excludeCourseId يستبعد مادة معيّنة (عند فحص تسجيل/تغيير مجموعة نفس المادة).
     * @return \Illuminate\Support\Collection<int,object>
     */
    public function studentSessions(int $studentId, ?int $excludeCourseId = null, bool $includePending = false)
    {
        $rows = DB::table('course_sessions as s')
            ->join('courses as c', 'c.id', '=', 's.course_id')
            ->join('course_enrollments as e', function ($j) use ($studentId) {
                $j->on('e.course_id', '=', 's.course_id')->where('e.student_id', '=', $studentId);
            })
            ->where('c.status', 'active')
            ->where(function ($w) {
                $w->whereNull('s.group_id')->orWhereColumn('s.group_id', 'e.group_id');
            })
            ->when($excludeCourseId, fn ($q) => $q->where('s.course_id', '!=', $excludeCourseId))
            ->get(['s.*', 'c.code as course_code', 'c.name_ar as course_name_ar', 'c.name_en as course_name_en']);

        if (!$includePending) {
            return $rows;
        }

        // طلبات تسجيل معلّقة: بنحسب حصصها كأنها متسجّلة (عشان الطالب ما يطلبش مادتين متعارضتين).
        $pending = DB::table('course_enrollment_requests')->where('student_id', $studentId)
            ->where('status', 'pending')->where('type', 'enroll')
            ->when($excludeCourseId, fn ($q) => $q->where('course_id', '!=', $excludeCourseId))
            ->get(['course_id', 'group_id']);
        foreach ($pending as $p) {
            $extra = $this->groupSessions((int) $p->course_id, $p->group_id ? (int) $p->group_id : null);
            $rows = $rows->concat($extra);
        }
        return $rows;
    }

    /**
     * حصص مادة تخص مجموعة (العامة + حصص المجموعة). لو $groupId = null → الحصص العامة بس.
     * @return \Illuminate\Support\Collection<int,object>
     */
    public function groupSessions(int $courseId, ?int $groupId)
    {
        return DB::table('course_sessions as s')->join('courses as c', 'c.id', '=', 's.course_id')
            ->where('s.course_id', $courseId)
            ->where(function ($w) use ($groupId) {
                $w->whereNull('s.group_id');
                if ($groupId) {
                    $w->orWhere('s.group_id', $groupId);
                }
            })
            ->get(['s.*', 'c.code as course_code', 'c.name_ar as course_name_ar', 'c.name_en as course_name_en']);
    }

    /**
     * تعارضات بين حصص جديدة وحصص قائمة (مواد مختلفة).
     * @return array<int,array{course_id:int,code:string,day_of_week:int,start:string,end:string}> مفهرسة بالمادة المتعارضة
     */
    public function clashesBetween($target, $mine): array
    {
        $out = [];
        foreach ($target as $t) {
            foreach ($mine as $m) {
                if ((int) $t->course_id === (int) $m->course_id) {
                    continue;
                }
                if (self::clash($t, $m)) {
                    $out[(int) $m->course_id] = [
                        'course_id'   => (int) $m->course_id,
                        'code'        => $m->course_code,
                        'name_ar'     => $m->course_name_ar ?? null,
                        'name_en'     => $m->course_name_en ?? null,
                        'day_of_week' => (int) $m->day_of_week,
                        'start'       => substr($m->start_time, 0, 5),
                        'end'         => substr($m->end_time, 0, 5),
                    ];
                }
            }
        }
        return array_values($out);
    }

    /** عدد الطلاب في كل مجموعة للمادة: [group_id => count]. */
    public function counts(int $courseId): array
    {
        return DB::table('course_enrollments')->where('course_id', $courseId)->whereNotNull('group_id')
            ->selectRaw('group_id, COUNT(*) as n')->groupBy('group_id')->pluck('n', 'group_id')
            ->mapWithKeys(fn ($v, $k) => [(int) $k => (int) $v])->all();
    }

    /** مجموعات المادة مع الأعداد + (اختياري) حصصها — بيستخدمها الكتالوج. */
    public function groupsOf(int $courseId, bool $withSessions = false, string $l = 'ar'): array
    {
        $groups = DB::table('course_groups')->where('course_id', $courseId)->orderBy('sort_order')->orderBy('name')->get();
        $counts = $this->counts($courseId);
        $sessions = $withSessions
            ? DB::table('course_sessions')->where('course_id', $courseId)->orderBy('day_of_week')->orderBy('start_time')->get()->groupBy(fn ($s) => $s->group_id ?: 0)
            : collect();
        return $groups->map(function ($g) use ($counts, $sessions, $withSessions) {
            $n = $counts[(int) $g->id] ?? 0;
            $row = [
                'id'        => (int) $g->id,
                'name'      => $g->name,
                'capacity'  => $g->capacity !== null ? (int) $g->capacity : null,
                'students'  => $n,
                'is_full'   => $g->capacity !== null && $n >= (int) $g->capacity,
            ];
            if ($withSessions) {
                $row['sessions'] = collect($sessions->get((int) $g->id, []))->map(fn ($s) => $this->brief($s))->values()->all();
            }
            return $row;
        })->values()->all();
    }

    /** الحصص العامة للمادة (group_id = null) بشكل مختصر. */
    public function commonSessions(int $courseId): array
    {
        return DB::table('course_sessions')->where('course_id', $courseId)->whereNull('group_id')
            ->orderBy('day_of_week')->orderBy('start_time')->get()->map(fn ($s) => $this->brief($s))->values()->all();
    }

    public function brief(object $s): array
    {
        return [
            'id'          => (int) $s->id,
            'kind'        => $s->kind,
            'day_of_week' => (int) $s->day_of_week,
            'start_time'  => substr($s->start_time, 0, 5),
            'end_time'    => substr($s->end_time, 0, 5),
            'room'        => $s->room,
        ];
    }

    // ------------------------------------------------------------------ reads

    public function list(array $scope, $courseId, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $unassigned = (int) DB::table('course_enrollments')->where('course_id', $c->id)->whereNull('group_id')->count();
        return [
            'success' => true,
            'data'    => [
                'groups'     => $this->groupsOf((int) $c->id, true, $l),
                'unassigned' => $unassigned,
                'enrolled'   => (int) DB::table('course_enrollments')->where('course_id', $c->id)->count(),
            ],
        ];
    }

    public function roster(array $scope, $courseId, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $rows = DB::table('course_enrollments as e')->join('students as s', 's.id', '=', 'e.student_id')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('e.course_id', $c->id)->orderBy('u.full_name')
            ->get(['s.id', 'u.full_name', 's.student_number', 'e.group_id']);
        return [
            'success' => true,
            'data'    => $rows->map(fn ($r) => [
                'id'             => (int) $r->id,
                'full_name'      => $r->full_name,
                'student_number' => $r->student_number,
                'group_id'       => $r->group_id ? (int) $r->group_id : null,
            ])->values()->all(),
        ];
    }

    // ------------------------------------------------------------------ group CRUD

    private function cleanName($v): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $v));
    }

    public function create(array $scope, $courseId, array $d, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $name = $this->cleanName($d['name'] ?? '');
        if ($name === '' || mb_strlen($name) > 60) {
            return $this->fail($l, 'اسم المجموعة مطلوب (حتى 60 حرف).', 'Group name is required (max 60 characters).');
        }
        if (DB::table('course_groups')->where('course_id', $c->id)->where('name', $name)->exists()) {
            return $this->fail($l, 'توجد مجموعة بالاسم نفسه في هذه المادة.', 'A group with this name already exists in this course.', 409);
        }
        $cap = isset($d['capacity']) && $d['capacity'] !== '' && $d['capacity'] !== null ? (int) $d['capacity'] : null;
        if ($cap !== null && $cap < 1) {
            return $this->fail($l, 'يجب أن تكون السعة 1 أو أكثر.', 'Capacity must be at least 1.');
        }
        $order = (int) DB::table('course_groups')->where('course_id', $c->id)->max('sort_order') + 1;
        $id = DB::table('course_groups')->insertGetId([
            'course_id' => $c->id, 'name' => $name, 'capacity' => $cap, 'sort_order' => $order,
            'created_by_user_id' => $scope['userId'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        return ['success' => true, 'message' => $this->ar($l) ? 'تمت إضافة المجموعة.' : 'Group added.', 'data' => ['id' => $id]];
    }

    public function update(array $scope, $courseId, $gid, array $d, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $g = DB::table('course_groups')->where('course_id', $c->id)->where('id', (int) $gid)->first();
        if (!$g) {
            return $this->fail($l, 'المجموعة غير موجودة.', 'Group not found.', 404);
        }
        $fill = [];
        if (array_key_exists('name', $d)) {
            $name = $this->cleanName($d['name']);
            if ($name === '' || mb_strlen($name) > 60) {
                return $this->fail($l, 'اسم المجموعة مطلوب (حتى 60 حرف).', 'Group name is required (max 60 characters).');
            }
            if (DB::table('course_groups')->where('course_id', $c->id)->where('name', $name)->where('id', '!=', $g->id)->exists()) {
                return $this->fail($l, 'توجد مجموعة بالاسم نفسه في هذه المادة.', 'A group with this name already exists in this course.', 409);
            }
            $fill['name'] = $name;
        }
        if (array_key_exists('capacity', $d)) {
            $cap = ($d['capacity'] === null || $d['capacity'] === '') ? null : (int) $d['capacity'];
            if ($cap !== null) {
                $now = (int) DB::table('course_enrollments')->where('course_id', $c->id)->where('group_id', $g->id)->count();
                if ($cap < 1) {
                    return $this->fail($l, 'يجب أن تكون السعة 1 أو أكثر.', 'Capacity must be at least 1.');
                }
                if ($cap < $now) {
                    return $this->fail($l, "السعة أقل من عدد الطلاب الحاليين ($now).", "Capacity is below the current number of students ($now).");
                }
            }
            $fill['capacity'] = $cap;
        }
        if ($fill) {
            DB::table('course_groups')->where('id', $g->id)->update($fill + ['updated_at' => now()]);
            if (isset($fill['name'])) {
                // الاسم المعروض على الحصص (group_label) يتبع اسم المجموعة.
                DB::table('course_sessions')->where('group_id', $g->id)->update(['group_label' => $fill['name']]);
            }
        }
        return ['success' => true, 'message' => $this->ar($l) ? 'تم تعديل المجموعة.' : 'Group updated.', 'data' => ['id' => (int) $g->id]];
    }

    public function delete(array $scope, $courseId, $gid, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $g = DB::table('course_groups')->where('course_id', $c->id)->where('id', (int) $gid)->first();
        if (!$g) {
            return $this->fail($l, 'المجموعة غير موجودة.', 'Group not found.', 404);
        }
        if (DB::table('course_enrollments')->where('course_id', $c->id)->where('group_id', $g->id)->exists()) {
            return $this->fail($l, 'يوجد طلاب في هذه المجموعة — انقلهم إلى مجموعة أخرى أولًا.', 'This group still has students — move them to another group first.', 409);
        }
        if (DB::table('course_sessions')->where('group_id', $g->id)->exists()) {
            return $this->fail($l, 'لهذه المجموعة حصص في الجدول — احذفها أولًا.', 'This group still has timetable sessions — delete them first.', 409);
        }
        DB::table('course_groups')->where('id', $g->id)->delete();
        return ['success' => true, 'message' => $this->ar($l) ? 'تم حذف المجموعة.' : 'Group deleted.', 'data' => null];
    }

    // ------------------------------------------------------------------ assignment

    /**
     * يحاول يحط طالب في مجموعة (أو يشيله منها لو $groupId = null) مع فحص السعة والتعارض.
     * @return array{ok:bool,reason?:string,clashes?:array}
     */
    private function tryAssign(Course $c, int $studentId, ?int $groupId, array &$counts, ?int $capacity, bool $checkClash = true): array
    {
        if ($groupId === null) {
            DB::table('course_enrollments')->where('course_id', $c->id)->where('student_id', $studentId)->update(['group_id' => null, 'updated_at' => now()]);
            return ['ok' => true];
        }
        $current = DB::table('course_enrollments')->where('course_id', $c->id)->where('student_id', $studentId)->value('group_id');
        if ((int) $current === $groupId) {
            return ['ok' => true];
        }
        if ($capacity !== null && ($counts[$groupId] ?? 0) >= $capacity) {
            return ['ok' => false, 'reason' => 'full'];
        }
        if ($checkClash) {
            $clashes = $this->clashesBetween($this->groupSessions((int) $c->id, $groupId), $this->studentSessions($studentId, (int) $c->id));
            if ($clashes) {
                return ['ok' => false, 'reason' => 'clash', 'clashes' => $clashes];
            }
        }
        DB::table('course_enrollments')->where('course_id', $c->id)->where('student_id', $studentId)->update(['group_id' => $groupId, 'updated_at' => now()]);
        if ($current) {
            $counts[(int) $current] = max(0, ($counts[(int) $current] ?? 1) - 1);
        }
        $counts[$groupId] = ($counts[$groupId] ?? 0) + 1;
        return ['ok' => true];
    }

    private function reasonText(array $r, string $l): string
    {
        if ($r['reason'] === 'full') {
            return $this->ar($l) ? 'المجموعة اكتملت' : 'Group is full';
        }
        $codes = implode(', ', array_column($r['clashes'] ?? [], 'code'));
        return $this->ar($l) ? "تعارض مواعيد مع: $codes" : "Schedule clash with: $codes";
    }

    /** نقل طلاب لمجموعة (groupId = null = إزالة من المجموعة). الطلاب لازم يكونوا مسجّلين في المادة. */
    public function assign(array $scope, $courseId, $groupId, array $studentIds, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $gid = $groupId ? (int) $groupId : null;
        $g = null;
        if ($gid) {
            $g = DB::table('course_groups')->where('course_id', $c->id)->where('id', $gid)->first();
            if (!$g) {
                return $this->fail($l, 'المجموعة غير موجودة.', 'Group not found.', 404);
            }
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds))));
        if (!$ids) {
            return $this->fail($l, 'اختار طالب واحد على الأقل.', 'Select at least one student.');
        }
        $valid = DB::table('course_enrollments')->where('course_id', $c->id)->whereIn('student_id', $ids)->pluck('student_id')->map(fn ($v) => (int) $v)->all();

        $counts = $this->counts((int) $c->id);
        $cap = $g && $g->capacity !== null ? (int) $g->capacity : null;
        $done = 0;
        $skipped = [];
        foreach ($ids as $sid) {
            if (!in_array($sid, $valid, true)) {
                $skipped[] = ['student_id' => $sid, 'reason' => $this->ar($l) ? 'غير مسجّل في المادة' : 'Not enrolled in this course'];
                continue;
            }
            $r = $this->tryAssign($c, $sid, $gid, $counts, $cap);
            if ($r['ok']) {
                $done++;
                if ($gid) {
                    $this->notifyStudent($c, $sid, $g->name);
                }
            } else {
                $skipped[] = ['student_id' => $sid, 'reason' => $this->reasonText($r, $l)];
            }
        }
        return [
            'success' => true,
            'message' => $this->ar($l) ? "تم نقل {$done} طالب" . ($skipped ? " وتخطّي " . count($skipped) : '') . '.' : "{$done} student(s) assigned" . ($skipped ? ', ' . count($skipped) . ' skipped' : '') . '.',
            'data'    => ['assigned' => $done, 'skipped' => $skipped],
        ];
    }

    /** يوزّع الطلاب اللي من غير مجموعة على مجموعات المادة بالتساوي (بيحترم السعة والتعارض). */
    public function autoDistribute(array $scope, $courseId, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $groups = DB::table('course_groups')->where('course_id', $c->id)->orderBy('sort_order')->get();
        if ($groups->isEmpty()) {
            return $this->fail($l, 'أضف مجموعات للمادة الأول.', 'Add groups to the course first.');
        }
        $ids = DB::table('course_enrollments as e')->join('students as s', 's.id', '=', 'e.student_id')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('e.course_id', $c->id)->whereNull('e.group_id')->orderBy('u.full_name')->pluck('s.id')->map(fn ($v) => (int) $v)->all();
        if (!$ids) {
            return ['success' => true, 'message' => $this->ar($l) ? 'كل الطلاب موزّعين بالفعل.' : 'Every student already has a group.', 'data' => ['assigned' => 0, 'skipped' => []]];
        }

        $counts = $this->counts((int) $c->id);
        $done = 0;
        $skipped = [];
        foreach ($ids as $sid) {
            // الأقل ازدحامًا الأول؛ لو متعارضة أو ممتلئة جرّب اللي بعدها.
            $order = $groups->sortBy(fn ($g) => $counts[(int) $g->id] ?? 0)->values();
            $placed = false;
            $lastReason = null;
            foreach ($order as $g) {
                $r = $this->tryAssign($c, $sid, (int) $g->id, $counts, $g->capacity !== null ? (int) $g->capacity : null);
                if ($r['ok']) {
                    $placed = true;
                    $done++;
                    $this->notifyStudent($c, $sid, $g->name);
                    break;
                }
                $lastReason = $r;
            }
            if (!$placed) {
                $skipped[] = ['student_id' => $sid, 'reason' => $lastReason ? $this->reasonText($lastReason, $l) : ''];
            }
        }
        return [
            'success' => true,
            'message' => $this->ar($l) ? "تم توزيع {$done} طالب" . ($skipped ? ' وتعذّر توزيع ' . count($skipped) : '') . '.' : "{$done} student(s) distributed" . ($skipped ? ', ' . count($skipped) . ' could not be placed' : '') . '.',
            'data'    => ['assigned' => $done, 'skipped' => $skipped],
        ];
    }

    private function notifyStudent(Course $c, int $studentId, string $groupName): void
    {
        try {
            $uid = DB::table('students')->where('id', $studentId)->value('user_id');
            if ($uid) {
                $this->notifications->notify(
                    (int) $uid,
                    'course_timetable',
                    'تم تحديد مجموعتك في المادة',
                    $c->code . ' — ' . ($c->name_ar ?: $c->name_en) . ' · ' . $groupName,
                    '/student/timetable',
                    'normal'
                );
            }
        } catch (\Throwable $e) {
            // الإشعارات ماينفعش تكسر التوزيع
        }
    }
}
