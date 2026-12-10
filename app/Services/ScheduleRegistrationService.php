<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * تسجيل الجدول بالجروبات (Schedule registration).
 *
 * الدورة:
 *  1) الإدارة/الدكتور/المعيد بينزّلوا مواد الترم ولكل مادة مجموعات (جروب 1 / 2 …) بحصصها وسعتها (CourseGroupService).
 *  2) الطالب بيختار جدوله من الـ builder: جروب واحد موحّد — أول مادة بيختار ليها الجروب (مثلًا Group 1) بتقفل باقي المواد على نفس الرقم.
 *     السيرفر بيتأكد من: نفس رقم الجروب، السعة، عدم التعارض (جوه الجدول ومع المسجّل فعلًا)، المتطلبات السابقة، حد الساعات، فترة التسجيل.
 *  3) الجدول بيتبعت للمراجعة (الإدارة / الكلية / الجامعة / مرشد الطالب / دكاترة المواد): موافقة، رفض، أو تعديل.
 *     الموافقة بتعمل التسجيل الفعلي (course_enrollments بالمجموعة)، والتعديل بيمنع أي تعارض أو تعدّي سعة.
 *  4) بعد الموافقة بيتولّد الجدول الرسمي (اسم الطالب، المعدل، المرشد، الساعات، المواد والدكاترة والمعيدين والقاعات والشبكة الأسبوعية).
 *
 * `$scope` هو نفس مصفوفة CourseApiController::scope().
 */
class ScheduleRegistrationService
{
    public function __construct(
        private RegistrationService $registration,
        private CourseGroupService $groups,
        private TimetableSettingsService $settings,
        private AdvisingService $advising,
        private NotificationService $notifications
    ) {
    }

    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function t(string $l, string $ar, string $en): string
    {
        return $this->ar($l) ? $ar : $en;
    }

    private function fail(string $l, string $ar, string $en, int $code = 422, $data = null): array
    {
        return ['success' => false, 'message' => $this->t($l, $ar, $en), 'code' => $code, 'data' => $data];
    }

    // ------------------------------------------------------------------ helpers

