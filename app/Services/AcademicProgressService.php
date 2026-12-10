<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * دورة حياة الطالب الأكاديمية — مصدر الحقيقة الوحيد لتقدّمه من يوم القيد لحد التخرج.
 *
 *  بتجمع في مكان واحد (من غير ما تبني مصدر بيانات موازي):
 *    - الدرجات المنشورة والـ GPA الفصلي والتراكمي          (GradingService::transcriptData)
 *    - الساعات المحاولة والمنجزة والمتبقية                  (course_final_grades × courses.credit_hours)
 *    - مدة الدراسة المقررة والحد الأقصى والفصول الموقوفة    (graduation_requirements + students.study_start_date)
 *    - الرسوب والمواد اللي لسه ماتنجحش (موال) وعدد المحاولات (course_grade_attempts)
 *    - المواد الإجبارية الناقصة                              (courses.is_required)
 *    - الفصل الصيفي (ساعات وفصول)                            (summer_registrations)
 *    - الموقف الأكاديمي (جيد / إنذار / خطر فصل) وسلسلة فصول الإنذار
 *    - المستحقات المالية المتأخرة
 *    - مرتبة الشرف المتوقعة والمستوى (السنة) المحسوب من الساعات
 *    - قائمة شروط التخرج (checks) اللي GraduationService بتضيف عليها شرط المشروع.
 *
 *  sync() بيكتب الخلاصة في students (gpa / earned_hours / attempted_hours / academic_standing / academic_year)
 *  وبيتنادى بعد نشر النتايج أو إلغاء نشرها، فـ students.gpa عمره ما بيفضل قديم.
 */
class AcademicProgressService
{
    public const STATUSES = ['active', 'suspended', 'withdrawn', 'dismissed', 'graduated'];
    public const SCOPES = ['global', 'university', 'faculty', 'department'];

    /** الأعمدة اللي ممكن تتورّث من مستوى أعلى (نفس أسماء أعمدة graduation_requirements). */
    private const FIELDS = [
        'duration_years', 'max_years', 'min_total_hours', 'min_cgpa', 'probation_cgpa', 'max_probation_terms',
        'require_project', 'require_required_courses', 'require_no_failed_courses', 'require_fees_cleared',
        'summer_allowed', 'max_summer_hours', 'honors_cgpa', 'high_honors_cgpa',
    ];
    private const BOOLS = ['require_project', 'require_required_courses', 'require_no_failed_courses', 'require_fees_cleared', 'summer_allowed'];

    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function lbl(string $ar, string $en): array
    {
        return ['ar' => $ar, 'en' => $en];
    }

    // ================================================================== requirements (graduation_requirements)

    /** القيم الافتراضية من config/academic.php. */
    public function defaults(): array
    {
        $d = [];
        foreach (self::FIELDS as $f) {
            $d[$f] = config('academic.' . $f);
        }
        if ($d['max_years'] === null) {
            $d['max_years'] = round((float) config('academic.duration_years', 4) * (float) config('academic.max_years_factor', 1.5), 1);
        }
        return $d;
    }

    /**
     * الشروط الفعّالة لطالب: القسم ← الكلية ← الجامعة ← global ← config. العمود الفاضي بيورّث.
     * @return array<string,mixed> الحقول + 'levels' (المستويات اللي لقينا فيها صف فعلًا)
     */
    public function requirementFor(?int $departmentId, ?int $facultyId, ?int $universityId): array
    {
        $out = $this->defaults();
        $levels = [];
        if (!Schema::hasTable('graduation_requirements')) {
            return $out + ['levels' => $levels];
        }
        $chain = [['global', 0]];
        if ($universityId) {
            $chain[] = ['university', $universityId];
        }
        if ($facultyId) {
            $chain[] = ['faculty', $facultyId];
        }
        if ($departmentId) {
            $chain[] = ['department', $departmentId];
        }
        $maxExplicit = false;
        foreach ($chain as [$type, $id]) {
            $row = DB::table('graduation_requirements')->where('scope_type', $type)->where('scope_id', $id)->first();
            if (!$row) {
                continue;
            }
            $levels[] = $type;
            foreach (self::FIELDS as $f) {
                if ($row->{$f} !== null) {
                    $out[$f] = in_array($f, self::BOOLS, true) ? (bool) $row->{$f} : (is_numeric($row->{$f}) ? $row->{$f} + 0 : $row->{$f});
                    if ($f === 'max_years') {
                        $maxExplicit = true;
                    }
                }
            }
            // لو المدة اتغيّرت في المستوى ده ومفيش حد أقصى صريح، الحد الأقصى يتبع المدة الجديدة.
            if ($row->duration_years !== null && $row->max_years === null && !$maxExplicit) {
                $out['max_years'] = round((float) $row->duration_years * (float) config('academic.max_years_factor', 1.5), 1);
            }
        }
        foreach (self::BOOLS as $b) {
            $out[$b] = (bool) $out[$b];
        }
        return $out + ['levels' => $levels];
    }

