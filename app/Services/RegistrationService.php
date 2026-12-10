<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * التسجيل الأكاديمي: فترات التسجيل، حد الساعات (حسب المعدل)، المتطلبات السابقة، وتعارض المواعيد،
 * ووجود جدول للمادة + اختيار المجموعة (سكشن) بسعتها — الطالب مايتسجّلش في مادة ملهاش مكان في الجدول.
 * السياسة الفعّالة: الكلية ← الجامعة ← config/registration.php (كل حقل لوحده، null = يورّث).
 * `$scope` هو نفس مصفوفة CourseApiController::scope().
 */
class RegistrationService
{
    private const FLAGS = ['enforce_period', 'enforce_prerequisites', 'enforce_hours', 'enforce_conflicts', 'enforce_schedule', 'enforce_payment'];
    private const NUMS = ['max_hours', 'low_gpa_threshold', 'low_gpa_max_hours', 'high_gpa_threshold', 'high_gpa_max_hours'];

    public function __construct(private GradingService $grading, private CourseGroupService $groups)
    {
    }

    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function fail(string $l, string $ar, string $en, int $code = 422): array
    {
        return ['success' => false, 'message' => $this->ar($l) ? $ar : $en, 'code' => $code];
    }

    // ---------------------------------------------------------------- policy

    public function effectivePolicy(?int $facultyId, ?int $universityId): array
    {
        $out = [];
        foreach (array_merge(self::FLAGS, self::NUMS) as $k) {
            $out[$k] = config('registration.' . $k);
        }
        $rows = [];
        if ($universityId) {
            $rows[] = DB::table('registration_policies')->where('scope_type', 'university')->where('scope_id', $universityId)->first();
        }
        if ($facultyId) {
            $rows[] = DB::table('registration_policies')->where('scope_type', 'faculty')->where('scope_id', $facultyId)->first();
        }
        foreach ($rows as $r) {
            if (!$r) {
                continue;
            }
            foreach (array_merge(self::FLAGS, self::NUMS) as $k) {
                if ($r->{$k} !== null) {
                    $out[$k] = in_array($k, self::FLAGS, true) ? (bool) $r->{$k} : $r->{$k} + 0;
                }
            }
        }
        foreach (self::FLAGS as $k) {
            $out[$k] = (bool) $out[$k];
        }
        return $out;
    }

    /** أقصى ساعات مسموحة حسب المعدل التراكمي (null = طالب جديد بدون معدل → الحد العادي). */
    public function maxHoursFor(array $policy, ?float $gpa): int
    {
        $max = (int) $policy['max_hours'];
        if ($gpa === null) {
            return $max;
        }
        if ($gpa < (float) $policy['low_gpa_threshold']) {
            return (int) $policy['low_gpa_max_hours'];
        }
        if ($gpa >= (float) $policy['high_gpa_threshold']) {
            return (int) $policy['high_gpa_max_hours'];
        }
        return $max;
    }

    // ---------------------------------------------------------------- periods

    /** @return array<int,object> الفترات المفتوحة الآن لطالب (جامعته وكليته) لنوع الطلب. */
    public function openPeriods(?int $facultyId, ?int $universityId, string $type): array
    {
        $now = now();
        return DB::table('registration_periods')
            ->where('opens_at', '<=', $now)->where('closes_at', '>=', $now)
            ->whereIn('kind', [$type, 'both'])
            ->where(function ($q) use ($facultyId, $universityId) {
                $q->where(fn ($w) => $w->where('scope_type', 'university')->where('scope_id', (int) $universityId));
                if ($facultyId) {
                    $q->orWhere(fn ($w) => $w->where('scope_type', 'faculty')->where('scope_id', $facultyId));
                }
            })->get()->all();
    }

    /** أقرب فترة تسجيل لسه مفتحتش (للتايمر عند الطالب) أو null. */
    public function nextPeriod(?int $facultyId, ?int $universityId): ?array
    {
        $p = DB::table('registration_periods')
            ->where('opens_at', '>', now())
            ->where(function ($q) use ($facultyId, $universityId) {
                $q->where(fn ($w) => $w->where('scope_type', 'university')->where('scope_id', (int) $universityId));
                if ($facultyId) {
                    $q->orWhere(fn ($w) => $w->where('scope_type', 'faculty')->where('scope_id', $facultyId));
                }
            })->orderBy('opens_at')->first();
        return $p ? ['id' => (int) $p->id, 'name' => $p->name, 'opens_at' => $p->opens_at, 'closes_at' => $p->closes_at] : null;
    }