    /** رقم الجروب الموحّد من الاسم: "Group 1" / "مجموعة ١" / "1" → "n1". غير كده الاسم صغّر. */
    public static function groupKey(?string $name): ?string
    {
        if ($name === null || trim($name) === '') {
            return null;
        }
        $t = strtr(trim($name), ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        if (preg_match('/\d+/', $t, $m)) {
            return 'n' . (int) $m[0];
        }
        return 't' . mb_strtolower($t);
    }

    /** الترم الحالي (لو الإدارة ما حدّدتش): خريف/ربيع/صيف حسب الشهر. */
    public static function currentTerm(): string
    {
        $y = (int) now()->format('Y');
        $m = (int) now()->format('n');
        if ($m >= 9) {
            return "Fall {$y}-" . ($y + 1);
        }
        if ($m === 1) {
            return 'Fall ' . ($y - 1) . "-{$y}";
        }
        if ($m <= 6) {
            return 'Spring ' . ($y - 1) . "-{$y}";
        }
        return 'Summer ' . ($y - 1) . "-{$y}";
    }

    private function courseName(object $c, string $l): string
    {
        return $this->ar($l) ? ($c->name_ar ?: $c->name_en) : ($c->name_en ?: $c->name_ar);
    }

    private function studentRow(int $studentId): ?object
    {
        return DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')->leftJoin('faculties as f', 'f.id', '=', 's.faculty_id')
            ->where('s.id', $studentId)
            ->first(['s.id', 's.user_id', 's.university_id', 's.faculty_id', 's.student_number', 's.academic_year', 's.gpa', 'u.full_name', 'f.name_ar as fac_ar', 'f.name_en as fac_en']);
    }

    /** @return array<int,array{name:string,number:?string}> */
    private function staffMap(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        return DB::table('academic_staff as a')->join('users as u', 'u.id', '=', 'a.user_id')->whereIn('a.id', $ids)
            ->get(['a.id', 'a.staff_number', 'u.full_name'])
            ->mapWithKeys(fn ($r) => [(int) $r->id => ['name' => $r->full_name, 'number' => $r->staff_number]])->all();
    }

    private function sessionRow(object $s, array $staff, array $groupNames = []): array
    {
        $sid = $s->academic_staff_id ? (int) $s->academic_staff_id : null;
        return [
            'id'           => (int) $s->id,
            'course_id'    => (int) $s->course_id,
            'course_code'  => $s->course_code ?? null,
            'kind'         => $s->kind,
            'day_of_week'  => (int) $s->day_of_week,
            'start_time'   => substr($s->start_time, 0, 5),
            'end_time'     => substr($s->end_time, 0, 5),
            'room'         => $s->room,
            'group_id'     => $s->group_id ? (int) $s->group_id : null,
            'group_name'   => $s->group_id ? ($groupNames[(int) $s->group_id] ?? null) : null,
            'staff_name'   => $sid ? ($staff[$sid]['name'] ?? null) : null,
            'staff_number' => $sid ? ($staff[$sid]['number'] ?? null) : null,
            'notes'        => $s->notes ?? null,
        ];
    }

    /** المحجوز في كل مجموعة: مسجّلين + جداول معلّقة + طلبات تسجيل قديمة معلّقة (بدون الطالب/الجدول المستبعد). */
    private function takenCounts(array $courseIds, ?int $excludeStudentId, ?int $excludeSubmissionId): array
    {
        if (!$courseIds) {
            return [];
        }
        $out = [];
        $add = function ($rows) use (&$out) {
            foreach ($rows as $gid => $n) {
                $out[(int) $gid] = ($out[(int) $gid] ?? 0) + (int) $n;
            }
        };
        $add(DB::table('course_enrollments')->whereIn('course_id', $courseIds)->whereNotNull('group_id')
            ->when($excludeStudentId, fn ($q) => $q->where('student_id', '!=', $excludeStudentId))
            ->selectRaw('group_id, COUNT(*) as n')->groupBy('group_id')->pluck('n', 'group_id'));
        $add(DB::table('schedule_submission_items as i')->join('schedule_submissions as s', 's.id', '=', 'i.submission_id')
            ->where('s.status', 'pending')->whereIn('i.course_id', $courseIds)->whereNotNull('i.group_id')
            ->when($excludeSubmissionId, fn ($q) => $q->where('s.id', '!=', $excludeSubmissionId))
            ->when($excludeStudentId, fn ($q) => $q->where('s.student_id', '!=', $excludeStudentId))
            ->selectRaw('i.group_id as group_id, COUNT(*) as n')->groupBy('i.group_id')->pluck('n', 'group_id'));
        $add(DB::table('course_enrollment_requests')->where('status', 'pending')->where('type', 'enroll')->whereIn('course_id', $courseIds)->whereNotNull('group_id')
            ->when($excludeStudentId, fn ($q) => $q->where('student_id', '!=', $excludeStudentId))
            ->selectRaw('group_id, COUNT(*) as n')->groupBy('group_id')->pluck('n', 'group_id'));
        return $out;
    }

    // ------------------------------------------------------------------ validation (one source of truth)

    /**
     * @param array<int,array{course_id:int,group_id:?int}> $items
     * @param string $mode  student = كل القواعد | staff = تعارض + سعة + سلامة الجدول بس (الإدارة بتتخطى باقي القواعد)
     * @return array{ok:bool,errors:array<int,array{course_id:?int,code:string,text:string}>,hours:int,group_key:?string}
     */
    public function validateItems(int $studentId, array $items, string $mode, string $l, ?int $excludeSubmissionId = null): array
    {
        $errors = [];
        $err = function (?int $courseId, string $code, string $ar, string $en) use (&$errors, $l) {
            $errors[] = ['course_id' => $courseId, 'code' => $code, 'text' => $this->t($l, $ar, $en)];
        };
        $student = $this->studentRow($studentId);
        if (!$student) {
            return ['ok' => false, 'errors' => [['course_id' => null, 'code' => 'student', 'text' => $this->t($l, 'الطالب غير موجود.', 'Student not found.')]], 'hours' => 0, 'group_key' => null];
        }

        // تنضيف: مادة واحدة مرة واحدة.
        $clean = [];
        foreach ($items as $it) {
            $cid = (int) ($it['course_id'] ?? 0);
            if ($cid) {
                $clean[$cid] = ['course_id' => $cid, 'group_id' => !empty($it['group_id']) ? (int) $it['group_id'] : null];
            }
        }
        if (!$clean) {
            $err(null, 'empty', 'اختار مادة واحدة على الأقل.', 'Choose at least one course.');
            return ['ok' => false, 'errors' => $errors, 'hours' => 0, 'group_key' => null];
        }
        $courseIds = array_keys($clean);

        // بوابة السداد: ممنوع تسجيل أي مادة قبل سداد الدفعة الأولى (أو مع قسط متأخر) — بتتفحص عند الإرسال وعند الاعتماد/التعديل.
        $payPolicy = $this->registration->effectivePolicy($student->faculty_id ? (int) $student->faculty_id : null, $student->university_id ? (int) $student->university_id : null);
        $gate = app(AcademicCycleService::class)->paymentGate($studentId, !empty($payPolicy['enforce_payment']), $l);
        if ($gate['required'] && !$gate['satisfied']) {
            $err(null, 'payment', (string) $gate['message'], (string) $gate['message']);
            return ['ok' => false, 'errors' => $errors, 'hours' => 0, 'group_key' => null];
        }

        $courses = DB::table('courses')->whereIn('id', $courseIds)->get()->keyBy('id');
        $groupRows = DB::table('course_groups')->whereIn('course_id', $courseIds)->get()->groupBy('course_id');
        $sessions = DB::table('course_sessions as s')->join('courses as c', 'c.id', '=', 's.course_id')->whereIn('s.course_id', $courseIds)
            ->get(['s.*', 'c.code as course_code', 'c.name_ar as course_name_ar', 'c.name_en as course_name_en'])->groupBy('course_id');
        $policy = $this->registration->effectivePolicy($student->faculty_id ? (int) $student->faculty_id : null, $student->university_id ? (int) $student->university_id : null);
        $enrolledIds = DB::table('course_enrollments')->where('student_id', $studentId)->pluck('course_id')->map(fn ($v) => (int) $v)->all();

        $chosen = []; // course_id => ['group'=>row|null, 'target'=>sessions]
        $hours = 0;
        foreach ($clean as $cid => $it) {
            $c = $courses->get($cid);
            $label = $c ? $c->code : "#{$cid}";
            if (!$c || $c->status !== 'active' || (int) $c->university_id !== (int) $student->university_id
                || ($c->faculty_id && (int) $c->faculty_id !== (int) $student->faculty_id)) {
                $err($cid, 'course_invalid', "المادة {$label} غير متاحة لك.", "Course {$label} is not available to you.");
                continue;
            }
            $hours += (int) $c->credit_hours;
            if ($mode === 'student' && in_array($cid, $enrolledIds, true)) {
                $err($cid, 'already_enrolled', "أنت مسجّل بالفعل في {$label}.", "You are already enrolled in {$label}.");
                continue;
            }
            $cGroups = $groupRows->get($cid, collect());
            $cSessions = $sessions->get($cid, collect());
            $group = null;
            if ($cGroups->isNotEmpty()) {
                if (!$it['group_id']) {
                    $err($cid, 'group_required', "اختار جروب للمادة {$label}.", "Choose a group for {$label}.");
                    continue;
                }
                $group = $cGroups->firstWhere('id', $it['group_id']);
                if (!$group) {
                    $err($cid, 'group_invalid', "المجموعة المختارة غير تابعة للمادة {$label}.", "The selected group does not belong to {$label}.");
                    continue;
                }
                $target = $cSessions->filter(fn ($x) => $x->group_id === null || (int) $x->group_id === (int) $group->id)->values();
            } else {
                $target = $cSessions->filter(fn ($x) => $x->group_id === null)->values();
            }
            if ($target->isEmpty()) {
                $err($cid, 'no_schedule', "ليس للمادة {$label} جدول بعد — لا يمكن تسجيلها.", "{$label} has no timetable yet.");
                continue;
            }
            $chosen[$cid] = ['course' => $c, 'group' => $group, 'target' => $target];
        }

        // رقم الجروب الموحّد.
        $keys = [];
        foreach ($chosen as $cid => $x) {
            if ($x['group']) {
                $keys[$cid] = self::groupKey($x['group']->name);
            }
        }
        $distinct = array_values(array_unique($keys));
        if ($mode === 'student' && config('registration.enforce_same_group', true) && count($distinct) > 1) {
            $first = reset($keys);
            foreach ($keys as $cid => $k) {
                if ($k !== $first) {
                    $err($cid, 'same_group', 'يجب أن تكون كل المواد على رقم المجموعة نفسه (' . $chosen[array_key_first($keys)]['group']->name . ').', 'All courses must use the same group number (' . $chosen[array_key_first($keys)]['group']->name . ').');
                }
            }
        }

        // السعة.
        $taken = $this->takenCounts(array_keys($chosen), $studentId, $excludeSubmissionId);
        foreach ($chosen as $cid => $x) {
            $g = $x['group'];
            if ($g && $g->capacity !== null && ($taken[(int) $g->id] ?? 0) >= (int) $g->capacity) {
                $err($cid, 'group_full', "الجروب {$g->name} في {$x['course']->code} اكتمل.", "Group {$g->name} of {$x['course']->code} is full.");
            }
        }

        // تعارض جوه الجدول.
        $ids = array_keys($chosen);
        $reported = [];
        for ($i = 0; $i < count($ids); $i++) {
            for ($j = $i + 1; $j < count($ids); $j++) {
                $c = $this->groups->clashesBetween($chosen[$ids[$i]]['target'], $chosen[$ids[$j]]['target']);
                if ($c) {
                    $a = $chosen[$ids[$i]]['course']->code;
                    $b = $chosen[$ids[$j]]['course']->code;
                    $err($ids[$j], 'clash', "تعارض مواعيد بين {$a} و {$b}.", "Schedule clash between {$a} and {$b}.");
                    $reported[] = $ids[$j];
                }
            }
        }
        // تعارض مع المسجّل فعلًا.
        if ($chosen) {
            $mine = $this->groups->studentSessions($studentId, null, false)->filter(fn ($m) => !isset($chosen[(int) $m->course_id]))->values();
            foreach ($chosen as $cid => $x) {
                $c = $this->groups->clashesBetween($x['target'], $mine);
                if ($c) {
                    $codes = implode(', ', array_column($c, 'code'));
                    $err($cid, 'clash_enrolled', "{$x['course']->code} بتتعارض مع مواد مسجّل فيها: {$codes}.", "{$x['course']->code} clashes with enrolled courses: {$codes}.");
                }
            }
        }

        if ($mode === 'student') {
            if (!empty($policy['enforce_period']) && !$this->registration->openPeriods($student->faculty_id ? (int) $student->faculty_id : null, (int) $student->university_id, 'enroll')) {
                $err(null, 'period_closed', 'فترة التسجيل مقفولة حاليًا.', 'The registration period is currently closed.');
            }
            if (!empty($policy['enforce_prerequisites'])) {
                foreach ($chosen as $cid => $x) {
                    $missing = $this->registration->missingPrerequisites($cid, $studentId, $l);
                    if ($missing) {
                        $codes = implode(', ', array_column($missing, 'code'));
                        $err($cid, 'prerequisites', "{$x['course']->code} تتطلب أن تنجح أولًا في: {$codes}.", "{$x['course']->code} requires passing: {$codes}.");
                    }
                }
            }
            if (!empty($policy['enforce_hours'])) {
                $gpa = $this->registration->cumulativeGpa($studentId, $l);
                $max = $this->registration->maxHoursFor($policy, $gpa);
                $already = (int) DB::table('course_enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
                    ->where('e.student_id', $studentId)->where('c.status', 'active')->where('e.source', '!=', 'summer')
                    ->whereNotIn('e.course_id', $courseIds)->sum('c.credit_hours');
                if ($already + $hours > $max) {
                    $err(null, 'hours', 'تعدّيت الحد الأقصى للساعات (' . $max . ') — جدولك ' . ($already + $hours) . ' ساعة.', "Over the credit-hour limit ({$max}) — your schedule is " . ($already + $hours) . ' hours.');
                }
            }
        }

        return ['ok' => !$errors, 'errors' => $errors, 'hours' => $hours, 'group_key' => $distinct[0] ?? null];
    }

    private function errorMessage(array $errors): string
    {
        return implode(' ', array_unique(array_column($errors, 'text')));
    }

    // ------------------------------------------------------------------ student: builder

    public function builder(array $scope, string $l): array
    {
        if (($scope['role'] ?? null) !== 'student' || empty($scope['studentId'])) {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        $sid = (int) $scope['studentId'];
        $student = $this->studentRow($sid);
        $facultyId = $scope['facultyId'] ?? null;
        $policy = $this->registration->effectivePolicy($facultyId, $scope['universityId'] ?? null);
        $gpa = $this->registration->cumulativeGpa($sid, $l);
        $term = self::currentTerm();

        $courses = DB::table('courses')->where('university_id', $scope['universityId'])->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('faculty_id')->orWhere('faculty_id', $facultyId))
            ->orderBy('academic_year')->orderBy('semester')->orderBy('code')->get();
        $courseIds = $courses->pluck('id')->all();

        $groupRows = DB::table('course_groups')->whereIn('course_id', $courseIds)->orderBy('sort_order')->orderBy('name')->get()->groupBy('course_id');
        $sessions = DB::table('course_sessions as s')->join('courses as c', 'c.id', '=', 's.course_id')->whereIn('s.course_id', $courseIds)
            ->orderBy('s.day_of_week')->orderBy('s.start_time')
            ->get(['s.*', 'c.code as course_code'])->groupBy('course_id');
        $staff = $this->staffMap($sessions->flatten(1)->pluck('academic_staff_id')->all());
        $taken = $this->takenCounts($courseIds, $sid, null);
        $enrolledIds = DB::table('course_enrollments')->where('student_id', $sid)->pluck('course_id')->map(fn ($v) => (int) $v)->all();
        $passed = $this->registration->passedCourseIds($sid);
        $prereq = DB::table('course_prerequisites as p')->join('courses as c', 'c.id', '=', 'p.prerequisite_course_id')
            ->whereIn('p.course_id', $courseIds)->get(['p.course_id', 'c.id', 'c.code'])->groupBy('course_id');

        $keyMeta = [];
        $out = [];
        foreach ($courses as $c) {
            $cSessions = $sessions->get($c->id, collect());
            $cGroups = $groupRows->get($c->id, collect());
            if ($cSessions->isEmpty()) {
                continue; // مادة ملهاش جدول مش بتظهر للتسجيل (بتظهر للإدارة في coverage).
            }
            $groupOptions = [];
            foreach ($cGroups as $g) {
                $n = $taken[(int) $g->id] ?? 0;
                $gs = $cSessions->filter(fn ($x) => $x->group_id === null || (int) $x->group_id === (int) $g->id)->values();
                $key = self::groupKey($g->name);
                $keyMeta[$key] = $keyMeta[$key] ?? ['key' => $key, 'label' => $g->name, 'courses' => 0];
                $keyMeta[$key]['courses']++;
                $groupOptions[] = [
                    'id' => (int) $g->id, 'name' => $g->name, 'key' => $key,
                    'capacity' => $g->capacity !== null ? (int) $g->capacity : null, 'taken' => $n,
                    'remaining' => $g->capacity !== null ? max(0, (int) $g->capacity - $n) : null,
                    'is_full' => $g->capacity !== null && $n >= (int) $g->capacity,
                    'has_schedule' => $gs->isNotEmpty(),
                    'sessions' => $gs->map(fn ($x) => $this->sessionRow($x, $staff, $cGroups->pluck('name', 'id')->all()))->all(),
                ];
            }
            $missing = collect($prereq->get($c->id, []))->reject(fn ($p) => in_array((int) $p->id, $passed, true))->pluck('code')->values()->all();
            $out[] = [
                'id' => (int) $c->id, 'code' => $c->code, 'name' => $this->courseName($c, $l),
                'credit_hours' => (int) $c->credit_hours,
                'academic_year' => $c->academic_year !== null ? (int) $c->academic_year : null,
                'semester' => $c->semester !== null ? (int) $c->semester : null,
                'enrolled' => in_array((int) $c->id, $enrolledIds, true),
                'missing_prerequisites' => $missing,
                'requires_group' => $cGroups->isNotEmpty(),
                'groups' => $groupOptions,
                'sessions' => $cGroups->isEmpty() ? $cSessions->map(fn ($x) => $this->sessionRow($x, $staff))->all() : [],
            ];
        }

        $mine = $this->groups->studentSessions($sid, null, false)->map(fn ($x) => [
            'course_id' => (int) $x->course_id, 'course_code' => $x->course_code, 'day_of_week' => (int) $x->day_of_week,
            'start_time' => substr($x->start_time, 0, 5), 'end_time' => substr($x->end_time, 0, 5),
        ])->values()->all();
        $enrolledHours = (int) DB::table('course_enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
            ->where('e.student_id', $sid)->where('c.status', 'active')->where('e.source', '!=', 'summer')->sum('c.credit_hours');

        $periods = $this->registration->openPeriods($facultyId, $scope['universityId'] ?? null, 'enroll');
        $current = $this->currentSubmission($sid, $term, $l);

        return ['success' => true, 'data' => [
            'term' => $term,
            'student' => ['id' => $sid, 'name' => $student->full_name ?? null, 'student_number' => $student->student_number ?? null, 'academic_year' => $student->academic_year !== null ? (int) $student->academic_year : null],
            'policy' => ['enforce_same_group' => (bool) config('registration.enforce_same_group', true), 'enforce_period' => (bool) $policy['enforce_period']],
            'period' => [
                'enforced' => (bool) $policy['enforce_period'],
                'open' => (bool) $periods || !$policy['enforce_period'],
                'current' => array_map(fn ($p) => ['id' => (int) $p->id, 'name' => $p->name, 'opens_at' => $p->opens_at, 'closes_at' => $p->closes_at], $periods),
                'next' => $this->registration->nextPeriod($facultyId, $scope['universityId'] ?? null),
                'server_now' => gmdate('Y-m-d H:i:s'),
            ],
            'hours' => ['enrolled' => $enrolledHours, 'max' => $this->registration->maxHoursFor($policy, $gpa), 'gpa' => $gpa],
            'window' => $this->settings->forScope($scope),
            'advisor' => $this->advising->advisorOf($sid),
            'group_keys' => array_values($keyMeta),
            'courses' => $out,
            'enrolled_sessions' => $mine,
            'submission' => $current,
            'payment' => app(AcademicCycleService::class)->paymentGate($sid, !empty($policy['enforce_payment']), $l),
        ]];
    }

    private function currentSubmission(int $studentId, string $term, string $l): ?array
    {
        $s = DB::table('schedule_submissions')->where('student_id', $studentId)->where('term_label', $term)
            ->whereIn('status', ['pending', 'approved', 'rejected'])->orderByRaw("CASE status WHEN 'approved' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END")->orderByDesc('id')->first();
        return $s ? $this->presentSubmission($s, $l) : null;
    }

    private function presentSubmission(object $s, string $l): array
    {
        $items = DB::table('schedule_submission_items as i')->join('courses as c', 'c.id', '=', 'i.course_id')->leftJoin('course_groups as g', 'g.id', '=', 'i.group_id')
            ->where('i.submission_id', $s->id)->orderBy('c.code')->get(['i.course_id', 'i.group_id', 'c.code', 'c.name_ar', 'c.name_en', 'c.credit_hours', 'g.name as group_name']);
        return [
            'id' => (int) $s->id, 'status' => $s->status, 'term' => $s->term_label, 'group_key' => $s->group_key,
            'total_hours' => (int) $s->total_hours, 'student_note' => $s->student_note, 'decision_note' => $s->decision_note,
            'submitted_at' => $s->submitted_at, 'decided_at' => $s->decided_at,
            'items' => $items->map(fn ($i) => [
                'course_id' => (int) $i->course_id, 'group_id' => $i->group_id ? (int) $i->group_id : null,
                'code' => $i->code, 'name' => $this->courseName($i, $l), 'credit_hours' => (int) $i->credit_hours, 'group_name' => $i->group_name,
            ])->values()->all(),
        ];
    }

    // ------------------------------------------------------------------ student: submit / cancel

    public function submit(array $scope, array $items, ?string $note, string $l): array
    {
        if (($scope['role'] ?? null) !== 'student' || empty($scope['studentId'])) {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        $sid = (int) $scope['studentId'];
        $term = self::currentTerm();

        if (DB::table('schedule_submissions')->where('student_id', $sid)->where('term_label', $term)->where('status', 'approved')->exists()) {
            return $this->fail($l, 'جدولك معتمد بالفعل. إذا أردت التعديل فتواصل مع الإدارة أو المرشد.', 'Your schedule is already approved. Ask your advisor or the administration to change it.');
        }

        $v = $this->validateItems($sid, $items, 'student', $l);
        if (!$v['ok']) {
            return $this->fail($l, $this->errorMessage($v['errors']), $this->errorMessage($v['errors']), 422, ['errors' => $v['errors']]);
        }

        $student = $this->studentRow($sid);
        $id = DB::transaction(function () use ($sid, $student, $term, $v, $items, $note) {
            DB::table('schedule_submissions')->where('student_id', $sid)->where('term_label', $term)->whereIn('status', ['pending', 'rejected'])
                ->update(['status' => 'cancelled', 'updated_at' => now()]);
            $id = DB::table('schedule_submissions')->insertGetId([
                'student_id' => $sid, 'university_id' => $student->university_id, 'faculty_id' => $student->faculty_id,
                'term_label' => $term, 'group_key' => $v['group_key'], 'status' => 'pending', 'total_hours' => $v['hours'],
                'student_note' => $note ? mb_substr(trim($note), 0, 1000) : null, 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $seen = [];
            foreach ($items as $it) {
                $cid = (int) ($it['course_id'] ?? 0);
                if (!$cid || isset($seen[$cid])) {
                    continue;
                }
                $seen[$cid] = true;
                DB::table('schedule_submission_items')->insert([
                    'submission_id' => $id, 'course_id' => $cid, 'group_id' => !empty($it['group_id']) ? (int) $it['group_id'] : null,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            return $id;
        });

        $this->notifyReviewers($student, (int) $id);
        return ['success' => true, 'message' => $this->t($l, 'تم إرسال جدولك للمراجعة.', 'Your schedule was sent for review.'), 'data' => ['id' => (int) $id]];
    }

    public function cancel(array $scope, $id, string $l): array
    {
        $s = DB::table('schedule_submissions')->where('id', (int) $id)->where('student_id', (int) ($scope['studentId'] ?? 0))->first();
        if (!$s) {
            return $this->fail($l, 'الجدول غير موجود.', 'Schedule not found.', 404);
        }
        if ($s->status !== 'pending') {
            return $this->fail($l, 'لا يمكن إلغاء جدول تم البتّ فيه.', 'A decided schedule cannot be cancelled.');
        }
        DB::table('schedule_submissions')->where('id', $s->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
        return ['success' => true, 'message' => $this->t($l, 'تم إلغاء الطلب.', 'Request cancelled.'), 'data' => null];
    }

    // ------------------------------------------------------------------ review (management / advisor / course staff)

    /** هل المستخدم يقدر يراجع جدول الطالب ده؟ */
    private function canReview(array $scope, object $s): bool
    {
        if ((int) $s->university_id !== (int) ($scope['universityId'] ?? 0)) {
            return false;
        }
        switch ($scope['role'] ?? null) {
            case 'university':
                return true;
            case 'faculty':
                return (int) $s->faculty_id === (int) $scope['facultyId'];
            case 'academic_staff':
                $staffId = (int) $scope['staffId'];
                $advisor = DB::table('advising_group_students as m')->join('advising_groups as g', 'g.id', '=', 'm.advising_group_id')
                    ->where('m.student_id', $s->student_id)->where('g.advisor_staff_id', $staffId)->exists();
                if ($advisor) {
                    return true;
                }
                return DB::table('schedule_submission_items as i')->join('course_staff as cs', 'cs.course_id', '=', 'i.course_id')
                    ->where('i.submission_id', $s->id)->where('cs.academic_staff_id', $staffId)->exists();
        }
        return false;
    }

    public function reviewList(array $scope, array $f, string $l): array
    {
        if (!in_array($scope['role'] ?? null, ['university', 'faculty', 'academic_staff'], true)) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $q = DB::table('schedule_submissions as s')->join('students as st', 'st.id', '=', 's.student_id')->join('users as u', 'u.id', '=', 'st.user_id')
            ->where('s.university_id', $scope['universityId']);
        if ($scope['role'] === 'faculty') {
            $q->where('s.faculty_id', $scope['facultyId']);
        } elseif ($scope['role'] === 'academic_staff') {
            $staffId = (int) $scope['staffId'];
            $q->where(function ($w) use ($staffId) {
                $w->whereExists(fn ($x) => $x->select(DB::raw(1))->from('advising_group_students as m')->join('advising_groups as g', 'g.id', '=', 'm.advising_group_id')
                        ->whereColumn('m.student_id', 's.student_id')->where('g.advisor_staff_id', $staffId))
                  ->orWhereExists(fn ($x) => $x->select(DB::raw(1))->from('schedule_submission_items as i')->join('course_staff as cs', 'cs.course_id', '=', 'i.course_id')
                        ->whereColumn('i.submission_id', 's.id')->where('cs.academic_staff_id', $staffId));
            });
        }
        $status = $f['status'] ?? 'pending';
        if ($status !== 'all' && in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true)) {
            $q->where('s.status', $status);
        } elseif ($status === 'all') {
            $q->where('s.status', '!=', 'cancelled');
        }
        if (!empty($f['term'])) {
            $q->where('s.term_label', (string) $f['term']);
        }
        if (!empty($f['advising_group_id'])) {
            $q->whereExists(fn ($x) => $x->select(DB::raw(1))->from('advising_group_students as m')->whereColumn('m.student_id', 's.student_id')->where('m.advising_group_id', (int) $f['advising_group_id']));
        }
        if (!empty($f['q'])) {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $f['q'])) . '%';
            $q->where(fn ($w) => $w->where('u.full_name', 'like', $like)->orWhere('st.student_number', 'like', $like));
        }

        $total = (clone $q)->count();
        $page = max(1, (int) ($f['page'] ?? 1));
        $per = 25;
        $rows = $q->orderByRaw("CASE s.status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 WHEN 'rejected' THEN 2 ELSE 3 END")->orderByDesc('s.submitted_at')
            ->offset(($page - 1) * $per)->limit($per)
            ->get(['s.*', 'st.student_number', 'st.academic_year', 'u.full_name']);

        $itemRows = DB::table('schedule_submission_items as i')->join('courses as c', 'c.id', '=', 'i.course_id')->leftJoin('course_groups as g', 'g.id', '=', 'i.group_id')
            ->whereIn('i.submission_id', $rows->pluck('id'))->get(['i.submission_id', 'c.code', 'g.name as group_name'])->groupBy('submission_id');
        $advisors = DB::table('advising_group_students as m')->join('advising_groups as g', 'g.id', '=', 'm.advising_group_id')
            ->leftJoin('academic_staff as a', 'a.id', '=', 'g.advisor_staff_id')->leftJoin('users as au', 'au.id', '=', 'a.user_id')
            ->whereIn('m.student_id', $rows->pluck('student_id'))->get(['m.student_id', 'g.name as gname', 'au.full_name as advisor'])->keyBy('student_id');

        return ['success' => true, 'data' => [
            'items' => $rows->map(function ($s) use ($itemRows, $advisors) {
                $its = $itemRows->get($s->id, collect());
                $adv = $advisors->get($s->student_id);
                return [
                    'id' => (int) $s->id, 'status' => $s->status, 'term' => $s->term_label, 'group_key' => $s->group_key,
                    'student' => ['id' => (int) $s->student_id, 'full_name' => $s->full_name, 'student_number' => $s->student_number, 'academic_year' => $s->academic_year !== null ? (int) $s->academic_year : null],
                    'advisor' => $adv ? ['name' => $adv->advisor, 'group' => $adv->gname] : null,
                    'total_hours' => (int) $s->total_hours, 'courses_count' => $its->count(),
                    'courses' => $its->map(fn ($i) => $i->code . ($i->group_name ? ' · ' . $i->group_name : ''))->values()->all(),
                    'submitted_at' => $s->submitted_at, 'decided_at' => $s->decided_at, 'decision_note' => $s->decision_note,
                ];
            })->values()->all(),
            'total' => $total, 'page' => $page, 'per_page' => $per,
            'term' => self::currentTerm(),
            'counts' => $this->reviewCounts($scope),
        ]];
    }

    private function reviewCounts(array $scope): array
    {
        $q = DB::table('schedule_submissions as s')->where('s.university_id', $scope['universityId'])->where('s.term_label', self::currentTerm());
        if ($scope['role'] === 'faculty') {
            $q->where('s.faculty_id', $scope['facultyId']);
        } elseif ($scope['role'] === 'academic_staff') {
            $staffId = (int) $scope['staffId'];
            $q->where(function ($w) use ($staffId) {
                $w->whereExists(fn ($x) => $x->select(DB::raw(1))->from('advising_group_students as m')->join('advising_groups as g', 'g.id', '=', 'm.advising_group_id')
                        ->whereColumn('m.student_id', 's.student_id')->where('g.advisor_staff_id', $staffId))
                  ->orWhereExists(fn ($x) => $x->select(DB::raw(1))->from('schedule_submission_items as i')->join('course_staff as cs', 'cs.course_id', '=', 'i.course_id')
                        ->whereColumn('i.submission_id', 's.id')->where('cs.academic_staff_id', $staffId));
            });
        }
        $c = $q->selectRaw('s.status, COUNT(*) as n')->groupBy('s.status')->pluck('n', 'status');
        return ['pending' => (int) ($c['pending'] ?? 0), 'approved' => (int) ($c['approved'] ?? 0), 'rejected' => (int) ($c['rejected'] ?? 0)];
    }

    public function reviewShow(array $scope, $id, string $l): array
    {
        $s = DB::table('schedule_submissions')->where('id', (int) $id)->first();
        if (!$s || !$this->canReview($scope, $s)) {
            return $this->fail($l, 'الجدول غير موجود.', 'Schedule not found.', 404);
        }
        $student = $this->studentRow((int) $s->student_id);
        $sub = $this->presentSubmission($s, $l);

        // جلسات الجدول كما هو مقترح + فحص القواعد للإدارة (staff mode) عشان تشوف أي مشكلة قبل الموافقة.
        $sessions = collect();
        foreach ($sub['items'] as $it) {
            $sessions = $sessions->concat($this->groups->groupSessions((int) $it['course_id'], $it['group_id']));
        }
        $staff = $this->staffMap($sessions->pluck('academic_staff_id')->all());
        $groupNames = DB::table('course_groups')->whereIn('course_id', array_column($sub['items'], 'course_id'))->pluck('name', 'id')->all();
        $check = $s->status === 'cancelled' ? ['ok' => true, 'errors' => []] : $this->validateItems((int) $s->student_id, $sub['items'], 'staff', $l, (int) $s->id);

        $policy = $this->registration->effectivePolicy($student->faculty_id ? (int) $student->faculty_id : null, (int) $student->university_id);
        $gpa = $this->registration->cumulativeGpa((int) $s->student_id, $l);

        return ['success' => true, 'data' => [
            'submission' => $sub,
            'student' => [
                'id' => (int) $student->id, 'full_name' => $student->full_name, 'student_number' => $student->student_number,
                'academic_year' => $student->academic_year !== null ? (int) $student->academic_year : null,
                'faculty' => $this->ar($l) ? ($student->fac_ar ?: $student->fac_en) : ($student->fac_en ?: $student->fac_ar),
                'gpa' => $gpa ?? ($student->gpa !== null ? (float) $student->gpa : null),
                'max_hours' => $this->registration->maxHoursFor($policy, $gpa),
            ],
            'advisor' => $this->advising->advisorOf((int) $s->student_id),
            'sessions' => $sessions->map(fn ($x) => $this->sessionRow($x, $staff, $groupNames))->values()->all(),
            'issues' => $check['errors'],
            'window' => $this->settings->effective($student->faculty_id ? (int) $student->faculty_id : null, (int) $student->university_id),
            'can_decide' => in_array($s->status, ['pending'], true),
            'can_edit' => in_array($s->status, ['pending', 'approved'], true),
        ]];
    }

    /** مواد الكلية المتاحة لتعديل جدول طالب (الإدارة): مع مجموعاتها وسعتها — بدون قواعد الطالب. */
    public function editorCatalog(array $scope, $id, string $l): array
    {
        $s = DB::table('schedule_submissions')->where('id', (int) $id)->first();
        if (!$s || !$this->canReview($scope, $s)) {
            return $this->fail($l, 'الجدول غير موجود.', 'Schedule not found.', 404);
        }
        $courses = DB::table('courses')->where('university_id', $s->university_id)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('faculty_id')->orWhere('faculty_id', $s->faculty_id))->orderBy('code')->get();
        $ids = $courses->pluck('id')->all();
        $groupRows = DB::table('course_groups')->whereIn('course_id', $ids)->orderBy('sort_order')->orderBy('name')->get()->groupBy('course_id');
        $taken = $this->takenCounts($ids, (int) $s->student_id, (int) $s->id);
        $hasSessions = DB::table('course_sessions')->whereIn('course_id', $ids)->distinct()->pluck('course_id')->map(fn ($v) => (int) $v)->all();
        return ['success' => true, 'data' => $courses->filter(fn ($c) => in_array((int) $c->id, $hasSessions, true))->map(fn ($c) => [
            'id' => (int) $c->id, 'code' => $c->code, 'name' => $this->courseName($c, $l), 'credit_hours' => (int) $c->credit_hours,
            'groups' => $groupRows->get($c->id, collect())->map(fn ($g) => [
                'id' => (int) $g->id, 'name' => $g->name, 'capacity' => $g->capacity !== null ? (int) $g->capacity : null,
                'taken' => $taken[(int) $g->id] ?? 0,
            ])->values()->all(),
        ])->values()->all()];
    }

    public function approve(array $scope, $id, ?string $note, string $l): array
    {
        $s = DB::table('schedule_submissions')->where('id', (int) $id)->first();
        if (!$s || !$this->canReview($scope, $s)) {
            return $this->fail($l, 'الجدول غير موجود.', 'Schedule not found.', 404);
        }
        if ($s->status !== 'pending') {
            return $this->fail($l, 'سبق البتّ في هذا الجدول.', 'This schedule has already been decided.');
        }
        $items = DB::table('schedule_submission_items')->where('submission_id', $s->id)->get(['course_id', 'group_id'])
            ->map(fn ($i) => ['course_id' => (int) $i->course_id, 'group_id' => $i->group_id ? (int) $i->group_id : null])->all();
        $v = $this->validateItems((int) $s->student_id, $items, 'staff', $l, (int) $s->id);
        if (!$v['ok']) {
            return $this->fail($l, $this->errorMessage($v['errors']) . ' — عدّل الجدول الأول.', $this->errorMessage($v['errors']) . ' — edit the schedule first.', 422, ['errors' => $v['errors']]);
        }
        DB::transaction(function () use ($s, $items, $scope, $note) {
            $this->applyEnrollments((int) $s->student_id, $items);
            DB::table('schedule_submissions')->where('id', $s->id)->update([
                'status' => 'approved', 'decision_note' => $note ? mb_substr(trim($note), 0, 1000) : null,
                'decided_by_user_id' => $scope['userId'], 'decided_by_role' => $scope['role'], 'decided_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('course_enrollment_requests')->where('student_id', $s->student_id)->where('status', 'pending')->where('type', 'enroll')
                ->whereIn('course_id', array_column($items, 'course_id'))->update(['status' => 'cancelled', 'updated_at' => now()]);
        });
        $this->notifyStudent((int) $s->student_id, 'approved', $note);
        return ['success' => true, 'message' => $this->t($l, 'تمت الموافقة على الجدول وتسجيل الطالب.', 'Schedule approved and the student enrolled.'), 'data' => null];
    }

    public function reject(array $scope, $id, ?string $note, string $l): array
    {
        $s = DB::table('schedule_submissions')->where('id', (int) $id)->first();
        if (!$s || !$this->canReview($scope, $s)) {
            return $this->fail($l, 'الجدول غير موجود.', 'Schedule not found.', 404);
        }
        if ($s->status !== 'pending') {
            return $this->fail($l, 'سبق البتّ في هذا الجدول.', 'This schedule has already been decided.');
        }
        $note = trim((string) $note);
        if ($note === '') {
            return $this->fail($l, 'اكتب سبب الرفض ليتمكن الطالب من التعديل.', 'Write the reason so the student can fix it.');
        }
        DB::table('schedule_submissions')->where('id', $s->id)->update([
            'status' => 'rejected', 'decision_note' => mb_substr($note, 0, 1000),
            'decided_by_user_id' => $scope['userId'], 'decided_by_role' => $scope['role'], 'decided_at' => now(), 'updated_at' => now(),
        ]);
        $this->notifyStudent((int) $s->student_id, 'rejected', $note);
        return ['success' => true, 'message' => $this->t($l, 'تم رفض الجدول وإبلاغ الطالب.', 'Schedule rejected and the student notified.'), 'data' => null];
    }

    /** تعديل الإدارة لجدول طالب (معلّق أو معتمد): نفس فحص التعارض والسعة، ومزامنة التسجيل لو معتمد. */
    public function editItems(array $scope, $id, array $items, ?string $note, string $l): array
    {
        $s = DB::table('schedule_submissions')->where('id', (int) $id)->first();
        if (!$s || !$this->canReview($scope, $s)) {
            return $this->fail($l, 'الجدول غير موجود.', 'Schedule not found.', 404);
        }
        if (!in_array($s->status, ['pending', 'approved'], true)) {
            return $this->fail($l, 'لا يمكن تعديل جدول مرفوض أو ملغى.', 'A rejected or cancelled schedule cannot be edited.');
        }
        $v = $this->validateItems((int) $s->student_id, $items, 'staff', $l, (int) $s->id);
        if (!$v['ok']) {
            return $this->fail($l, $this->errorMessage($v['errors']), $this->errorMessage($v['errors']), 422, ['errors' => $v['errors']]);
        }
        $clean = [];
        foreach ($items as $it) {
            $cid = (int) ($it['course_id'] ?? 0);
            if ($cid) {
                $clean[$cid] = ['course_id' => $cid, 'group_id' => !empty($it['group_id']) ? (int) $it['group_id'] : null];
            }
        }
        $clean = array_values($clean);

        if ($s->status === 'approved') {
            $oldIds = DB::table('schedule_submission_items')->where('submission_id', $s->id)->pluck('course_id')->map(fn ($x) => (int) $x)->all();
            $removed = array_diff($oldIds, array_column($clean, 'course_id'));
            if ($removed && DB::table('course_final_grades')->where('student_id', $s->student_id)->whereIn('course_id', $removed)->exists()) {
                return $this->fail($l, 'لا يمكن إزالة مادة للطالب فيها درجات.', 'You cannot remove a course the student already has grades for.');
            }
        }

        DB::transaction(function () use ($s, $clean, $v, $scope, $note) {
            if ($s->status === 'approved') {
                $oldIds = DB::table('schedule_submission_items')->where('submission_id', $s->id)->pluck('course_id')->map(fn ($x) => (int) $x)->all();
                $removed = array_diff($oldIds, array_column($clean, 'course_id'));
                if ($removed) {
                    DB::table('course_enrollments')->where('student_id', $s->student_id)->whereIn('course_id', $removed)->delete();
                }
                $this->applyEnrollments((int) $s->student_id, $clean);
            }
            DB::table('schedule_submission_items')->where('submission_id', $s->id)->delete();
            foreach ($clean as $it) {
                DB::table('schedule_submission_items')->insert(['submission_id' => $s->id, 'course_id' => $it['course_id'], 'group_id' => $it['group_id'], 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('schedule_submissions')->where('id', $s->id)->update([
                'group_key' => $v['group_key'], 'total_hours' => $v['hours'],
                'decision_note' => $note ? mb_substr(trim($note), 0, 1000) : $s->decision_note,
                'decided_by_user_id' => $s->status === 'approved' ? $scope['userId'] : $s->decided_by_user_id, 'updated_at' => now(),
            ]);
        });
        $this->notifyStudent((int) $s->student_id, 'edited', $note);
        return ['success' => true, 'message' => $this->t($l, 'تم تعديل الجدول.', 'Schedule updated.'), 'data' => null];
    }

    private function applyEnrollments(int $studentId, array $items): void
    {
        foreach ($items as $it) {
            $exists = DB::table('course_enrollments')->where('course_id', $it['course_id'])->where('student_id', $studentId)->exists();
            if ($exists) {
                DB::table('course_enrollments')->where('course_id', $it['course_id'])->where('student_id', $studentId)->update(['group_id' => $it['group_id'], 'updated_at' => now()]);
            } else {
                DB::table('course_enrollments')->insert([
                    'course_id' => $it['course_id'], 'student_id' => $studentId, 'group_id' => $it['group_id'], 'source' => 'schedule',
                    'enrolled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    // ------------------------------------------------------------------ official schedule

    /**
     * الجدول الرسمي: الطالب بيشوف جدوله (بعد الموافقة) — والإدارة/المرشد بيشوفوا جدول أي طالب في نطاقهم.
     * @param ?int $studentId  مطلوب لغير الطالب
     */
    public function official(array $scope, ?int $studentId, string $l): array
    {
        $role = $scope['role'] ?? null;
        if ($role === 'student') {
            $studentId = (int) ($scope['studentId'] ?? 0);
        } elseif (!$studentId) {
            return $this->fail($l, 'حدّد الطالب.', 'Specify the student.');
        }
        $student = $this->studentRow((int) $studentId);
        if (!$student || (int) $student->university_id !== (int) ($scope['universityId'] ?? 0)) {
            return $this->fail($l, 'الطالب غير موجود.', 'Student not found.', 404);
        }
        if ($role === 'faculty' && (int) $student->faculty_id !== (int) $scope['facultyId']) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        if ($role === 'academic_staff') {
            $isAdvisor = DB::table('advising_group_students as m')->join('advising_groups as g', 'g.id', '=', 'm.advising_group_id')
                ->where('m.student_id', $student->id)->where('g.advisor_staff_id', (int) $scope['staffId'])->exists();
            $teaches = DB::table('course_enrollments as e')->join('course_staff as cs', 'cs.course_id', '=', 'e.course_id')
                ->where('e.student_id', $student->id)->where('cs.academic_staff_id', (int) $scope['staffId'])->exists();
            if (!$isAdvisor && !$teaches) {
                return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
            }
        }

        $term = self::currentTerm();
        $sub = DB::table('schedule_submissions')->where('student_id', $student->id)->where('status', 'approved')->orderByDesc('term_label')->orderByDesc('id')->first();

        // مصدر الجدول: الجدول المعتمد، وإلا التسجيل الفعلي (طلاب قدامى متسجّلين من غير جدول).
        if ($sub) {
            $items = DB::table('schedule_submission_items')->where('submission_id', $sub->id)->get(['course_id', 'group_id']);
            $termLabel = $sub->term_label;
        } else {
            $items = DB::table('course_enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')->where('e.student_id', $student->id)->where('c.status', 'active')
                ->where('e.source', '!=', 'summer')->get(['e.course_id', 'e.group_id']);
            $termLabel = $term;
        }
        if ($items->isEmpty()) {
            $pending = DB::table('schedule_submissions')->where('student_id', $student->id)->whereIn('status', ['pending', 'rejected'])->orderByDesc('id')->first();
            return ['success' => true, 'data' => [
                'ready' => false,
                'status' => $pending->status ?? 'none',
                'decision_note' => $pending->decision_note ?? null,
                'term' => $term,
                'student' => ['id' => (int) $student->id, 'full_name' => $student->full_name],
            ]];
        }

        $courseIds = $items->pluck('course_id')->map(fn ($v) => (int) $v)->all();
        $courses = DB::table('courses')->whereIn('id', $courseIds)->get()->keyBy('id');
        $groupNames = DB::table('course_groups')->whereIn('course_id', $courseIds)->pluck('name', 'id')->all();
        $sessions = collect();
        foreach ($items as $it) {
            $sessions = $sessions->concat($this->groups->groupSessions((int) $it->course_id, $it->group_id ? (int) $it->group_id : null));
        }
        $staff = $this->staffMap($sessions->pluck('academic_staff_id')->all());
        $courseStaff = DB::table('course_staff as cs')->join('academic_staff as a', 'a.id', '=', 'cs.academic_staff_id')->join('users as u', 'u.id', '=', 'a.user_id')
            ->whereIn('cs.course_id', $courseIds)->get(['cs.course_id', 'a.staff_number', 'u.full_name'])->groupBy('course_id');

        $policy = $this->registration->effectivePolicy($student->faculty_id ? (int) $student->faculty_id : null, (int) $student->university_id);
        $gpa = $this->registration->cumulativeGpa((int) $student->id, $l);
        $registered = 0;
        $courseRows = [];
        foreach ($items as $it) {
            $c = $courses->get((int) $it->course_id);
            if (!$c) {
                continue;
            }
            $registered += (int) $c->credit_hours;
            $mine = $sessions->where('course_id', (int) $c->id);
            $sessionStaff = $mine->pluck('academic_staff_id')->filter()->unique()->map(fn ($x) => $staff[(int) $x]['name'] ?? null)->filter()->values()->all();
            $courseRows[] = [
                'course_id' => (int) $c->id, 'code' => $c->code, 'name' => $this->courseName($c, $l), 'credit_hours' => (int) $c->credit_hours,
                'group_name' => $it->group_id ? ($groupNames[(int) $it->group_id] ?? null) : null,
                'staff' => $sessionStaff ?: collect($courseStaff->get($c->id, []))->pluck('full_name')->values()->all(),
            ];
        }
        usort($courseRows, fn ($a, $b) => strcmp($a['code'], $b['code']));

        return ['success' => true, 'data' => [
            'ready' => true,
            'source' => $sub ? 'approved_submission' : 'enrollments',
            'term' => $termLabel,
            'approved_at' => $sub->decided_at ?? null,
            'student' => [
                'id' => (int) $student->id, 'full_name' => $student->full_name, 'student_number' => $student->student_number,
                'academic_year' => $student->academic_year !== null ? (int) $student->academic_year : null,
                'faculty' => $this->ar($l) ? ($student->fac_ar ?: $student->fac_en) : ($student->fac_en ?: $student->fac_ar),
                'gpa' => $gpa ?? ($student->gpa !== null ? (float) $student->gpa : null),
            ],
            'advisor' => $this->advising->advisorOf((int) $student->id),
            'hours' => ['allowed' => $this->registration->maxHoursFor($policy, $gpa), 'registered' => $registered],
            'courses' => $courseRows,
            'sessions' => $sessions->sortBy([['day_of_week', 'asc'], ['start_time', 'asc']])->map(function ($x) use ($staff, $groupNames, $courses, $l) {
                $row = $this->sessionRow($x, $staff, $groupNames);
                $row['course_name'] = isset($courses[(int) $x->course_id]) ? $this->courseName($courses[(int) $x->course_id], $l) : null;
                return $row;
            })->values()->all(),
            'window' => $this->settings->effective($student->faculty_id ? (int) $student->faculty_id : null, (int) $student->university_id),
        ]];
    }

    // ------------------------------------------------------------------ notifications (never break the flow)

    private function notifyReviewers(object $student, int $submissionId): void
    {
        try {
            $title = 'طلب اعتماد جدول دراسي';
            $body = 'الطالب ' . $student->full_name . ' (' . $student->student_number . ') أرسل جدوله للمراجعة.';
            $users = [];
            $adv = $this->advising->advisorOf((int) $student->id);
            if ($adv && !empty($adv['user_id'])) {
                $users[(int) $adv['user_id']] = '/academic-staff/schedule-review';
            }
            if ($student->faculty_id) {
                $fu = DB::table('faculties')->where('id', $student->faculty_id)->value('user_id');
                if ($fu) {
                    $users[(int) $fu] = '/faculty/schedule-review';
                }
            }
            foreach ($users as $uid => $link) {
                $this->notifications->notify($uid, 'schedule_submission', $title, $body, $link . '?submission=' . $submissionId, 'normal');
            }
        } catch (\Throwable $e) {
        }
    }

    private function notifyStudent(int $studentId, string $result, ?string $note): void
    {
        try {
            $uid = DB::table('students')->where('id', $studentId)->value('user_id');
            $title = match ($result) {
                'approved' => 'تم اعتماد جدولك الدراسي',
                'rejected' => 'تم رفض جدولك الدراسي',
                default    => 'تم تعديل جدولك الدراسي',
            };
            $link = $result === 'rejected' ? '/student/schedule-registration' : '/student/my-schedule';
            $this->notifications->notify((int) $uid, 'schedule_result', $title, $note ?: null, $link, 'normal');
        } catch (\Throwable $e) {
        }
    }
}
