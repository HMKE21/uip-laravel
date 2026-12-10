<?php

namespace App\Services;

use App\Models\Course;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * جدول المحاضرات (course_sessions).
 *
 *  - الكتابة (إضافة / تعديل / حذف): مديرو المادة بس (مدرّس المادة، الكلية، الجامعة) — نفس CourseService::manageableCourse.
 *  - القراءة: مديرو المادة يشوفوا جدول موادهم، والطالب يشوف حصص المواد المسجّل فيها اللي تخصه (حصص المادة العامة + حصص مجموعته).
 *
 * قواعد المنع وقت الحفظ (409/422):
 *   1) الحصة لازم تكون داخل نافذة الدراسة وأيامها (TimetableSettingsService — الافتراضي 09:00–15:00).
 *   2) القاعة ما تتحجزش مرتين في نفس الوقت.   3) عضو هيئة التدريس ما يدرّسش حصتين في نفس الوقت.
 *   4) نفس المادة: حصة عامة ما تتداخلش مع أي حصة، وحصتين لنفس المجموعة ما يتداخلوش.
 *   5) تعارض الطلاب: الحصة الجديدة ما تتعارضش مع جدول أي طالب من اللي هتخصهم (مسجّلين في المادة / في المجموعة).
 *   6) تعارض الدفعة: حصتين لنفس الدفعة (نفس الكلية + القسم + الفرقة + الفصل) ما يتداخلوش إلا لو في مجموعتين مختلفتين؛
 *      وللمواد الاختيارية المدير يقدر يأكّد التداخل (allow_cohort_overlap).
 *
 * القراءة بتتفلتر بالدفعة (كلية / قسم / فرقة / فصل / مجموعة) وبالدكتور وبالقاعة، وللإدارة بجدول طالب معيّن (student_id).
 *
 * `$scope` هو نفس الـ array اللي CourseApiController::scope() بيبنيه.
 */
class CourseTimetableService
{
    public const KINDS = ['lecture', 'section', 'lab', 'tutorial'];

    public function __construct(
        private CourseService $courses,
        private NotificationService $notifications,
        private CourseGroupService $groups,
        private TimetableSettingsService $settings
    ) {
    }

    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function fail(string $l, string $ar, string $en, int $code = 422, $data = null): array
    {
        return ['success' => false, 'message' => $this->ar($l) ? $ar : $en, 'code' => $code, 'data' => $data];
    }

    // ------------------------------------------------------------------ helpers

    /** "09:00:00" → "09:00" */
    private static function hm(?string $t): string
    {
        return substr((string) $t, 0, 5);
    }

    private static function minutes(string $hm): int
    {
        [$h, $m] = array_map('intval', explode(':', substr($hm, 0, 5)));
        return $h * 60 + $m;
    }