    /** الصف المحفوظ على مستوى واحد + القيم الفعّالة بعد الوراثة (لشاشة الإعداد). */
    public function requirementEditor(string $scopeType, int $scopeId): array
    {
        $row = Schema::hasTable('graduation_requirements')
            ? DB::table('graduation_requirements')->where('scope_type', $scopeType)->where('scope_id', $scopeType === 'global' ? 0 : $scopeId)->first()
            : null;
        $own = [];
        foreach (self::FIELDS as $f) {
            $own[$f] = $row && $row->{$f} !== null ? (in_array($f, self::BOOLS, true) ? (bool) $row->{$f} : $row->{$f} + 0) : null;
        }
        [$dep, $fac, $uni] = $this->ancestry($scopeType, $scopeId);
        return ['scope_type' => $scopeType, 'scope_id' => $scopeType === 'global' ? 0 : $scopeId, 'own' => $own, 'effective' => $this->requirementFor($dep, $fac, $uni), 'defaults' => $this->defaults()];
    }

    /** @return array{0:?int,1:?int,2:?int} [department, faculty, university] لمستوى معيّن. */
    private function ancestry(string $scopeType, int $scopeId): array
    {
        if ($scopeType === 'department') {
            $d = DB::table('departments')->where('id', $scopeId)->first(['faculty_id']);
            $fac = $d ? (int) $d->faculty_id : null;
            $uni = $fac ? (int) DB::table('faculties')->where('id', $fac)->value('university_id') : null;
            return [$scopeId, $fac, $uni ?: null];
        }
        if ($scopeType === 'faculty') {
            $uni = (int) DB::table('faculties')->where('id', $scopeId)->value('university_id');
            return [null, $scopeId, $uni ?: null];
        }
        if ($scopeType === 'university') {
            return [null, null, $scopeId];
        }
        return [null, null, null];
    }