    // ---------------------------------------------------------------- student state

    public function cumulativeGpa(int $studentId, string $l): ?float
    {
        $t = $this->grading->transcriptData($studentId, $l);
        return $t['cumulative']['gpa'] ?? null;
    }

    /** ساعات الطالب الحالية: المسجّل في مواد نشطة + طلبات التسجيل المعلّقة. */
    private function currentHours(int $studentId): array
    {
        $enrolled = (int) DB::table('course_enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
            ->where('e.student_id', $studentId)->where('c.status', 'active')->where('e.source', '!=', 'summer')->sum('c.credit_hours');
        $pending = (int) DB::table('course_enrollment_requests as r')->join('courses as c', 'c.id', '=', 'r.course_id')
            ->where('r.student_id', $studentId)->where('r.status', 'pending')->where('r.type', 'enroll')->sum('c.credit_hours');
        return ['enrolled' => $enrolled, 'pending' => $pending];
    }

    /** @return array<int,int> مواد نجح فيها الطالب (نتيجة منشورة وغير راسب). */
    public function passedCourseIds(int $studentId): array
    {
        return DB::table('course_final_grades')->where('student_id', $studentId)->where('status', 'published')
            ->where('is_fail', false)->where('deprived', false)->pluck('course_id')->map(fn ($v) => (int) $v)->all();
    }

    /** @return array<int,array{id:int,code:string,name:string}> متطلبات لسه ماتخلصتش. */
    public function missingPrerequisites(int $courseId, int $studentId, string $l): array
    {
        $passed = $this->passedCourseIds($studentId);
        return DB::table('course_prerequisites as p')->join('courses as c', 'c.id', '=', 'p.prerequisite_course_id')
            ->where('p.course_id', $courseId)
            ->get(['c.id', 'c.code', 'c.name_ar', 'c.name_en'])
            ->reject(fn ($c) => in_array((int) $c->id, $passed, true))
            ->map(fn ($c) => ['id' => (int) $c->id, 'code' => $c->code, 'name' => $this->ar($l) ? ($c->name_ar ?: $c->name_en) : ($c->name_en ?: $c->name_ar)])
            ->values()->all();
    }

    /** تعارض مواعيد: حصص المادة (للمجموعة المختارة) مقابل حصص الطالب الحالية + طلباته المعلّقة (نفس اليوم + تداخل وقت + تداخل تواريخ). */
    public function conflicts(int $courseId, int $studentId, string $l, ?int $groupId = null, $mine = null, $target = null): array
    {
        $target ??= $this->groups->groupSessions($courseId, $groupId);
        $mine ??= $this->groups->studentSessions($studentId, $courseId, true);
        return array_map(fn ($c) => [
            'course_id' => $c['course_id'], 'code' => $c['code'],
            'name' => $this->ar($l) ? ($c['name_ar'] ?: $c['name_en']) : ($c['name_en'] ?: $c['name_ar']),
            'day_of_week' => $c['day_of_week'], 'start' => $c['start'], 'end' => $c['end'],
        ], $this->groups->clashesBetween($target, $mine));
    }

    /**
     * مجموعات المادة كخيارات للطالب: سعة + تعارض مع جدوله + هل ليها جدول.
     * كل البيانات بتتبعت جاهزة (in-memory) عشان الكتالوج مايعملش N+1.
     * @param object[]|\Illuminate\Support\Collection $courseGroups  صفوف course_groups للمادة
     * @param \Illuminate\Support\Collection $courseSessions          كل حصص المادة
     * @param array<int,int> $enrolledCounts                          group_id => عدد المسجّلين
     * @param array<int,int> $pendingCounts                           group_id => عدد الطلبات المعلّقة
     */
    private function groupOptions($courseGroups, $courseSessions, $mine, array $enrolledCounts, array $pendingCounts, bool $enforceSchedule): array
    {
        $out = [];
        foreach ($courseGroups as $g) {
            $gid = (int) $g->id;
            $target = $courseSessions->filter(fn ($x) => $x->group_id === null || (int) $x->group_id === $gid)->values();
            $n = ($enrolledCounts[$gid] ?? 0) + ($pendingCounts[$gid] ?? 0);
            $full = $g->capacity !== null && $n >= (int) $g->capacity;
            $clashes = $this->groups->clashesBetween($target, $mine);
            $hasSchedule = $target->isNotEmpty();
            $out[] = [
                'id'           => $gid,
                'name'         => $g->name,
                'capacity'     => $g->capacity !== null ? (int) $g->capacity : null,
                'students'     => $n,
                'is_full'      => $full,
                'has_schedule' => $hasSchedule,
                'clashes'      => array_column($clashes, 'code'),
                'available'    => !$full && (!$enforceSchedule || $hasSchedule),
                'sessions'     => $target->sortBy([['day_of_week', 'asc'], ['start_time', 'asc']])->map(fn ($x) => $this->groups->brief($x) + ['is_common' => $x->group_id === null])->values()->all(),
            ];
        }
        return $out;
    }

    // ---------------------------------------------------------------- eligibility

    /** تحميل بيانات الجدول والمجموعات لمادة واحدة (لو الـ ctx ما فيهوش تحميل مسبق). */
    private function courseSchedule(int $courseId, ?array $ctx): array
    {
        if ($ctx && isset($ctx['sessions'])) {
            return [
                $ctx['sessions']->get($courseId, collect()),
                $ctx['groups']->get($courseId, collect()),
                $ctx['enrolled_counts'],
                $ctx['pending_counts'],
            ];
        }
        $groups = DB::table('course_groups')->where('course_id', $courseId)->orderBy('sort_order')->orderBy('name')->get();
        $pending = DB::table('course_enrollment_requests')->where('course_id', $courseId)->where('status', 'pending')->where('type', 'enroll')
            ->whereNotNull('group_id')->selectRaw('group_id, COUNT(*) as n')->groupBy('group_id')->pluck('n', 'group_id')
            ->mapWithKeys(fn ($v, $k) => [(int) $k => (int) $v])->all();
        return [
            DB::table('course_sessions as s')->join('courses as c', 'c.id', '=', 's.course_id')->where('s.course_id', $courseId)
                ->get(['s.*', 'c.code as course_code', 'c.name_ar as course_name_ar', 'c.name_en as course_name_en']),
            $groups,
            $this->groups->counts($courseId),
            $pending,
        ];
    }

    /**
     * @param ?int $groupId       المجموعة المختارة (null = لسه ما اختارش — بنفحص هل في أي مجموعة متاحة)
     * @param bool $requireGroup  لو المادة ليها مجموعات: الاختيار إلزامي (وقت إرسال الطلب)
     * @return array{ok:bool,reasons:array<int,array{code:string,text:string}>}
     */
    public function eligibility(array $scope, object $course, string $type, string $l, ?array $ctx = null, ?int $groupId = null, bool $requireGroup = false): array
    {
        $studentId = (int) $scope['studentId'];
        $policy = $ctx['policy'] ?? $this->effectivePolicy($scope['facultyId'] ?? null, $scope['universityId'] ?? null);
        $reasons = [];
        $add = fn (string $code, string $ar, string $en) => $reasons[] = ['code' => $code, 'text' => $this->ar($l) ? $ar : $en];

        if ($policy['enforce_period'] && !$this->openPeriods($scope['facultyId'] ?? null, $scope['universityId'] ?? null, $type)) {
            $add('period_closed', 'فترة التسجيل مقفولة حاليًا.', 'The registration period is currently closed.');
        }

        if ($type === 'enroll') {
            // بوابة السداد: ممنوع التسجيل في أي مادة قبل سداد الدفعة الأولى (أو مع قسط متأخر).
            $gate = $ctx['payment'] ?? app(AcademicCycleService::class)->paymentGate($studentId, !empty($policy['enforce_payment']), $l);
            if (!empty($gate['required']) && empty($gate['satisfied'])) {
                $add('payment', (string) $gate['message'], (string) $gate['message']);
            }
            // حالة القيد: موقوف / منسحب / مفصول / متخرّج ممنوع من التسجيل.
            $life = app(AcademicProgressService::class)->canRegister($studentId, $l);
            if (!$life['allowed']) {
                $add('enrolment_status', (string) $life['message'], (string) $life['message']);
            }
            if ($policy['enforce_prerequisites']) {
                $missing = $ctx['missing'] ?? $this->missingPrerequisites((int) $course->id, $studentId, $l);
                if ($missing) {
                    $names = implode('، ', array_map(fn ($m) => $m['code'], $missing));
                    $add('prerequisites', 'يجب أن تنجح أولًا في: ' . $names . '.', 'You must first pass: ' . implode(', ', array_map(fn ($m) => $m['code'], $missing)) . '.');
                }
            }
            if ($policy['enforce_hours'] && $course->credit_hours) {
                $gpa = $ctx['gpa'] ?? $this->cumulativeGpa($studentId, $l);
                $max = $this->maxHoursFor($policy, $gpa);
                $h = $ctx['hours'] ?? $this->currentHours($studentId);
                $total = $h['enrolled'] + $h['pending'] + (int) $course->credit_hours;
                if ($total > $max) {
                    $add('hours', "تجاوزت الحد الأقصى للساعات ($max) — مجموع ساعاتك مع هذه المادة $total.", "Over the credit-hour limit ($max) — you would have $total hours.");
                }
            }

            // الجدول + المجموعات + التعارض.
            [$sessions, $courseGroups, $enrolledCounts, $pendingCounts] = $this->courseSchedule((int) $course->id, $ctx);
            $mine = $ctx['mine'] ?? $this->groups->studentSessions($studentId, (int) $course->id, true);
            $enforceSchedule = !empty($policy['enforce_schedule']);
            $enforceConflicts = !empty($policy['enforce_conflicts']);

            if ($enforceSchedule && $sessions->isEmpty()) {
                $add('no_schedule', 'ليس للمادة جدول محاضرات بعد — لا يمكن التسجيل فيها قبل نشر الجدول.', 'This course has no timetable yet — enrolment opens once its schedule is published.');
            } elseif ($courseGroups->isEmpty()) {
                if ($enforceConflicts && ($c = $this->conflicts((int) $course->id, $studentId, $l, null, $mine, $sessions))) {
                    $add('conflict', 'تعارض مواعيد مع: ' . implode('، ', array_column($c, 'code')) . '.', 'Schedule conflict with: ' . implode(', ', array_column($c, 'code')) . '.');
                }
            } else {
                $opts = collect($this->groupOptions($courseGroups, $sessions, $mine, $enrolledCounts, $pendingCounts, $enforceSchedule));
                if ($groupId) {
                    $o = $opts->firstWhere('id', $groupId);
                    if (!$o) {
                        $add('group_invalid', 'المجموعة المختارة غير تابعة للمادة.', 'The selected group does not belong to this course.');
                    } elseif ($o['is_full']) {
                        $add('group_full', 'اكتملت هذه المجموعة — اختر مجموعة أخرى.', 'This group is full — choose another group.');
                    } elseif ($enforceSchedule && !$o['has_schedule']) {
                        $add('no_schedule', 'ليس لهذه المجموعة جدول بعد.', 'This group has no timetable yet.');
                    } elseif ($enforceConflicts && $o['clashes']) {
                        $add('conflict', 'تعارض مواعيد مع: ' . implode('، ', $o['clashes']) . '.', 'Schedule conflict with: ' . implode(', ', $o['clashes']) . '.');
                    }
                } else {
                    if ($requireGroup) {
                        $add('group_required', 'اختر المجموعة (السكشن) التي ستدرس فيها.', 'Choose the group (section) you will attend.');
                    }
                    $usable = $opts->filter(fn ($o) => $o['available'] && (!$enforceConflicts || !$o['clashes']));
                    if ($usable->isEmpty()) {
                        if ($opts->every(fn ($o) => $o['is_full'])) {
                            $add('group_full', 'كل مجموعات المادة مكتملة.', 'Every group of this course is full.');
                        } elseif ($enforceSchedule && $opts->every(fn ($o) => !$o['has_schedule'])) {
                            $add('no_schedule', 'ليس لمجموعات المادة جدول بعد.', 'The course groups have no timetable yet.');
                        } else {
                            $add('conflict', 'كل المجموعات المتاحة تتعارض مع جدولك.', 'Every available group clashes with your timetable.');
                        }
                    }
                }
            }
        }
        return ['ok' => !$reasons, 'reasons' => $reasons];
    }

    /** يُستدعى من CourseRequestService::create — null لو مسموح، وإلا مصفوفة فشل. بيطلب المجموعة لو المادة ليها مجموعات. */
    public function checkRequest(array $scope, object $course, string $type, string $l, ?int $groupId = null): ?array
    {
        $e = $this->eligibility($scope, $course, $type, $l, null, $groupId, $type === 'enroll');
        if ($e['ok']) {
            return null;
        }
        return ['success' => false, 'message' => implode(' ', array_column($e['reasons'], 'text')), 'code' => 422];
    }

    // ---------------------------------------------------------------- student status + catalog

    public function status(array $scope, string $l): array
    {
        if (($scope['role'] ?? null) !== 'student' || empty($scope['studentId'])) {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        $sid = (int) $scope['studentId'];
        $policy = $this->effectivePolicy($scope['facultyId'] ?? null, $scope['universityId'] ?? null);
        $gpa = $this->cumulativeGpa($sid, $l);
        $hours = $this->currentHours($sid);
        $periods = $this->openPeriods($scope['facultyId'] ?? null, $scope['universityId'] ?? null, 'enroll');
        $passed = $this->passedCourseIds($sid);

        $myEnrollments = DB::table('course_enrollments')->where('student_id', $sid)->pluck('group_id', 'course_id')
            ->mapWithKeys(fn ($g, $c) => [(int) $c => $g ? (int) $g : null])->all();
        $enrolledIds = array_keys($myEnrollments);
        $pendingIds = DB::table('course_enrollment_requests')->where('student_id', $sid)->where('status', 'pending')->pluck('course_id')->map(fn ($v) => (int) $v)->all();

        $courses = DB::table('courses')->where('university_id', $scope['universityId'])->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('faculty_id')->orWhere('faculty_id', $scope['facultyId']))
            ->orderBy('code')->get();
        $courseIds = $courses->pluck('id');
        $prereqs = DB::table('course_prerequisites as p')->join('courses as c', 'c.id', '=', 'p.prerequisite_course_id')
            ->whereIn('p.course_id', $courseIds)->get(['p.course_id', 'c.id', 'c.code', 'c.name_ar', 'c.name_en'])->groupBy('course_id');

        // تحميل الجدول والمجموعات مرة واحدة لكل الكتالوج.
        $sessions = DB::table('course_sessions as s')->join('courses as c', 'c.id', '=', 's.course_id')->whereIn('s.course_id', $courseIds)
            ->get(['s.*', 'c.code as course_code', 'c.name_ar as course_name_ar', 'c.name_en as course_name_en'])->groupBy('course_id');
        $groupRows = DB::table('course_groups')->whereIn('course_id', $courseIds)->orderBy('sort_order')->orderBy('name')->get()->groupBy('course_id');
        $enrolledCounts = DB::table('course_enrollments')->whereIn('course_id', $courseIds)->whereNotNull('group_id')
            ->selectRaw('group_id, COUNT(*) as n')->groupBy('group_id')->pluck('n', 'group_id')->mapWithKeys(fn ($v, $k) => [(int) $k => (int) $v])->all();
        $pendingCounts = DB::table('course_enrollment_requests')->whereIn('course_id', $courseIds)->where('status', 'pending')->where('type', 'enroll')->whereNotNull('group_id')
            ->selectRaw('group_id, COUNT(*) as n')->groupBy('group_id')->pluck('n', 'group_id')->mapWithKeys(fn ($v, $k) => [(int) $k => (int) $v])->all();
        $groupNames = DB::table('course_groups')->whereIn('course_id', $courseIds)->pluck('name', 'id')->mapWithKeys(fn ($v, $k) => [(int) $k => $v])->all();
        $mine = $this->groups->studentSessions($sid, null, true);

        $payment = app(AcademicCycleService::class)->paymentGate($sid, !empty($policy['enforce_payment']), $l);
        $ctx = [
            'payment' => $payment,
            'policy' => $policy, 'gpa' => $gpa, 'hours' => $hours,
            'sessions' => $sessions, 'groups' => $groupRows, 'enrolled_counts' => $enrolledCounts, 'pending_counts' => $pendingCounts, 'mine' => $mine,
        ];
        $enforceSchedule = !empty($policy['enforce_schedule']);
        $catalog = $courses->map(function ($c) use ($scope, $l, $ctx, $prereqs, $passed, $enrolledIds, $pendingIds, $myEnrollments, $groupNames, $sessions, $groupRows, $enrolledCounts, $pendingCounts, $mine, $enforceSchedule) {
            $enrolled = in_array((int) $c->id, $enrolledIds, true);
            $pending = in_array((int) $c->id, $pendingIds, true);
            $pre = collect($prereqs->get($c->id, []))->map(fn ($p) => [
                'id' => (int) $p->id, 'code' => $p->code,
                'name' => $this->ar($l) ? ($p->name_ar ?: $p->name_en) : ($p->name_en ?: $p->name_ar),
                'passed' => in_array((int) $p->id, $passed, true),
            ])->values()->all();
            $reasons = [];
            $eligible = false;
            if (!$enrolled && !$pending) {
                $ctx['missing'] = array_values(array_filter($pre, fn ($p) => !$p['passed']));
                $e = $this->eligibility($scope, $c, 'enroll', $l, $ctx);
                $eligible = $e['ok'];
                $reasons = $e['reasons'];
            }
            $cSessions = $sessions->get($c->id, collect());
            $cGroups = $groupRows->get($c->id, collect());
            $myGroupId = $myEnrollments[(int) $c->id] ?? null;
            return [
                'id' => (int) $c->id, 'code' => $c->code,
                'name' => $this->ar($l) ? ($c->name_ar ?: $c->name_en) : ($c->name_en ?: $c->name_ar),
                'credit_hours' => $c->credit_hours !== null ? (int) $c->credit_hours : null,
                'academic_year' => $c->academic_year !== null ? (int) $c->academic_year : null,
                'semester' => $c->semester !== null ? (int) $c->semester : null,
                'enrolled' => $enrolled, 'pending' => $pending, 'eligible' => $eligible,
                'prerequisites' => $pre, 'reasons' => $reasons,
                'has_schedule' => $cSessions->isNotEmpty(),
                'requires_group' => $cGroups->isNotEmpty(),
                'my_group' => $myGroupId ? ['id' => $myGroupId, 'name' => $groupNames[$myGroupId] ?? null] : null,
                'needs_group' => $enrolled && $cGroups->isNotEmpty() && !$myGroupId,
                'groups' => $this->groupOptions($cGroups, $cSessions, $mine, $enrolledCounts, $pendingCounts, $enforceSchedule),
                'sessions' => $cGroups->isEmpty()
                    ? $cSessions->sortBy([['day_of_week', 'asc'], ['start_time', 'asc']])->map(fn ($x) => $this->groups->brief($x))->values()->all()
                    : [],
            ];
        })->values()->all();

        return ['success' => true, 'message' => 'OK', 'data' => [
            'period' => [
                'enforced' => $policy['enforce_period'], 'open' => (bool) $periods || !$policy['enforce_period'],
                'current' => array_map(fn ($p) => ['id' => (int) $p->id, 'name' => $p->name, 'opens_at' => $p->opens_at, 'closes_at' => $p->closes_at], $periods),
                'next' => $this->nextPeriod($scope['facultyId'] ?? null, $scope['universityId'] ?? null),
                'server_now' => gmdate('Y-m-d H:i:s'),
            ],
            'hours' => $hours + ['max' => $this->maxHoursFor($policy, $gpa), 'gpa' => $gpa],
            'policy' => $policy,
            'payment' => $payment,
            'catalog' => $catalog,
        ]];
    }

    // ---------------------------------------------------------------- management (university / faculty)

    /** مستوى الإدارة: university أو faculty فقط. @return array{0:string,1:int}|null */
    private function level(array $scope): ?array
    {
        if (($scope['role'] ?? null) === 'university') {
            return ['university', (int) $scope['universityId']];
        }
        if (($scope['role'] ?? null) === 'faculty' && !empty($scope['facultyId'])) {
            return ['faculty', (int) $scope['facultyId']];
        }
        return null;
    }

    public function manage(array $scope, string $l): array
    {
        $lv = $this->level($scope);
        if (!$lv) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        [$type, $id] = $lv;
        $row = DB::table('registration_policies')->where('scope_type', $type)->where('scope_id', $id)->first();
        $own = [];
        foreach (array_merge(self::FLAGS, self::NUMS) as $k) {
            $own[$k] = $row && $row->{$k} !== null ? (in_array($k, self::FLAGS, true) ? (bool) $row->{$k} : $row->{$k} + 0) : null;
        }
        $periods = DB::table('registration_periods')->where('scope_type', $type)->where('scope_id', $id)->orderByDesc('opens_at')->get()
            ->map(fn ($p) => ['id' => (int) $p->id, 'name' => $p->name, 'kind' => $p->kind, 'opens_at' => $p->opens_at, 'closes_at' => $p->closes_at])->all();
        return ['success' => true, 'message' => 'OK', 'data' => [
            'level' => $type, 'own_policy' => $own,
            'effective_policy' => $this->effectivePolicy($type === 'faculty' ? $id : null, $type === 'university' ? $id : (int) $scope['universityId']),
            'periods' => $periods,
            'server_now' => gmdate('Y-m-d H:i:s'),
        ]];
    }

    public function savePolicy(array $scope, array $d, string $l): array
    {
        $lv = $this->level($scope);
        if (!$lv) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        [$type, $id] = $lv;
        $vals = [];
        foreach (self::FLAGS as $k) {
            if (array_key_exists($k, $d)) {
                $vals[$k] = $d[$k] === null ? null : (bool) $d[$k];
            }
        }
        foreach (self::NUMS as $k) {
            if (array_key_exists($k, $d)) {
                $vals[$k] = $d[$k] === null || $d[$k] === '' ? null : $d[$k];
            }
        }
        $now = now();
        $exists = DB::table('registration_policies')->where('scope_type', $type)->where('scope_id', $id)->exists();
        if ($exists) {
            DB::table('registration_policies')->where('scope_type', $type)->where('scope_id', $id)
                ->update($vals + ['updated_by_user_id' => $scope['userId'], 'updated_at' => $now]);
        } else {
            DB::table('registration_policies')->insert($vals + ['scope_type' => $type, 'scope_id' => $id, 'updated_by_user_id' => $scope['userId'], 'created_at' => $now, 'updated_at' => $now]);
        }
        return $this->manage($scope, $l) + ['message' => $this->ar($l) ? 'تم حفظ سياسة التسجيل.' : 'Registration policy saved.'];
    }

    public function savePeriod(array $scope, ?int $periodId, array $d, string $l): array
    {
        $lv = $this->level($scope);
        if (!$lv) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        [$type, $id] = $lv;
        // التواريخ بتوصل UTC (الفرونت بيحوّل من توقيت المتصفح). مفيش فترة قديمة: القفل لازم يكون في المستقبل،
        // والفتح مينفعش يكون في الماضي (سماح 5 دقايق) إلا لو بتعدّل فترة بدأت فعلًا ومعدّلتش وقت فتحها.
        $opensTs = strtotime((string) $d['opens_at'] . ' UTC');
        $closesTs = strtotime((string) $d['closes_at'] . ' UTC');
        if (!$opensTs || !$closesTs) {
            return $this->fail($l, 'تاريخ الفتح أو القفل غير صالح.', 'Invalid opening or closing date.');
        }
        if ($closesTs <= $opensTs) {
            return $this->fail($l, 'يجب أن يكون وقت الإغلاق بعد وقت الفتح.', 'The closing time must be after the opening time.');
        }
        if ($closesTs <= time()) {
            return $this->fail($l, 'يجب أن يكون وقت الإغلاق في المستقبل — لا يمكن تحديد فترة منتهية.', 'The closing time must be in the future — a period cannot be in the past.');
        }
        $keepsOldOpen = false;
        if ($periodId) {
            $cur = DB::table('registration_periods')->where('id', $periodId)->where('scope_type', $type)->where('scope_id', $id)->first();
            $keepsOldOpen = $cur && strtotime((string) $cur->opens_at . ' UTC') === $opensTs;
        }
        if (!$keepsOldOpen && $opensTs < time() - 300) {
            return $this->fail($l, 'لا يمكن أن يكون وقت الفتح في الماضي — اختر وقتًا من الآن فصاعدًا.', 'The opening time cannot be in the past — pick now or later.');
        }
        $d['opens_at'] = gmdate('Y-m-d H:i:s', $opensTs);
        $d['closes_at'] = gmdate('Y-m-d H:i:s', $closesTs);
        $row = ['name' => trim($d['name']), 'kind' => $d['kind'] ?? 'both', 'opens_at' => $d['opens_at'], 'closes_at' => $d['closes_at'], 'updated_at' => now()];
        if ($periodId) {
            $n = DB::table('registration_periods')->where('id', $periodId)->where('scope_type', $type)->where('scope_id', $id)->update($row);
            if (!$n && !DB::table('registration_periods')->where('id', $periodId)->where('scope_type', $type)->where('scope_id', $id)->exists()) {
                return $this->fail($l, 'الفترة غير موجودة.', 'Period not found.', 404);
            }
        } else {
            DB::table('registration_periods')->insert($row + ['scope_type' => $type, 'scope_id' => $id, 'created_by_user_id' => $scope['userId'], 'created_at' => now()]);
        }
        return $this->manage($scope, $l) + ['message' => $this->ar($l) ? 'تم حفظ فترة التسجيل.' : 'Registration period saved.'];
    }

    public function deletePeriod(array $scope, int $periodId, string $l): array
    {
        $lv = $this->level($scope);
        if (!$lv) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        [$type, $id] = $lv;
        $n = DB::table('registration_periods')->where('id', $periodId)->where('scope_type', $type)->where('scope_id', $id)->delete();
        if (!$n) {
            return $this->fail($l, 'الفترة غير موجودة.', 'Period not found.', 404);
        }
        return $this->manage($scope, $l) + ['message' => $this->ar($l) ? 'تم حذف الفترة.' : 'Period deleted.'];
    }

    public function prerequisiteIds(array $scope, int $courseId, string $l): array
    {
        if (!$this->level($scope) && ($scope['role'] ?? null) !== 'academic_staff') {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        if (!DB::table('courses')->where('id', $courseId)->where('university_id', $scope['universityId'])->exists()) {
            return $this->fail($l, 'المادة غير موجودة.', 'Course not found.', 404);
        }
        return ['success' => true, 'message' => 'OK', 'data' => ['course_id' => $courseId,
            'prerequisite_ids' => DB::table('course_prerequisites')->where('course_id', $courseId)->pluck('prerequisite_course_id')->map(fn ($v) => (int) $v)->all()]];
    }

    /** المتطلبات السابقة لمادة (للمديرين): استبدال كامل بقائمة ids من نفس الجامعة، بدون دوران ولا المادة نفسها. */
    public function savePrerequisites(array $scope, int $courseId, array $ids, string $l): array
    {
        if (!$this->level($scope) && ($scope['role'] ?? null) !== 'academic_staff') {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $course = DB::table('courses')->where('id', $courseId)->where('university_id', $scope['universityId'])->first();
        if (!$course) {
            return $this->fail($l, 'المادة غير موجودة.', 'Course not found.', 404);
        }
        if (($scope['role'] ?? null) === 'faculty' && $course->faculty_id && (int) $course->faculty_id !== (int) $scope['facultyId']) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        if (($scope['role'] ?? null) === 'academic_staff'
            && !DB::table('course_staff')->where('course_id', $courseId)->where('academic_staff_id', $scope['staffId'])->exists()) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (in_array($courseId, $ids, true)) {
            return $this->fail($l, 'لا يمكن أن تكون المادة متطلبًا لنفسها.', 'A course cannot be its own prerequisite.');
        }
        $valid = DB::table('courses')->whereIn('id', $ids)->where('university_id', $scope['universityId'])->pluck('id')->map(fn ($v) => (int) $v)->all();
        if (count($valid) !== count($ids)) {
            return $this->fail($l, 'متطلب غير صالح.', 'Invalid prerequisite.');
        }
        // منع الدوران: أي متطلب لا يعتمد (مباشرة أو غير مباشرة) على هذه المادة.
        foreach ($ids as $pid) {
            if (in_array($courseId, $this->ancestors($pid), true)) {
                return $this->fail($l, 'سيؤدي هذا إلى حلقة دائرية في المتطلبات.', 'That would create a prerequisite cycle.');
            }
        }
        DB::transaction(function () use ($courseId, $ids) {
            DB::table('course_prerequisites')->where('course_id', $courseId)->delete();
            foreach ($ids as $pid) {
                DB::table('course_prerequisites')->insert(['course_id' => $courseId, 'prerequisite_course_id' => $pid, 'created_at' => now(), 'updated_at' => now()]);
            }
        });
        return ['success' => true, 'message' => $this->ar($l) ? 'تم حفظ المتطلبات السابقة.' : 'Prerequisites saved.', 'data' => ['course_id' => $courseId, 'prerequisite_ids' => $ids]];
    }

    /** كل متطلبات المادة (مباشرة وغير مباشرة). */
    private function ancestors(int $courseId): array
    {
        $seen = [];
        $stack = [$courseId];
        while ($stack) {
            $cur = array_pop($stack);
            foreach (DB::table('course_prerequisites')->where('course_id', $cur)->pluck('prerequisite_course_id') as $p) {
                $p = (int) $p;
                if (!isset($seen[$p])) {
                    $seen[$p] = true;
                    $stack[] = $p;
                }
            }
        }
        return array_keys($seen);
    }
}