    /** أي تاريخ (Y-m-d أو datetime/ISO) → Y-m-d، أو null لو فاضي/غير صالح. */
    private static function ymd(?string $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        return preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m) ? $m[1] : null;
    }

    private static function normRoom(?string $r): string
    {
        return mb_strtolower(trim((string) $r));
    }

    private function courseName(object $c, string $l): string
    {
        return $this->ar($l) ? ($c->name_ar ?: $c->name_en) : ($c->name_en ?: (string) $c->name_ar);
    }

    private function present(object $s, array $staffNames, array $groupNames, string $l, bool $canEdit, array $clashes = [], array $meta = []): array
    {
        return [
            'id'            => (int) $s->id,
            'course_id'     => (int) $s->course_id,
            'course'        => [
                'id'   => (int) $s->course_id,
                'code' => $s->course_code,
                'name' => $this->courseName((object) ['name_ar' => $s->course_name_ar, 'name_en' => $s->course_name_en], $l),
            ],
            'kind'          => $s->kind,
            'day_of_week'   => (int) $s->day_of_week,
            'start_time'    => self::hm($s->start_time),
            'end_time'      => self::hm($s->end_time),
            'room'          => $s->room,
            'group_id'      => $s->group_id ? (int) $s->group_id : null,
            'group_name'    => $s->group_id ? ($groupNames[(int) $s->group_id] ?? $s->group_label) : null,
            'group_label'   => $s->group_label,
            'staff_id'      => $s->academic_staff_id ? (int) $s->academic_staff_id : null,
            'staff_name'    => $s->academic_staff_id ? ($staffNames[(int) $s->academic_staff_id] ?? null) : null,
            'starts_on'     => $s->starts_on,
            'ends_on'       => $s->ends_on,
            'notes'         => $s->notes,
            'can_edit'      => $canEdit,
            'clashes_with'  => $clashes,
            'cohort'        => [
                'faculty_id'    => $s->course_faculty_id ? (int) $s->course_faculty_id : null,
                'faculty'       => $s->course_faculty_id ? ($meta['faculties'][(int) $s->course_faculty_id] ?? null) : null,
                'department_id' => $s->course_department_id ? (int) $s->course_department_id : null,
                'department'    => $s->course_department_id ? ($meta['departments'][(int) $s->course_department_id] ?? null) : null,
                'academic_year' => $s->course_year !== null ? (int) $s->course_year : null,
                'semester'      => $s->course_semester !== null ? (int) $s->course_semester : null,
            ],
        ];
    }

    private function baseSessions()
    {
        return DB::table('course_sessions as s')
            ->join('courses as c', 'c.id', '=', 's.course_id')
            ->select('s.*', 'c.code as course_code', 'c.name_en as course_name_en', 'c.name_ar as course_name_ar', 'c.faculty_id as course_faculty_id', 'c.department_id as course_department_id', 'c.academic_year as course_year', 'c.semester as course_semester', 'c.created_by_user_id as course_creator')
            ->orderBy('s.day_of_week')->orderBy('s.start_time');
    }

    private function staffNames(array $staffIds): array
    {
        $staffIds = array_values(array_unique(array_filter($staffIds)));
        if (!$staffIds) {
            return [];
        }
        return DB::table('academic_staff as a')->join('users as u', 'u.id', '=', 'a.user_id')
            ->whereIn('a.id', $staffIds)->pluck('u.full_name', 'a.id')
            ->mapWithKeys(fn ($v, $k) => [(int) $k => $v])->all();
    }

    private function groupNames(array $groupIds): array
    {
        $groupIds = array_values(array_unique(array_filter($groupIds)));
        if (!$groupIds) {
            return [];
        }
        return DB::table('course_groups')->whereIn('id', $groupIds)->pluck('name', 'id')
            ->mapWithKeys(fn ($v, $k) => [(int) $k => $v])->all();
    }

    /** شرط \"المادة تخص الكلية دي\": مواد الكلية + المواد العامة (من غير كلية) اللي فيها طلاب من الكلية دي. لازم alias الجدول c. */
    private function inFaculty($w, int $facultyId): void
    {
        $w->where('c.faculty_id', $facultyId)->orWhere(function ($x) use ($facultyId) {
            $x->whereNull('c.faculty_id')->whereExists(function ($e) use ($facultyId) {
                $e->select(DB::raw(1))->from('course_enrollments as ce')->join('students as st', 'st.id', '=', 'ce.student_id')
                    ->whereColumn('ce.course_id', 'c.id')->where('st.faculty_id', $facultyId);
            });
        });
    }

    /** أسماء الكليات والأقسام (id => اسم) للغة المطلوبة. */
    private function metaNames(array $facultyIds, array $departmentIds, string $l): array
    {
        $nm = fn ($r) => $this->ar($l) ? ($r->name_ar ?: $r->name_en) : ($r->name_en ?: $r->name_ar);
        $facultyIds = array_values(array_unique(array_map('intval', array_filter($facultyIds))));
        $departmentIds = array_values(array_unique(array_map('intval', array_filter($departmentIds))));
        return [
            'faculties'   => $facultyIds ? DB::table('faculties')->whereIn('id', $facultyIds)->get(['id', 'name_ar', 'name_en'])->mapWithKeys(fn ($r) => [(int) $r->id => $nm($r)])->all() : [],
            'departments' => $departmentIds ? DB::table('departments')->whereIn('id', $departmentIds)->get(['id', 'name_ar', 'name_en'])->mapWithKeys(fn ($r) => [(int) $r->id => $nm($r)])->all() : [],
        ];
    }

    /** قوائم الفلاتر (كلية / قسم / فرقة / فصل / مجموعة / دكتور / قاعة) من المواد اللي المستخدم يقدر يشوفها — مش من النتيجة المفلترة. */
    private function filterOptions(array $scope, string $l): ?array
    {
        try {
            $cq = DB::table('courses as c')->where('c.university_id', $scope['universityId'])->where('c.status', 'active');
            if ($scope['role'] === 'faculty') {
                $fid = (int) $scope['facultyId'];
                $cq->where(function ($w) use ($fid) {
                    $this->inFaculty($w, $fid);
                });
            } elseif ($scope['role'] === 'academic_staff') {
                $mine = DB::table('course_staff')->where('academic_staff_id', $scope['staffId'])->pluck('course_id')->all();
                $cq->where(function ($w) use ($mine, $scope) {
                    $w->whereIn('c.id', $mine)->orWhere('c.created_by_user_id', $scope['userId']);
                });
            }
            $rows = $cq->limit(2000)->get(['c.id', 'c.faculty_id', 'c.department_id', 'c.academic_year', 'c.semester']);
            $ids = $rows->pluck('id')->map(fn ($v) => (int) $v)->all();

            $facIds = $rows->pluck('faculty_id')->filter()->unique()->values()->all();
            if ($scope['role'] === 'faculty' && !empty($scope['facultyId'])) {
                $facIds[] = (int) $scope['facultyId'];
            }
            $meta = $this->metaNames($facIds, $rows->pluck('department_id')->filter()->unique()->values()->all(), $l);
            $deptRows = $meta['departments'] ? DB::table('departments')->whereIn('id', array_keys($meta['departments']))->pluck('faculty_id', 'id') : collect();

            $staffIds = $ids ? DB::table('course_staff')->whereIn('course_id', $ids)->distinct()->limit(500)->pluck('academic_staff_id')->map(fn ($v) => (int) $v)->all() : [];
            $staffNames = $this->staffNames($staffIds);
            $rooms = $ids ? DB::table('course_sessions')->whereIn('course_id', $ids)->whereNotNull('room')->where('room', '!=', '')->distinct()->orderBy('room')->limit(300)->pluck('room')->all() : [];
            $groups = $ids ? DB::table('course_groups')->whereIn('course_id', $ids)->orderBy('name')->limit(1500)->get(['id', 'course_id', 'name']) : collect();

            $sortName = fn ($a, $b) => strcmp((string) $a['name'], (string) $b['name']);
            $faculties = collect($meta['faculties'])->map(fn ($n, $id) => ['id' => (int) $id, 'name' => $n])->values()->all();
            $departments = collect($meta['departments'])->map(fn ($n, $id) => ['id' => (int) $id, 'faculty_id' => isset($deptRows[$id]) ? (int) $deptRows[$id] : null, 'name' => $n])->values()->all();
            $staff = collect($staffNames)->map(fn ($n, $id) => ['id' => (int) $id, 'name' => $n])->values()->all();
            usort($faculties, $sortName);
            usort($departments, $sortName);
            usort($staff, $sortName);

            return [
                'faculties'    => $faculties,
                'departments'  => $departments,
                'years'        => $rows->pluck('academic_year')->filter()->map(fn ($v) => (int) $v)->unique()->sort()->values()->all(),
                'semesters'    => $rows->pluck('semester')->filter()->map(fn ($v) => (int) $v)->unique()->sort()->values()->all(),
                'groups'       => $groups->map(fn ($g) => ['id' => (int) $g->id, 'course_id' => (int) $g->course_id, 'name' => $g->name])->values()->all(),
                'staff'        => $staff,
                'rooms'        => array_values($rooms),
                'unclassified' => $rows->filter(fn ($r) => !$r->academic_year || !$r->semester)->count(),
            ];
        } catch (\Throwable $e) {
            Log::warning('[timetable] filter options failed: ' . $e->getMessage());
            return null;
        }
    }

    // -------------------------------------------------------------------- reads

    /**
     * الجدول الأسبوعي حسب دور المستخدم.
     * $filters: course_id, day, kind, group_id, faculty_id, department_id, academic_year, semester, staff_id, room, student_id.
     * كل دفعة (كلية + قسم + فرقة + فصل + مجموعة) ليها جدولها: الفلاتر بتختار الدفعة، والإدارة تقدر تعرض جدول طالب بعينه.
     */
    public function timetable(array $scope, array $filters, string $l): array
    {
        $q = $this->baseSessions()->where('c.university_id', $scope['universityId']);
        $managedStaffCourseIds = null;
        $asStudentId = null; // جدول طالب بعينه: الطالب نفسه، أو مدير بيعرض جدول طالب

        switch ($scope['role']) {
            case 'student':
                // الطالب بيشوف حصص المادة العامة + حصص مجموعته بس.
                $asStudentId = (int) $scope['studentId'];
                break;
            case 'faculty':
                // مواد الكلية + المواد العامة اللي طلاب الكلية مسجّلين فيها (قبل كده كانت بتختفي من جدول الكلية).
                $myFaculty = (int) $scope['facultyId'];
                $q->where(function ($w) use ($myFaculty) {
                    $this->inFaculty($w, $myFaculty);
                });
                break;
            case 'academic_staff':
                $managedStaffCourseIds = DB::table('course_staff')->where('academic_staff_id', $scope['staffId'])->pluck('course_id')->all();
                $q->where(function ($w) use ($scope, $managedStaffCourseIds) {
                    $w->whereIn('s.course_id', $managedStaffCourseIds)
                      ->orWhere('c.created_by_user_id', $scope['userId'])
                      ->orWhere('s.academic_staff_id', $scope['staffId']);
                });
                break;
            case 'university':
                break;
            default:
                return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }

        // عرض جدول طالب معيّن (للجامعة والكلية بس؛ الكلية لطلاب كليتها فقط).
        if (!empty($filters['student_id']) && $scope['role'] !== 'student') {
            if (!in_array($scope['role'], ['university', 'faculty'], true)) {
                return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
            }
            $st = DB::table('students')->where('id', (int) $filters['student_id'])->where('university_id', $scope['universityId'])->first(['id', 'faculty_id']);
            if (!$st || ($scope['role'] === 'faculty' && (int) $st->faculty_id !== (int) $scope['facultyId'])) {
                return $this->fail($l, 'الطالب غير موجود.', 'Student not found.', 404);
            }
            $asStudentId = (int) $st->id;
        }
        if ($asStudentId) {
            $q->where('c.status', 'active')
                ->join('course_enrollments as e', function ($j) use ($asStudentId) {
                    $j->on('e.course_id', '=', 's.course_id')->where('e.student_id', '=', $asStudentId);
                })
                ->where(function ($w) {
                    $w->whereNull('s.group_id')->orWhereColumn('s.group_id', 'e.group_id');
                });
        }

        if (!empty($filters['course_id'])) {
            $q->where('s.course_id', (int) $filters['course_id']);
        }
        if (!empty($filters['day'])) {
            $q->where('s.day_of_week', (int) $filters['day']);
        }
        if (!empty($filters['kind']) && in_array($filters['kind'], self::KINDS, true)) {
            $q->where('s.kind', $filters['kind']);
        }
        if (!empty($filters['group_id'])) {
            $q->where('s.group_id', (int) $filters['group_id']);
        }

        // الدفعة: كلية / قسم / فرقة / فصل.
        if (!empty($filters['faculty_id'])) {
            $fid = (int) $filters['faculty_id'];
            $q->where(function ($w) use ($fid) {
                $this->inFaculty($w, $fid);
            });
        }
        if (!empty($filters['department_id'])) {
            $did = (int) $filters['department_id'];
            $dfac = (int) DB::table('departments')->where('id', $did)->value('faculty_id');
            // مادة القسم + المواد المشتركة لكل أقسام الكلية.
            $q->where(function ($w) use ($did, $dfac) {
                $w->where('c.department_id', $did)->orWhere(function ($x) use ($dfac) {
                    $x->whereNull('c.department_id')->where('c.faculty_id', $dfac);
                });
            });
        }
        if (!empty($filters['academic_year'])) {
            $q->where('c.academic_year', (int) $filters['academic_year']);
        }
        if (!empty($filters['semester'])) {
            $q->where('c.semester', (int) $filters['semester']);
        }
        // جدول دكتور / جدول قاعة.
        if (!empty($filters['staff_id'])) {
            $q->where('s.academic_staff_id', (int) $filters['staff_id']);
        }
        if (isset($filters['room']) && trim((string) $filters['room']) !== '') {
            $q->whereRaw('LOWER(TRIM(s.room)) = ?', [self::normRoom((string) $filters['room'])]);
        }

        $rows = $q->get();
        $names = $this->staffNames($rows->pluck('academic_staff_id')->map(fn ($v) => $v ? (int) $v : null)->all());
        $gnames = $this->groupNames($rows->pluck('group_id')->map(fn ($v) => $v ? (int) $v : null)->all());
        $meta = $this->metaNames($rows->pluck('course_faculty_id')->all(), $rows->pluck('course_department_id')->all(), $l);

        $clashes = $asStudentId ? $this->studentClashes($rows->all()) : [];

        $data = [];
        foreach ($rows as $s) {
            $canEdit = $this->canEditRow($scope, $s, $managedStaffCourseIds);
            $data[] = $this->present($s, $names, $gnames, $l, $canEdit, $clashes[(int) $s->id] ?? [], $meta);
        }

        $out = [
            'sessions'    => $data,
            'clash_count' => count(array_filter($data, fn ($x) => !empty($x['clashes_with']))),
            'config'      => $this->settings->forScope($scope),
        ];

        if ($scope['role'] !== 'student') {
            $out['options'] = $this->filterOptions($scope, $l);
        }

        if ($scope['role'] === 'student') {
            $out['needs_group'] = $this->needsGroup((int) $scope['studentId'], $l);
            // الدورة الدراسية (مصروفات ← سداد ← تسجيل ← اعتماد ← جدول) — أي مشكلة فيها ماتكسرش عرض الجدول نفسه.
            try {
                $out['cycle'] = app(AcademicCycleService::class)->studentCycle($scope, $l);
            } catch (\Throwable $e) {
                Log::warning('[timetable] cycle failed: ' . $e->getMessage());
                $out['cycle'] = null;
            }
        }
        return ['success' => true, 'data' => $out];
    }

    /** مواد الطالب اللي ليها مجموعات وهو لسه ماتحطش في واحدة (جدوله ناقص). */
    private function needsGroup(int $studentId, string $l): array
    {
        return DB::table('course_enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
            ->where('e.student_id', $studentId)->whereNull('e.group_id')->where('c.status', 'active')
            ->whereExists(fn ($w) => $w->select(DB::raw(1))->from('course_groups as g')->whereColumn('g.course_id', 'c.id'))
            ->get(['c.id', 'c.code', 'c.name_ar', 'c.name_en'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'code' => $c->code, 'name' => $this->courseName($c, $l)])->values()->all();
    }

    public function listForCourse(array $scope, $courseId, string $l): array
    {
        $access = $this->courseAccess($scope, $courseId, $l);
        if (isset($access['success'])) {
            return $access;
        }
        [$course, $canManage, $studentGroupId] = $access;
        $q = $this->baseSessions()->where('s.course_id', $course->id);
        if (!$canManage) {
            $q->where(function ($w) use ($studentGroupId) {
                $w->whereNull('s.group_id');
                if ($studentGroupId) {
                    $w->orWhere('s.group_id', $studentGroupId);
                }
            });
        }
        $rows = $q->get();
        $names = $this->staffNames($rows->pluck('academic_staff_id')->map(fn ($v) => $v ? (int) $v : null)->all());
        $gnames = $this->groupNames($rows->pluck('group_id')->map(fn ($v) => $v ? (int) $v : null)->all());
        $meta = $this->metaNames($rows->pluck('course_faculty_id')->all(), $rows->pluck('course_department_id')->all(), $l);
        return [
            'success' => true,
            'data'    => $rows->map(fn ($s) => $this->present($s, $names, $gnames, $l, $canManage, [], $meta))->values()->all(),
        ];
    }

    /**
     * المواد اللي بتديرها وفيها نقص في الجدول: من غير حصص، أو طلاب من غير مجموعة، أو مجموعة من غير حصص.
     * ده اللي بيمنع "مادة اتحطت وطلاب سجّلوا وملهاش مكان في الجدول".
     */
    public function coverage(array $scope, string $l): array
    {
        $q = DB::table('courses as c')->where('c.university_id', $scope['universityId'])->where('c.status', 'active');
        switch ($scope['role']) {
            case 'university':
                break;
            case 'faculty':
                $q->where('c.faculty_id', $scope['facultyId']);
                break;
            case 'academic_staff':
                $mine = DB::table('course_staff')->where('academic_staff_id', $scope['staffId'])->pluck('course_id')->all();
                $q->where(function ($w) use ($mine, $scope) {
                    $w->whereIn('c.id', $mine)->orWhere('c.created_by_user_id', $scope['userId']);
                });
                break;
            default:
                return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $rows = $q->selectRaw('c.id, c.code, c.name_ar, c.name_en,
                (SELECT COUNT(*) FROM course_sessions s WHERE s.course_id = c.id) as sessions_count,
                (SELECT COUNT(*) FROM course_sessions s WHERE s.course_id = c.id AND s.group_id IS NULL) as common_count,
                (SELECT COUNT(*) FROM course_groups g WHERE g.course_id = c.id) as groups_count,
                (SELECT COUNT(*) FROM course_enrollments e WHERE e.course_id = c.id) as students_count,
                (SELECT COUNT(*) FROM course_enrollments e WHERE e.course_id = c.id AND e.group_id IS NULL) as unassigned_count')
            ->orderBy('c.code')->limit(500)->get();

        $items = [];
        foreach ($rows as $c) {
            $issues = [];
            if ((int) $c->sessions_count === 0) {
                $issues[] = 'no_schedule';
            }
            if ((int) $c->groups_count > 0) {
                if ((int) $c->unassigned_count > 0) {
                    $issues[] = 'unassigned_students';
                }
                if ((int) $c->common_count === 0) {
                    $bare = DB::table('course_groups as g')->where('g.course_id', $c->id)
                        ->whereNotExists(fn ($w) => $w->select(DB::raw(1))->from('course_sessions as s')->whereColumn('s.group_id', 'g.id'))->count();
                    if ($bare > 0 && (int) $c->sessions_count > 0) {
                        $issues[] = 'group_without_sessions';
                    }
                }
            }
            if ($issues) {
                $items[] = [
                    'course'           => ['id' => (int) $c->id, 'code' => $c->code, 'name' => $this->courseName($c, $l)],
                    'sessions_count'   => (int) $c->sessions_count,
                    'groups_count'     => (int) $c->groups_count,
                    'students_count'   => (int) $c->students_count,
                    'unassigned_count' => (int) $c->unassigned_count,
                    'issues'           => $issues,
                ];
            }
        }
        return ['success' => true, 'data' => ['items' => $items, 'total_courses' => $rows->count()]];
    }

    // ------------------------------------------------------------------- access

    /** @return array{0: Course, 1: bool, 2: ?int}|array */
    private function courseAccess(array $scope, $courseId, string $l): array
    {
        if ($scope['role'] === 'student') {
            $c = Course::where('university_id', $scope['universityId'])->find((int) $courseId);
            if (!$c || $c->status !== 'active') {
                return $this->fail($l, 'المادة غير موجودة.', 'Course not found.', 404);
            }
            $enr = DB::table('course_enrollments')->where('course_id', $c->id)->where('student_id', $scope['studentId'])->first();
            if (!$enr) {
                return $this->fail($l, 'يجب أن تكون مسجّلًا في المادة لترى جدولها.', 'You must be enrolled in this course to see its timetable.', 403);
            }
            return [$c, false, $enr->group_id ? (int) $enr->group_id : null];
        }
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        return [$c, true, null];
    }

    private function canEditRow(array $scope, object $s, ?array $staffCourseIds): bool
    {
        switch ($scope['role']) {
            case 'university':
                return true;
            case 'faculty':
                return $s->course_faculty_id !== null && (int) $s->course_faculty_id === (int) $scope['facultyId'];
            case 'academic_staff':
                if ($s->course_creator && (int) $s->course_creator === (int) $scope['userId']) {
                    return true;
                }
                return in_array((int) $s->course_id, array_map('intval', $staffCourseIds ?? []), true);
        }
        return false;
    }

    // --------------------------------------------------------------- validation

    /** @return array|null  null لو سليم، أو array فيها success=false */
    private function validate(Course $course, array $d, string $l, ?int $ignoreId, bool $allowCohort = false): ?array
    {
        $kind = $d['kind'];
        $day = (int) $d['day_of_week'];
        $start = self::hm($d['start_time']);
        $end = self::hm($d['end_time']);

        if (!in_array($kind, self::KINDS, true)) {
            return $this->fail($l, 'نوع الحصة غير صحيح.', 'Invalid session type.');
        }
        if ($day < 1 || $day > 7) {
            return $this->fail($l, 'اليوم غير صحيح.', 'Invalid day.');
        }
        if (self::minutes($end) <= self::minutes($start)) {
            return $this->fail($l, 'يجب أن يكون وقت النهاية بعد وقت البداية.', 'End time must be after start time.');
        }
        if (!empty($d['starts_on']) && !empty($d['ends_on']) && $d['ends_on'] < $d['starts_on']) {
            return $this->fail($l, 'تاريخ النهاية قبل تاريخ البداية.', 'End date is before the start date.');
        }

        // (1) نافذة الدراسة وأيامها.
        if ($bad = $this->settings->validateSlot($this->settings->forCourse($course), $day, $start, $end, $l)) {
            return $bad;
        }

        // المجموعة لازم تكون تابعة للمادة.
        $groupId = !empty($d['group_id']) ? (int) $d['group_id'] : null;
        if ($groupId && !DB::table('course_groups')->where('id', $groupId)->where('course_id', $course->id)->exists()) {
            return $this->fail($l, 'هذه المجموعة غير تابعة للمادة.', 'This group does not belong to the course.');
        }

        $staffId = !empty($d['academic_staff_id']) ? (int) $d['academic_staff_id'] : null;
        if ($staffId && !DB::table('course_staff')->where('course_id', $course->id)->where('academic_staff_id', $staffId)->exists()) {
            return $this->fail($l, 'عضو هيئة التدريس غير مُعيَّن على هذه المادة.', 'This staff member is not assigned to the course.');
        }

        $cand = (object) [
            'day_of_week' => $day, 'start_time' => $start, 'end_time' => $end,
            'starts_on' => $d['starts_on'] ?? null, 'ends_on' => $d['ends_on'] ?? null,
        ];

        // (2)(3)(4) قاعة / مدرّس / نفس المادة — مع باقي حصص نفس اليوم في الجامعة.
        $others = DB::table('course_sessions as s')->join('courses as c', 'c.id', '=', 's.course_id')
            ->where('c.university_id', $course->university_id)->where('s.day_of_week', $day)
            ->when($ignoreId, fn ($q) => $q->where('s.id', '!=', $ignoreId))
            ->select('s.*', 'c.code as course_code')->get();

        $room = self::normRoom($d['room'] ?? null);
        foreach ($others as $o) {
            if (!CourseGroupService::clash($cand, $o)) {
                continue;
            }
            $range = self::hm($o->start_time) . '–' . self::hm($o->end_time);
            if ($room !== '' && $room === self::normRoom($o->room)) {
                return $this->fail(
                    $l,
                    "القاعة محجوزة في نفس الوقت لمادة {$o->course_code} ({$o->room}، {$range}).",
                    "The room is already booked at that time by {$o->course_code} ({$o->room}, {$range}).",
                    409
                );
            }
            if ($staffId && (int) $o->academic_staff_id === $staffId) {
                return $this->fail(
                    $l,
                    "لدى عضو هيئة التدريس حصة أخرى في الوقت نفسه ({$o->course_code}، {$range}).",
                    "This staff member already teaches {$o->course_code} at that time ($range).",
                    409
                );
            }
            if ((int) $o->course_id === (int) $course->id) {
                $sameScope = $groupId === null || $o->group_id === null || (int) $o->group_id === $groupId;
                if ($sameScope) {
                    return $this->fail(
                        $l,
                        "تتداخل الحصة مع حصة أخرى للمادة/المجموعة نفسها ({$range}).",
                        "This overlaps another session of the same course/group ($range).",
                        409
                    );
                }
            }
        }

        // (6) تعارض الدفعة (نفس الكلية/القسم/الفرقة/الفصل) — حتى لو لسه مفيش طلاب مسجّلين.
        if (!$allowCohort && ($bad = $this->cohortClash($course, $groupId, $cand, $l))) {
            return $bad;
        }

        // (5) تعارض الطلاب اللي هتخصهم الحصة.
        return $this->studentImpact($course, $groupId, $cand, $l);
    }

    /**
     * حصتين لنفس الدفعة (كلية + قسم + فرقة + فصل) في نفس الوقت = جدول مستحيل للدفعة دي، حتى قبل ما حد يسجّل.
     * المجموعتين المختلفتين (مجموعة أ / ب) مسموح تتوازى. المادة العامة (من غير مجموعة) بتتعارض مع أي حاجة في الدفعة.
     * بيتخطّى لو المادة ملهاش كلية / فرقة / فصل (الدفعة غير معروفة). الاختيارية: المدير يأكّد بـ allow_cohort_overlap.
     */
    private function cohortClash(Course $course, ?int $groupId, object $cand, string $l): ?array
    {
        if (!$course->faculty_id || !$course->academic_year || !$course->semester) {
            return null;
        }
        $rows = DB::table('course_sessions as s')->join('courses as c', 'c.id', '=', 's.course_id')
            ->where('c.university_id', $course->university_id)->where('c.status', 'active')
            ->where('s.course_id', '!=', $course->id)->where('s.day_of_week', (int) $cand->day_of_week)
            ->where('c.faculty_id', $course->faculty_id)->where('c.academic_year', $course->academic_year)->where('c.semester', $course->semester)
            ->when($course->department_id, fn ($x) => $x->where(function ($w) use ($course) {
                $w->whereNull('c.department_id')->orWhere('c.department_id', $course->department_id);
            }))
            ->select('s.*', 'c.code as course_code')->get();
        if ($rows->isEmpty()) {
            return null;
        }

        $gn = $this->groupNames(array_merge([$groupId], $rows->pluck('group_id')->map(fn ($v) => $v ? (int) $v : null)->all()));
        $mine = $groupId ? mb_strtolower(trim((string) ($gn[$groupId] ?? ''))) : null;
        foreach ($rows as $o) {
            if (!CourseGroupService::clash($cand, $o)) {
                continue;
            }
            $theirs = $o->group_id ? mb_strtolower(trim((string) ($gn[(int) $o->group_id] ?? ''))) : null;
            if ($mine !== null && $theirs !== null && $mine !== $theirs) {
                continue; // مجموعتين مختلفتين من نفس الدفعة: كل طالب في واحدة بس
            }
            $range = self::hm($o->start_time) . '–' . self::hm($o->end_time);
            $res = $this->fail(
                $l,
                "تتعارض الحصة مع مادة {$o->course_code} ({$range}) للدفعة نفسها (فرقة {$course->academic_year} · فصل {$course->semester}) — لن يتمكن طلاب الدفعة من حضور الاثنتين. إذا كانت المادتان اختياريتين فأكّد التداخل، وإلا فغيّر الموعد أو وزّع الطلاب على مجموعتين.",
                "This overlaps {$o->course_code} ({$range}) for the same cohort (year {$course->academic_year} · semester {$course->semester}) — those students cannot attend both. Confirm the overlap if both are electives, otherwise change the time or split into groups.",
                409
            );
            $res['errors'] = ['cohort_clash' => [$res['message']]];
            return $res;
        }
        return null;
    }

    /** الحصة الجديدة ما تتعارضش مع جدول أي طالب مسجّل (في المادة أو في المجموعة). */
    private function studentImpact(Course $course, ?int $groupId, object $cand, string $l): ?array
    {
        $students = DB::table('course_enrollments')->where('course_id', $course->id)
            ->when($groupId, fn ($q) => $q->where('group_id', $groupId))->pluck('student_id')->map(fn ($v) => (int) $v)->all();
        if (!$students) {
            return null;
        }

        $clashing = [];
        $codes = [];
        foreach (array_chunk($students, 500) as $chunk) {
            $rows = DB::table('course_sessions as s')
                ->join('courses as oc', 'oc.id', '=', 's.course_id')
                ->join('course_enrollments as e', function ($j) use ($chunk) {
                    $j->on('e.course_id', '=', 's.course_id')->whereIn('e.student_id', $chunk);
                })
                ->where('s.course_id', '!=', $course->id)->where('oc.status', 'active')->where('s.day_of_week', (int) $cand->day_of_week)
                ->where(function ($w) {
                    $w->whereNull('s.group_id')->orWhereColumn('s.group_id', 'e.group_id');
                })
                ->get(['s.*', 'e.student_id', 'oc.code as course_code']);
            foreach ($rows as $r) {
                if (CourseGroupService::clash($cand, $r)) {
                    $clashing[(int) $r->student_id] = true;
                    $codes[$r->course_code] = true;
                }
            }
        }
        if (!$clashing) {
            return null;
        }
        $n = count($clashing);
        $list = implode(', ', array_slice(array_keys($codes), 0, 6));
        return $this->fail(
            $l,
            "سيتعارض هذا الموعد مع جدول {$n} طالب من المسجّلين (مواد: {$list}). غيّر الموعد أو انقل الطلاب إلى مجموعة أخرى.",
            "This slot would clash with the timetable of {$n} enrolled student(s) (courses: {$list}). Pick another time or move those students to another group.",
            409,
            ['students' => $n, 'total' => count($students), 'courses' => array_keys($codes)]
        );
    }

    // ------------------------------------------------------------------- writes

    /**
     * أي استثناء غير متوقّع وقت الكتابة: بيتسجّل في laravel.log بكود مرجعي ويرجّع رسالة واضحة بدل \"Server Error\" العامة.
     * (لو APP_DEBUG مفعّل بيتضاف سبب الخطأ نفسه للرسالة.)
     */
    private function safely(string $l, string $what, callable $fn): array
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            $ref = strtoupper(substr(md5(uniqid('', true)), 0, 8));
            Log::error("[timetable:{$what}] {$ref} " . get_class($e) . ': ' . $e->getMessage(), ['at' => $e->getFile() . ':' . $e->getLine()]);
            $why = config('app.debug') ? ' — ' . mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 240) : '';
            return $this->fail(
                $l,
                "حصل خطأ داخلي وماتحفظش التعديل (كود {$ref}){$why}",
                "An internal error stopped the save (ref {$ref}){$why}",
                500,
                ['ref' => $ref]
            );
        }
    }

    public function create(array $scope, $courseId, array $d, string $l, array $opts = []): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        return $this->safely($l, 'create', function () use ($scope, $c, $d, $l, $opts) {
            $d = $this->clean($d);
            if ($bad = $this->validate($c, $d, $l, null, !empty($opts['allow_cohort_overlap']))) {
                return $bad;
            }
            $id = DB::transaction(fn () => DB::table('course_sessions')->insertGetId($d + [
                'course_id'          => $c->id,
                'created_by_user_id' => $scope['userId'],
                'created_at'         => now(),
                'updated_at'         => now(),
            ]));
            $this->notifyStudents($c, 'حصة جديدة في جدول المحاضرات', $d);

            return ['success' => true, 'message' => $this->ar($l) ? 'تمت إضافة الحصة للجدول.' : 'Session added to the timetable.', 'data' => ['id' => $id]];
        });
    }

    public function update(array $scope, $courseId, $sid, array $d, string $l, array $opts = []): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $row = DB::table('course_sessions')->where('course_id', $c->id)->where('id', (int) $sid)->first();
        if (!$row) {
            return $this->fail($l, 'الحصة غير موجودة.', 'Session not found.', 404);
        }
        return $this->safely($l, 'update', function () use ($c, $row, $d, $l, $opts) {
            // اللي جاي من الواجهة بس بيتدمج فوق الصف الحالي (القيم الفاضية null بتمسح الحقل زي ما المستخدم عايز).
            $merged = $this->clean(array_merge((array) $row, $d));
            if ($bad = $this->validate($c, $merged, $l, (int) $row->id, !empty($opts['allow_cohort_overlap']))) {
                return $bad;
            }
            DB::transaction(function () use ($row, $merged) {
                DB::table('course_sessions')->where('id', $row->id)->update($merged + ['updated_at' => now()]);
            });
            $this->notifyStudents($c, 'تعديل في جدول المحاضرات', $merged);

            return ['success' => true, 'message' => $this->ar($l) ? 'تم تعديل الحصة.' : 'Session updated.', 'data' => ['id' => (int) $row->id]];
        });
    }

    public function delete(array $scope, $courseId, $sid, string $l): array
    {
        $c = $this->courses->manageableCourse($scope, $courseId, $l);
        if (is_array($c)) {
            return $c;
        }
        $row = DB::table('course_sessions')->where('course_id', $c->id)->where('id', (int) $sid)->first();
        if (!$row) {
            return $this->fail($l, 'الحصة غير موجودة.', 'Session not found.', 404);
        }
        return $this->safely($l, 'delete', function () use ($c, $row, $l) {
            DB::table('course_sessions')->where('id', $row->id)->delete();
            $this->notifyStudents($c, 'إلغاء حصة من جدول المحاضرات', (array) $row);

            return ['success' => true, 'message' => $this->ar($l) ? 'تم حذف الحصة.' : 'Session deleted.', 'data' => null];
        });
    }

    /** يطبّع القيم اللي هتتخزّن (بدون الأعمدة اللي مش بتتعدّل). group_label بيتحدّد من اسم المجموعة. */
    private function clean(array $d): array
    {
        $str = fn ($v) => ($v === null || trim((string) $v) === '') ? null : trim((string) $v);
        $groupId = !empty($d['group_id']) ? (int) $d['group_id'] : null;
        $label = $groupId ? DB::table('course_groups')->where('id', $groupId)->value('name') : $str($d['group_label'] ?? null);
        return [
            'kind'              => (string) ($d['kind'] ?? 'lecture'),
            'day_of_week'       => (int) $d['day_of_week'],
            'start_time'        => self::hm($d['start_time']) . ':00',
            'end_time'          => self::hm($d['end_time']) . ':00',
            'room'              => $str($d['room'] ?? null),
            'group_id'          => $groupId,
            'group_label'       => $label ? mb_substr($label, 0, 60) : null,
            'academic_staff_id' => !empty($d['academic_staff_id']) ? (int) $d['academic_staff_id'] : null,
            'starts_on'         => self::ymd($str($d['starts_on'] ?? null)),
            'ends_on'           => self::ymd($str($d['ends_on'] ?? null)),
            'notes'             => $str($d['notes'] ?? null),
        ];
    }

    // ------------------------------------------------------------ student clash

    /** @param object[] $rows  @return array<int,int[]> session id => ids of sessions it overlaps with */
    private function studentClashes(array $rows): array
    {
        $out = [];
        $n = count($rows);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $a = $rows[$i];
                $b = $rows[$j];
                if ((int) $a->course_id === (int) $b->course_id) {
                    continue;
                }
                if (CourseGroupService::clash($a, $b)) {
                    $out[(int) $a->id][] = (int) $b->id;
                    $out[(int) $b->id][] = (int) $a->id;
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ notifications

    /**
     * بيبلّغ الطلاب اللي الحصة تخصهم بس (كل المادة لو حصة عامة، أو طلاب المجموعة).
     * الإرسال بيتم بعد ما الرد يترجّع للمستخدم (terminating) فمادة فيها مئات الطلاب ماتبطّئش الحفظ ولا تكسره.
     */
    private function notifyStudents(Course $course, string $title, array $d): void
    {
        try {
            $days = [1 => 'الاثنين', 2 => 'الثلاثاء', 3 => 'الأربعاء', 4 => 'الخميس', 5 => 'الجمعة', 6 => 'السبت', 7 => 'الأحد'];
            $name = $course->code . ' — ' . ($course->name_ar ?: $course->name_en);
            $body = $name . ' · ' . ($days[(int) $d['day_of_week']] ?? '') . ' ' . self::hm($d['start_time']) . '–' . self::hm($d['end_time'])
                . (!empty($d['room']) ? ' · ' . $d['room'] : '')
                . (!empty($d['group_label']) ? ' · ' . $d['group_label'] : '');
            $userIds = DB::table('course_enrollments as e')
                ->join('students as s', 's.id', '=', 'e.student_id')
                ->where('e.course_id', $course->id)
                ->when(!empty($d['group_id']), fn ($q) => $q->where('e.group_id', (int) $d['group_id']))
                ->whereNotNull('s.user_id')->pluck('s.user_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
            if (!$userIds) {
                return;
            }
            $send = function () use ($userIds, $title, $body) {
                foreach ($userIds as $uid) {
                    try {
                        $this->notifications->notify($uid, 'course_timetable', $title, $body, '/student/timetable', 'normal');
                    } catch (\Throwable $e) {
                        // إشعار طالب واحد فشل — كمّل الباقي
                    }
                }
            };
            app()->terminating($send);
        } catch (\Throwable $e) {
            // الإشعارات ماينفعش تكسر حفظ الجدول نفسه
        }
    }
}