    /**
     * يحفظ شروط مستوى واحد. null أو '' = يورّث من الأعلى. بيتحقق من القيم ومن إن المستوى يخص المستخدم.
     * @return array{success:bool,message?:string,code?:int,data?:array}
     */
    public function saveRequirement(string $scopeType, int $scopeId, array $d, ?int $userId, string $l = 'ar'): array
    {
        if (!in_array($scopeType, self::SCOPES, true)) {
            return ['success' => false, 'message' => $this->ar($l) ? 'مستوى غير صالح.' : 'Invalid scope.', 'code' => 422];
        }
        $scopeId = $scopeType === 'global' ? 0 : $scopeId;
        $vals = [];
        foreach (self::FIELDS as $f) {
            if (!array_key_exists($f, $d)) {
                continue;
            }
            $v = $d[$f];
            if ($v === '' || $v === null) {
                $vals[$f] = null;
                continue;
            }
            if (in_array($f, self::BOOLS, true)) {
                $vals[$f] = filter_var($v, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
                continue;
            }
            if (!is_numeric($v)) {
                return ['success' => false, 'message' => $this->ar($l) ? "قيمة غير رقمية: {$f}" : "Non-numeric value: {$f}", 'code' => 422];
            }
            $vals[$f] = (float) $v;
        }
        $bounds = [
            'duration_years' => [1, 10], 'max_years' => [1, 20], 'min_total_hours' => [1, 400], 'min_cgpa' => [0, 4], 'probation_cgpa' => [0, 4],
            'max_probation_terms' => [1, 10], 'max_summer_hours' => [0, 30], 'honors_cgpa' => [0, 4], 'high_honors_cgpa' => [0, 4],
        ];
        foreach ($bounds as $f => [$lo, $hi]) {
            if (isset($vals[$f]) && ($vals[$f] < $lo || $vals[$f] > $hi)) {
                return ['success' => false, 'message' => $this->ar($l) ? "القيمة خارج النطاق ({$lo}–{$hi}): {$f}" : "Out of range ({$lo}-{$hi}): {$f}", 'code' => 422];
            }
        }
        $dur = $vals['duration_years'] ?? null;
        $max = $vals['max_years'] ?? null;
        if ($dur !== null && $max !== null && $max < $dur) {
            return ['success' => false, 'message' => $this->ar($l) ? 'يجب أن يكون الحد الأقصى للسنوات ≥ مدة الدراسة.' : 'Max years must be ≥ the program duration.', 'code' => 422];
        }
        $honors = $vals['honors_cgpa'] ?? null;
        $high = $vals['high_honors_cgpa'] ?? null;
        if ($honors !== null && $high !== null && $high < $honors) {
            return ['success' => false, 'message' => $this->ar($l) ? 'يجب أن يكون معدل مرتبة الشرف الأولى ≥ معدل مرتبة الشرف.' : 'High-honors CGPA must be ≥ honors CGPA.', 'code' => 422];
        }
        if ($scopeType !== 'global' && !$this->scopeExists($scopeType, $scopeId)) {
            return ['success' => false, 'message' => $this->ar($l) ? 'المستوى غير موجود.' : 'Scope not found.', 'code' => 404];
        }

        $now = now();
        $existing = DB::table('graduation_requirements')->where('scope_type', $scopeType)->where('scope_id', $scopeId)->first();
        if ($existing) {
            DB::table('graduation_requirements')->where('id', $existing->id)->update($vals + ['updated_by_user_id' => $userId, 'updated_at' => $now]);
        } else {
            DB::table('graduation_requirements')->insert($vals + ['scope_type' => $scopeType, 'scope_id' => $scopeId, 'updated_by_user_id' => $userId, 'created_at' => $now, 'updated_at' => $now]);
        }
        return ['success' => true, 'data' => $this->requirementEditor($scopeType, $scopeId)];
    }

    public function resetRequirement(string $scopeType, int $scopeId): void
    {
        DB::table('graduation_requirements')->where('scope_type', $scopeType)->where('scope_id', $scopeType === 'global' ? 0 : $scopeId)->delete();
    }

    private function scopeExists(string $type, int $id): bool
    {
        $table = ['university' => 'universities', 'faculty' => 'faculties', 'department' => 'departments'][$type] ?? null;
        return $table !== null && DB::table($table)->where('id', $id)->exists();
    }

    // ================================================================== progress

    /**
     * ملف التقدّم الأكاديمي الكامل لطالب. null لو الطالب مش موجود.
     * @return array<string,mixed>|null
     */
    public function progress(int $studentId, string $l = 'ar'): ?array
    {
        $st = DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')->where('s.id', $studentId)
            ->first(['s.*', 'u.full_name', 'u.status as account_status', 'u.created_at as user_created_at']);
        if (!$st) {
            return null;
        }
        $req = $this->requirementFor($st->department_id ? (int) $st->department_id : null, $st->faculty_id ? (int) $st->faculty_id : null, $st->university_id ? (int) $st->university_id : null);
        $tr = app(GradingService::class)->transcriptData($studentId, $l);
        $terms = $tr['terms'] ?? [];
        $cum = $tr['cumulative'] ?? [];
        $cgpa = $cum['gpa'] ?? null;
        $earned = (int) ($cum['earned_hours'] ?? 0);
        $attempted = (int) ($cum['attempted_hours'] ?? 0);
        $minHours = (int) $req['min_total_hours'];
        $status = $st->academic_status ?? 'active';
        $suspended = (int) ($st->suspended_terms ?? 0);
        $tpy = max(1, (int) config('academic.terms_per_year', 2));

        // ---------------------------------------------------------- الوقت (من يوم القيد)
        $start = $st->study_start_date ?: substr((string) ($st->created_at ?? $st->user_created_at ?? ''), 0, 10);
        $startTs = $start ? strtotime($start) : false;
        $elapsedYears = null;
        $expectedEnd = null;
        $overMax = false;
        if ($startTs) {
            $elapsedYears = max(0, round(((time() - $startTs) / 86400 / 365.25) - ($suspended / $tpy), 2));
            $expectedEnd = date('Y-m-d', strtotime('+' . (int) round((((float) $req['duration_years']) + $suspended / $tpy) * 365.25) . ' days', $startTs));
            $overMax = $status === 'active' && $elapsedYears > (float) $req['max_years'];
        }

        // ---------------------------------------------------------- الدرجات والرسوب والموال
        $gradeRows = DB::table('course_final_grades as g')->join('courses as c', 'c.id', '=', 'g.course_id')
            ->where('g.student_id', $studentId)->where('g.status', 'published')
            ->get(['g.course_id', 'g.is_fail', 'g.deprived', 'g.letter', 'g.percentage', 'c.code', 'c.name_ar', 'c.name_en', 'c.credit_hours']);
        $attemptCounts = Schema::hasTable('course_grade_attempts')
            ? DB::table('course_grade_attempts')->where('student_id', $studentId)->selectRaw('course_id, COUNT(*) as n')->groupBy('course_id')->pluck('n', 'course_id')->all()
            : [];
        $name = fn ($c) => $this->ar($l) ? ($c->name_ar ?: $c->name_en) : ($c->name_en ?: $c->name_ar);
        $failed = [];
        $retaken = [];
        $passedIds = [];
        foreach ($gradeRows as $g) {
            $n = (int) ($attemptCounts[$g->course_id] ?? 0);
            if ($g->is_fail || $g->deprived) {
                $failed[] = ['course_id' => (int) $g->course_id, 'code' => $g->code, 'name' => $name($g), 'credit_hours' => $g->credit_hours !== null ? (int) $g->credit_hours : null,
                    'letter' => $g->letter, 'deprived' => (bool) $g->deprived, 'attempts' => $n + 1];
            } else {
                $passedIds[(int) $g->course_id] = true;
                if ($n > 0) {
                    $retaken[] = ['course_id' => (int) $g->course_id, 'code' => $g->code, 'name' => $name($g), 'attempts' => $n + 1, 'letter' => $g->letter];
                }
            }
        }

        // ---------------------------------------------------------- المواد الإجبارية
        $requiredMissing = [];
        $requiredTotal = 0;
        if (Schema::hasColumn('courses', 'is_required') && $st->university_id) {
            $reqCourses = DB::table('courses')->where('university_id', $st->university_id)->where('status', 'active')->where('is_required', 1)
                ->where(fn ($q) => $q->whereNull('faculty_id')->orWhere('faculty_id', $st->faculty_id ?: 0))
                ->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', $st->department_id ?: 0))
                ->get(['id', 'code', 'name_ar', 'name_en', 'credit_hours', 'academic_year', 'semester']);
            $requiredTotal = $reqCourses->count();
            foreach ($reqCourses as $c) {
                if (!isset($passedIds[(int) $c->id])) {
                    $requiredMissing[] = ['course_id' => (int) $c->id, 'code' => $c->code, 'name' => $name($c), 'credit_hours' => $c->credit_hours !== null ? (int) $c->credit_hours : null,
                        'academic_year' => $c->academic_year !== null ? (int) $c->academic_year : null, 'semester' => $c->semester !== null ? (int) $c->semester : null];
                }
            }
        }

        // ---------------------------------------------------------- الفصل الصيفي
        $summer = ['allowed' => (bool) $req['summer_allowed'], 'max_hours' => (int) $req['max_summer_hours'], 'terms_taken' => 0, 'hours' => 0, 'pending' => 0];
        if (Schema::hasTable('summer_registrations')) {
            $sr = DB::table('summer_registrations as r')->join('courses as c', 'c.id', '=', 'r.course_id')
                ->where('r.student_id', $studentId)->whereIn('r.status', ['approved', 'pending'])
                ->get(['r.term_id', 'r.status', 'c.credit_hours']);
            $appr = $sr->where('status', 'approved');
            $summer['terms_taken'] = $appr->pluck('term_id')->unique()->count();
            $summer['hours'] = (int) $appr->sum('credit_hours');
            $summer['pending'] = $sr->where('status', 'pending')->count();
        }

        // ---------------------------------------------------------- الموقف الأكاديمي (جيد / إنذار / خطر فصل)
        $streak = 0;
        foreach (array_reverse($terms) as $t) {
            if (($t['cumulative_gpa'] ?? null) !== null && (float) $t['cumulative_gpa'] < (float) $req['probation_cgpa']) {
                $streak++;
            } else {
                break;
            }
        }
        $standing = null;
        if ($cgpa !== null) {
            $standing = (float) $cgpa >= (float) $req['probation_cgpa'] ? 'good' : ($streak >= (int) $req['max_probation_terms'] ? 'dismissal_risk' : 'probation');
        }

        // ---------------------------------------------------------- المستحقات المالية
        $feesDue = 0.0;
        if (Schema::hasTable('student_fees')) {
            $feesDue = round((float) DB::table('student_fees')->where('student_id', $studentId)->where('status', '!=', 'waived')
                ->where(fn ($q) => $q->whereNull('due_on')->orWhere('due_on', '<=', date('Y-m-d')))
                ->selectRaw('COALESCE(SUM(amount - paid_amount), 0) as due')->value('due'), 2);
            $feesDue = max(0.0, $feesDue);
        }

        // ---------------------------------------------------------- المستوى والتوقع
        $perYear = $req['duration_years'] > 0 ? $minHours / (float) $req['duration_years'] : $minHours;
        $level = $perYear > 0 ? (int) min(ceil((float) $req['duration_years']), floor($earned / $perYear) + 1) : null;
        $remaining = max(0, $minHours - $earned);
        $completedTerms = count($terms);
        $avgPerTerm = $completedTerms > 0 && $earned > 0 ? $earned / $completedTerms : ($minHours / max(1, (float) $req['duration_years'] * $tpy));
        $termsLeft = $remaining > 0 && $avgPerTerm > 0 ? (int) ceil($remaining / $avgPerTerm) : 0;
        $inProgress = $tr['in_progress'] ?? [];
        $honors = null;
        if ($cgpa !== null) {
            $honors = (float) $cgpa >= (float) $req['high_honors_cgpa'] ? 'high_honors' : ((float) $cgpa >= (float) $req['honors_cgpa'] ? 'honors' : null);
        }

        // ---------------------------------------------------------- الشروط
        $checks = [];
        $add = function (string $key, bool $met, array $label, array $detail = [], bool $blocking = true) use (&$checks) {
            $checks[] = ['key' => $key, 'met' => $met, 'label' => $label, 'detail' => $detail, 'blocking' => $blocking];
        };
        $add('academic_status', $status === 'active' || $status === 'graduated',
            $this->lbl('قيد الطالب سارٍ (غير موقوف/منسحب/مفصول)', 'Enrolment is in good standing (not suspended / withdrawn / dismissed)'), ['status' => $status]);
        $add('total_hours', $earned >= $minHours,
            $this->lbl("إنجاز الساعات المعتمدة المطلوبة ({$minHours} ساعة)", "Completed the required credit hours ({$minHours})"), ['earned' => $earned, 'required' => $minHours, 'remaining' => $remaining]);
        $add('cgpa', $cgpa !== null && (float) $cgpa >= (float) $req['min_cgpa'],
            $this->lbl('المعدل التراكمي لا يقل عن ' . $req['min_cgpa'], 'Cumulative GPA is at least ' . $req['min_cgpa']), ['cgpa' => $cgpa, 'required' => (float) $req['min_cgpa']]);
        if ($req['require_no_failed_courses']) {
            $add('no_failed_courses', count($failed) === 0,
                $this->lbl('لا توجد مواد رسوب/حرمان (تجب إعادتها والنجاح فيها)', 'No outstanding failed / deprived courses'), ['count' => count($failed)]);
        }
        if ($req['require_required_courses']) {
            $add('required_courses', count($requiredMissing) === 0,
                $this->lbl('كل المواد الإجبارية ناجح فيها', 'All required courses are passed'), ['missing' => count($requiredMissing), 'total' => $requiredTotal]);
        }
        $add('no_in_progress', count($inProgress) === 0,
            $this->lbl('لا توجد مواد قيد الدراسة دون نتيجة منشورة', 'No courses still in progress without a published result'), ['count' => count($inProgress)]);
        $add('within_max_duration', !$overMax,
            $this->lbl('ضمن الحد الأقصى لمدة الدراسة (' . $req['max_years'] . ' سنة)', 'Within the maximum study duration (' . $req['max_years'] . ' years)'), ['elapsed_years' => $elapsedYears, 'max_years' => (float) $req['max_years']]);
        if ($req['require_fees_cleared']) {
            $add('fees_cleared', $feesDue <= 0.004,
                $this->lbl('لا توجد مستحقات مالية متأخرة', 'No overdue financial dues'), ['due' => $feesDue]);
        }

        return [
            'student' => [
                'id' => (int) $st->id, 'full_name' => $st->full_name, 'student_number' => $st->student_number,
                'faculty_id' => $st->faculty_id ? (int) $st->faculty_id : null, 'department_id' => $st->department_id ? (int) $st->department_id : null,
                'university_id' => $st->university_id ? (int) $st->university_id : null,
                'academic_status' => $status, 'account_status' => $st->account_status,
            ],
            'requirements' => $req,
            'timeline' => [
                'start_date' => $start ?: null, 'duration_years' => (float) $req['duration_years'], 'max_years' => (float) $req['max_years'],
                'elapsed_years' => $elapsedYears, 'suspended_terms' => $suspended, 'expected_graduation_date' => $expectedEnd,
                'recorded_expected_graduation_date' => $st->expected_graduation_date, 'over_max_duration' => $overMax,
                'completed_terms' => $completedTerms, 'projected_terms_left' => $termsLeft,
            ],
            'academic' => [
                'cgpa' => $cgpa, 'attempted_hours' => $attempted, 'earned_hours' => $earned, 'required_hours' => $minHours, 'remaining_hours' => $remaining,
                'progress_pct' => $minHours > 0 ? min(100, round($earned * 100 / $minHours, 1)) : null,
                'level' => $level, 'standing' => $standing, 'probation_streak' => $streak, 'honors' => $honors,
            ],
            'terms' => $terms,
            'failed_courses' => $failed,
            'retaken_courses' => $retaken,
            'required_missing' => $requiredMissing,
            'in_progress' => $inProgress,
            'summer' => $summer,
            'fees_due' => $feesDue,
            'checks' => $checks,
            'all_met' => count(array_filter($checks, fn ($c) => $c['blocking'] && !$c['met'])) === 0,
        ];
    }

    // ================================================================== sync (نتايج ← students)

    /** يكتب خلاصة التقدّم في students. بيتنادى بعد النشر/إلغاء النشر، ومبيكسّرش العملية الأصلية لو فشل. */
    public function sync(int $studentId): void
    {
        try {
            $p = $this->progress($studentId, 'en');
            if (!$p) {
                return;
            }
            $a = $p['academic'];
            $old = DB::table('students')->where('id', $studentId)->first(['academic_standing', 'academic_status', 'expected_graduation_date']);
            $upd = [
                'gpa' => $a['cgpa'], 'earned_hours' => $a['earned_hours'], 'attempted_hours' => $a['attempted_hours'],
                'academic_standing' => $a['standing'], 'academic_synced_at' => now(), 'updated_at' => now(),
            ];
            if (config('academic.sync_level', true) && ($old->academic_status ?? 'active') === 'active' && $a['level'] !== null && $a['earned_hours'] > 0) {
                $upd['academic_year'] = $a['level'];
            }
            if (empty($old->expected_graduation_date) && !empty($p['timeline']['expected_graduation_date'])) {
                $upd['expected_graduation_date'] = $p['timeline']['expected_graduation_date'];
            }
            DB::table('students')->where('id', $studentId)->update($upd);
            if ($a['standing'] !== null && ($old->academic_standing ?? null) !== $a['standing']) {
                $this->log($studentId, 'standing', null, null, null, 'standing: ' . ($old->academic_standing ?? '—') . ' → ' . $a['standing'] . ' (CGPA ' . $a['cgpa'] . ')', null);
            }
        } catch (\Throwable $e) {
            Log::warning('academic sync failed', ['student_id' => $studentId, 'error' => $e->getMessage()]);
        }
    }

    /** @param iterable<int|string> $studentIds */
    public function syncMany(iterable $studentIds): void
    {
        foreach ($studentIds as $sid) {
            $this->sync((int) $sid);
        }
    }

    // ================================================================== حالة القيد

    private function log(int $studentId, string $event, ?string $from, ?string $to, ?string $term, ?string $reason, ?int $userId): void
    {
        if (!Schema::hasTable('student_status_log')) {
            return;
        }
        DB::table('student_status_log')->insert([
            'student_id' => $studentId, 'event' => $event, 'from_status' => $from, 'to_status' => $to,
            'term_label' => $term, 'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null, 'by_user_id' => $userId, 'created_at' => now(),
        ]);
    }

    /**
     * تغيير حالة قيد الطالب: active ⇄ suspended | withdrawn | dismissed. التخرج بيتحدّد من GraduationService بس.
     * إيقاف القيد بيتحسب فصول (terms) ما بتتحسبش من مدة الدراسة.
     * @return array{success:bool,message?:string,code?:int,data?:array}
     */
    public function setStatus(int $studentId, string $to, ?string $reason, ?int $userId, int $terms = 1, string $l = 'ar'): array
    {
        if (!in_array($to, ['active', 'suspended', 'withdrawn', 'dismissed'], true)) {
            return ['success' => false, 'message' => $this->ar($l) ? 'حالة غير صالحة.' : 'Invalid status.', 'code' => 422];
        }
        $st = DB::table('students')->where('id', $studentId)->first(['id', 'academic_status', 'suspended_terms']);
        if (!$st) {
            return ['success' => false, 'message' => $this->ar($l) ? 'الطالب غير موجود.' : 'Student not found.', 'code' => 404];
        }
        $from = $st->academic_status ?: 'active';
        if ($from === 'graduated') {
            return ['success' => false, 'message' => $this->ar($l) ? 'الطالب متخرّج — الغِ التخرج الأول.' : 'The student has graduated — revoke graduation first.', 'code' => 409];
        }
        if ($from === $to) {
            return ['success' => false, 'message' => $this->ar($l) ? 'الطالب في هذه الحالة بالفعل.' : 'The student is already in this status.', 'code' => 409];
        }
        $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
        if ($to !== 'active' && !$reason) {
            return ['success' => false, 'message' => $this->ar($l) ? 'اكتب السبب.' : 'A reason is required.', 'code' => 422];
        }
        $upd = ['academic_status' => $to, 'updated_at' => now()];
        $event = $to === 'active' ? ($from === 'suspended' ? 'resumed' : 'readmitted') : $to;
        if ($from === 'suspended' && $to === 'active') {
            $upd['suspended_terms'] = min(20, (int) $st->suspended_terms + max(0, min(8, $terms)));
        }
        DB::table('students')->where('id', $studentId)->update($upd);
        $this->log($studentId, $event, $from, $to, ScheduleRegistrationService::currentTerm(), $reason, $userId);

        return ['success' => true, 'data' => ['academic_status' => $to, 'suspended_terms' => $upd['suspended_terms'] ?? (int) $st->suspended_terms]];
    }

    /** يتنادى من GraduationService عند الاعتماد/الإلغاء. */
    public function markGraduated(int $studentId, bool $graduated, ?int $userId, ?string $reason = null): void
    {
        $st = DB::table('students')->where('id', $studentId)->first(['academic_status']);
        if (!$st) {
            return;
        }
        $from = $st->academic_status ?: 'active';
        $to = $graduated ? 'graduated' : 'active';
        if ($from === $to) {
            return;
        }
        DB::table('students')->where('id', $studentId)->update(['academic_status' => $to, 'updated_at' => now()]);
        $this->log($studentId, $graduated ? 'graduated' : 'readmitted', $from, $to, null, $reason, $userId);
    }

    /** سجل أحداث دورة الطالب (الأحدث أولًا). */
    public function timeline(int $studentId, int $limit = 100): array
    {
        if (!Schema::hasTable('student_status_log')) {
            return [];
        }
        return DB::table('student_status_log as g')->leftJoin('users as u', 'u.id', '=', 'g.by_user_id')
            ->where('g.student_id', $studentId)->orderByDesc('g.id')->limit(max(1, min(300, $limit)))
            ->get(['g.id', 'g.event', 'g.from_status', 'g.to_status', 'g.term_label', 'g.reason', 'g.created_at', 'u.full_name as actor'])
            ->map(fn ($r) => (array) $r)->all();
    }

    /** هل الطالب مسموح له يسجّل مواد دلوقتي (قيد ساري)؟ @return array{allowed:bool,message:?string} */
    public function canRegister(int $studentId, string $l = 'ar'): array
    {
        $s = DB::table('students')->where('id', $studentId)->value('academic_status') ?: 'active';
        if ($s === 'active') {
            return ['allowed' => true, 'message' => null];
        }
        $msg = [
            'suspended' => ['قيدك موقوف — لا يمكن التسجيل. راجع شؤون الطلاب.', 'Your enrolment is suspended — registration is blocked. Contact student affairs.'],
            'withdrawn' => ['أنت منسحب من الجامعة — لا يمكن التسجيل.', 'You have withdrawn — registration is blocked.'],
            'dismissed' => ['تم فصلك أكاديميًا — لا يمكن التسجيل.', 'You have been academically dismissed — registration is blocked.'],
            'graduated' => ['أنت متخرّج — لا يمكن التسجيل.', 'You have graduated — registration is closed.'],
        ][$s] ?? ['القيد غير ساري.', 'Enrolment is not active.'];
        return ['allowed' => false, 'message' => $this->ar($l) ? $msg[0] : $msg[1]];
    }

    // ================================================================== أرشيف المحاولات (موال)

    /**
     * عند إلغاء نشر نتيجة فيها رسوب/حرمان، نحفظ المحاولة الفاشلة في course_grade_attempts قبل ما إعادة الحساب (موال) تبدّلها.
     * بدون تكرار: لو آخر محاولة محفوظة بنفس النتيجة منضيفش تاني.
     */
    public function archiveAttempt(object $oldGrade): void
    {
        if (!Schema::hasTable('course_grade_attempts') || ($oldGrade->status ?? null) !== 'published' || (!$oldGrade->is_fail && !$oldGrade->deprived)) {
            return;
        }
        $last = DB::table('course_grade_attempts')->where('course_id', $oldGrade->course_id)->where('student_id', $oldGrade->student_id)->orderByDesc('id')->first();
        if ($last && (float) $last->percentage === (float) $oldGrade->percentage && (string) $last->letter === (string) $oldGrade->letter) {
            return;
        }
        $n = (int) DB::table('course_grade_attempts')->where('course_id', $oldGrade->course_id)->where('student_id', $oldGrade->student_id)->count();
        DB::table('course_grade_attempts')->insert([
            'course_id' => $oldGrade->course_id, 'student_id' => $oldGrade->student_id, 'attempt_no' => $n + 1,
            'percentage' => $oldGrade->percentage, 'letter' => $oldGrade->letter, 'grade_points' => $oldGrade->grade_points,
            'is_fail' => $oldGrade->is_fail ? 1 : 0, 'deprived' => $oldGrade->deprived ? 1 : 0,
            'published_at' => $oldGrade->published_at, 'archived_at' => now(),
        ]);
    }
}
