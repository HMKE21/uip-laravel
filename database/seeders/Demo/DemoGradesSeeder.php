<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الجزء 2-د: التكليفات والدرجات
 *  (أ) الفصل الحالي: تسليمات التكليفين (في الميعاد/متأخر/بتمديد) + تصحيح الدكتور + درجات الميدتيرم (course_grade_component_scores)
 *  (ب) السجل الأكاديمي: درجات نهائية "منشورة" (course_final_grades) لكل المواد اللي الطالب خلّصها
 *      - الخريجين والجاهزين للتخرج: كل مواد الكلية، كلها نجاح
 *      - الطلاب بيدرسوا: مواد الفرق اللي عدّوها، مع رسوب يطابق الساعات المكتسبة في سجل الطالب
 *      - رسوب بالحرمان (DN) + محاولات سابقة (course_grade_attempts) + إعادة في الفصل الصيفي (summer_registrations)
 *      - بعدها بيتحدّث GPA والساعات المكتسبة والموقف الأكاديمي للطالب وسجل التخرج عشان كله يتطابق
 *
 * لازم يشتغل بعد DemoCoursesSeeder و DemoRegistrationSeeder (والأفضل بعد DemoAttendanceSeeder).
 */
class DemoGradesSeeder extends Seeder
{
    private const DEFAULT_BANDS = [
        ['A+', 97, 4.0, false], ['A', 93, 4.0, false], ['A-', 89, 3.7, false], ['B+', 84, 3.3, false], ['B', 80, 3.0, false], ['B-', 76, 2.7, false],
        ['C+', 73, 2.3, false], ['C', 70, 2.0, false], ['C-', 67, 1.7, false], ['D+', 64, 1.3, false], ['D', 60, 1.0, false], ['F', 0, 0.0, true],
    ];
    private const FEEDBACK = ['عمل جيد، استمر على نفس المستوى.', 'يلزم الاهتمام أكثر بتوثيق الخطوات.', 'حل ممتاز ومنظم.', 'ينقص الحل بعض التفاصيل المهمة.', 'أداء متميز، أحسنت.', 'راجع المحاضرة الثالثة وأعد المحاولة في المرة القادمة.'];

    private int $uniId = 0;
    private int $uniUserId = 0;
    /** @var array<int,array{0:string,1:float,2:float,3:bool}> */
    private array $bands = [];
    private string $depLetter = 'DN';

    public function run(): void
    {
        DemoKit::seed(20261215);
        DemoKit::flush();
        $this->command?->info('▶ Demo Grades: التكليفات والتسليمات والدرجات والسجل الأكاديمي');

        $uni = DB::table('users')->where('email', DemoCatalog::UNIVERSITY_EMAIL)->first();
        if (!$uni) {
            $this->command?->error('حساب الجامعة غير موجود — شغّل DemoCoreSeeder الأول.');

            return;
        }
        $this->uniUserId = (int) $uni->id;
        $this->uniId = (int) DB::table('universities')->where('user_id', $uni->id)->value('id');
        $this->loadBands();

        if (!DB::table('courses')->where('university_id', $this->uniId)->where('code', 'CS1101')->exists()) {
            $this->command?->error('المواد مش موجودة — شغّل DemoCoursesSeeder الأول.');

            return;
        }
        if (DB::table('course_final_grades')->whereIn('course_id', DB::table('courses')->where('university_id', $this->uniId)->select('id'))->exists()) {
            $this->command?->warn('الدرجات الوهمية موجودة بالفعل — تم التخطي.');

            return;
        }

        $facs = [];
        foreach (DemoCatalog::faculties() as $key => $f) {
            $row = DB::table('faculties')->where('university_id', $this->uniId)->where('code', $f['code'])->first(['id', 'user_id']);
            if ($row) {
                $facs[(int) $row->id] = $f + ['id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'key' => $key];
            }
        }

        $mu = $this->abilityMap();
        DB::transaction(function () use ($facs, $mu) {
            $this->seedCurrentTerm($facs, $mu);
            $this->seedHistory($facs, $mu);
        });

        $this->command?->info('✔ تم: الدرجات والسجل الأكاديمي.');
    }

    private function loadBands(): void
    {
        $cfg = (array) config('grading.bands', []);
        if ($cfg) {
            foreach ($cfg as $b) {
                $this->bands[] = [(string) $b['letter'], (float) $b['min_percent'], (float) $b['points'], (bool) $b['is_fail']];
            }
        } else {
            foreach (self::DEFAULT_BANDS as $b) {
                $this->bands[] = [$b[0], (float) $b[1], (float) $b[2], $b[3]];
            }
        }
        usort($this->bands, fn ($a, $b) => $b[1] <=> $a[1]);
        $this->depLetter = (string) config('grading.deprivation_letter', 'DN');
    }

    /** @return array{0:string,1:float,2:bool} [letter, points, is_fail] */
    private function band(float $pct): array
    {
        foreach ($this->bands as $b) {
            if ($pct + 0.00001 >= $b[1]) {
                return [$b[0], $b[2], $b[3]];
            }
        }
        $last = end($this->bands);

        return [$last[0], $last[2], true];
    }

    /** متوسط نسبة الطالب (من GPA المخزّن) — الطالب بدون GPA (سنة أولى) ياخد قيمة عشوائية ثابتة. @return array<int,float> */
    private function abilityMap(): array
    {
        $out = [];
        foreach (DB::table('students')->where('university_id', $this->uniId)->get(['id', 'gpa']) as $s) {
            $out[(int) $s->id] = $s->gpa !== null ? max(58.0, min(96.0, 52 + (float) $s->gpa * 10.5)) : mt_rand(680, 920) / 10;
        }

        return $out;
    }

    private function noise(float $range): float
    {
        return (mt_rand(-1000, 1000) + mt_rand(-1000, 1000)) / 2000 * $range;
    }

    private function clamp(float $v, float $lo = 0.0, float $hi = 100.0): float
    {
        return max($lo, min($hi, $v));
    }

    // ═════════════════════════ (أ) الفصل الحالي ═════════════════════════

    private function seedCurrentTerm(array $facs, array $mu): void
    {
        $now = DemoKit::now();
        $subId = DemoKit::nextId('assignment_submissions');
        $stats = ['sub' => 0, 'graded' => 0, 'mid' => 0];
        $today = Carbon::create(2026, 12, 10, 18, 0);

        foreach (DB::table('courses')->whereIn('faculty_id', array_keys($facs))->where('semester', 1)->orderBy('id')->get(['id', 'faculty_id']) as $course) {
            $students = DB::table('course_enrollments')->where('course_id', $course->id)->pluck('student_id')->map(fn ($v) => (int) $v)->all();
            if (!$students) {
                continue;
            }
            $doctor = DB::table('course_sessions as cs')->join('academic_staff as st', 'st.id', '=', 'cs.academic_staff_id')
                ->where('cs.course_id', $course->id)->where('cs.kind', 'lecture')->value('st.user_id');
            $doctor = $doctor ? (int) $doctor : $this->uniUserId;
            $assignments = DB::table('course_assignments')->where('course_id', $course->id)->orderBy('id')->get();
            $comps = DB::table('course_grade_components')->where('course_id', $course->id)->get();
            $mid = $comps->firstWhere('category', 'midterm');

            $subs = $vers = $audits = $exts = $scores = [];
            foreach ($assignments as $ai => $a) {
                $due = Carbon::parse($a->due_at);
                if ($due->gt($today)) {
                    continue;
                }
                foreach ($students as $sid) {
                    if (mt_rand(1, 100) > ($ai === 0 ? 95 : 91)) {
                        continue;     // ما سلّمش
                    }
                    $effDue = $due->copy();
                    if (mt_rand(1, 100) <= 2) {
                        $effDue = $due->copy()->addDays(3);
                        $exts[] = ['assignment_id' => $a->id, 'student_id' => $sid, 'due_at' => $effDue->format('Y-m-d H:i:s'), 'reason' => DemoKit::pick(['ظرف صحي', 'ظروف عائلية طارئة', 'تعارض مع التدريب العملي']),
                            'granted_by_user_id' => $doctor, 'created_at' => $due->copy()->subDays(1)->format('Y-m-d H:i:s'), 'updated_at' => $now];
                    }
                    $late = mt_rand(1, 100) <= 10;
                    $submittedAt = $late ? $effDue->copy()->addMinutes(mt_rand(30, 4300)) : $effDue->copy()->subMinutes(mt_rand(20, 7200));
                    $lateMin = $late ? max(1, (int) $effDue->diffInMinutes($submittedAt)) : 0;
                    $penalty = $late ? min(30, 10 * (int) ceil($lateMin / 1440)) : 0;
                    $attempts = mt_rand(1, 100) <= 14 ? 2 : 1;
                    $graded = $ai === 0 || mt_rand(1, 100) <= 85;
                    $raw = round($this->clamp(($mu[$sid] ?? 75) + $this->noise(14)), 2);
                    $hash = sha1($a->id . '-' . $sid . '-' . $attempts);
                    $gradedAt = $due->copy()->addDays(mt_rand(2, 6))->setTime(mt_rand(10, 21), mt_rand(0, 59));
                    if ($gradedAt->gt($today)) {
                        $gradedAt = $today->copy()->subHours(mt_rand(2, 30));
                    }
                    $subs[] = [
                        'id' => $subId, 'assignment_id' => $a->id, 'course_id' => $course->id, 'student_id' => $sid,
                        'body' => 'تم حل التكليف وتسليمه، وفيما يلي ملخص الحل المطلوب والخطوات المتبعة للوصول للنتيجة.',
                        'file_path' => null, 'file_name' => null, 'file_mime' => null, 'file_size' => null,
                        'submitted_at' => $submittedAt->format('Y-m-d H:i:s'), 'is_late' => $late ? 1 : 0, 'attempts' => $attempts,
                        'status' => $graded ? 'graded' : 'submitted', 'raw_score' => $graded ? $raw : null,
                        'score' => $graded ? round($raw * (1 - $penalty / 100), 2) : null, 'penalty_percent' => $graded ? $penalty : 0,
                        'late_minutes' => $lateMin, 'content_hash' => $hash, 'feedback' => $graded && DemoKit::chance(35) ? DemoKit::pick(self::FEEDBACK) : null,
                        'graded_by_user_id' => $graded ? $doctor : null, 'graded_at' => $graded ? $gradedAt->format('Y-m-d H:i:s') : null,
                        'created_at' => $submittedAt->format('Y-m-d H:i:s'), 'updated_at' => $now,
                    ];
                    for ($t = 1; $t <= $attempts; $t++) {
                        $vAt = $t === $attempts ? $submittedAt : $submittedAt->copy()->subHours(mt_rand(2, 30));
                        $vers[] = ['submission_id' => $subId, 'assignment_id' => $a->id, 'student_id' => $sid, 'attempt' => $t, 'body' => 'نسخة رقم ' . $t . ' من الحل.',
                            'submitted_at' => $vAt->format('Y-m-d H:i:s'), 'is_late' => $late && $t === $attempts ? 1 : 0, 'late_minutes' => $t === $attempts ? $lateMin : 0,
                            'content_hash' => sha1($hash . $t), 'created_at' => $vAt->format('Y-m-d H:i:s')];
                    }
                    if (mt_rand(1, 100) <= 4) {
                        $audits[] = ['course_id' => $course->id, 'assignment_id' => $a->id, 'student_id' => $sid, 'actor_user_id' => $graded ? $doctor : null,
                            'actor_role' => $graded ? 'academic_staff' : 'student', 'action' => $graded ? 'grade' : 'submit',
                            'meta' => json_encode(['demo' => true], JSON_UNESCAPED_UNICODE), 'ip' => '10.30.' . mt_rand(0, 40) . '.' . mt_rand(2, 250),
                            'created_at' => ($graded ? $gradedAt : $submittedAt)->format('Y-m-d H:i:s')];
                    }
                    $subId++;
                    $stats['sub']++;
                    $stats['graded'] += $graded ? 1 : 0;
                }
            }

            // درجات الميدتيرم (الامتحان النهائي لسه ما اتعقدش)
            if ($mid) {
                $max = (float) ($mid->max_score ?: $mid->weight);
                foreach ($students as $sid) {
                    $absent = mt_rand(1, 100) <= 2;
                    $scores[] = ['component_id' => $mid->id, 'student_id' => $sid, 'score' => $absent ? null : round($max * $this->clamp(($mu[$sid] ?? 75) + $this->noise(16)) / 100, 2),
                        'entered_by_user_id' => $doctor, 'created_at' => '2026-11-30 12:00:00', 'updated_at' => '2026-11-30 12:00:00'];
                    $stats['mid']++;
                }
            }

            DemoKit::insertMany('assignment_submissions', $subs);
            DemoKit::insertMany('assignment_submission_versions', $vers);
            DemoKit::insertMany('assignment_audit_logs', $audits);
            DemoKit::insertMany('assignment_extensions', $exts);
            DemoKit::insertMany('course_grade_component_scores', $scores);
        }
        $this->command?->line(sprintf('  • تسليمات: %d (متصحح: %d) | درجات ميدتيرم: %d', $stats['sub'], $stats['graded'], $stats['mid']));
    }

    // ═════════════════════════ (ب) السجل الأكاديمي ═════════════════════════

    private function seedHistory(array $facs, array $mu): void
    {
        $now = DemoKit::now();
        $finalRows = $attemptRows = $summerRows = [];
        $stats = ['grades' => 0, 'fails' => 0, 'dn' => 0, 'attempts' => 0, 'summer' => 0, 'students' => 0];

        // مواد كل كلية + مكوّناتها
        $byFac = [];
        foreach (DB::table('courses')->whereIn('faculty_id', array_keys($facs))->orderBy('academic_year')->orderBy('semester')->orderBy('id')
            ->get(['id', 'faculty_id', 'academic_year', 'semester', 'credit_hours']) as $c) {
            $byFac[(int) $c->faculty_id][] = ['id' => (int) $c->id, 'year' => (int) $c->academic_year, 'sem' => (int) $c->semester, 'hours' => (int) ($c->credit_hours ?: 3)];
        }
        $comps = [];
        foreach (DB::table('course_grade_components')->orderBy('course_id')->orderBy('sort')->get() as $k) {
            $comps[(int) $k->course_id][] = $k;
        }
        // الصيفي 2026: المواد المطروحة
        $summerTerm = DB::table('summer_terms')->where('university_id', $this->uniId)->where('name', 'الفصل الصيفي 2026')->value('id');
        $offered = $summerTerm ? array_flip(DB::table('summer_offerings')->where('term_id', $summerTerm)->pluck('course_id')->map(fn ($v) => (int) $v)->all()) : [];

        $students = DB::table('students')->where('university_id', $this->uniId)->whereIn('faculty_id', array_keys($facs))->orderBy('id')
            ->get(['id', 'faculty_id', 'academic_status', 'academic_year', 'earned_hours', 'study_start_date']);

        foreach ($students as $st) {
            $f = $facs[(int) $st->faculty_id];
            $all = $byFac[(int) $st->faculty_id] ?? [];
            $isDone = $st->academic_status === 'graduated' || ((int) $st->earned_hours >= (int) $f['hours'] && $st->academic_status === 'active');
            $completed = $isDone ? $all : array_values(array_filter($all, fn ($c) => $c['year'] < (int) $st->academic_year));
            if (!$completed) {
                continue;
            }
            $sid = (int) $st->id;
            $m = $mu[$sid] ?? 75.0;
            $startY = (int) Carbon::parse($st->study_start_date ?: '2024-09-20')->format('Y');

            // الرسوب: يطابق الساعات المكتسبة المخزّنة في سجل الطالب
            $failIdx = [];
            if (!$isDone) {
                $needFail = max(0, (int) round((count($completed) * 3 - (int) $st->earned_hours) / 3));
                if ($st->academic_status === 'dismissed') {
                    $needFail = max($needFail, 3);
                }
                $needFail = min($needFail, max(0, count($completed) - 1));
                $idx = array_keys($completed);
                for ($i = count($idx) - 1; $i > 0; $i--) {
                    $j = mt_rand(0, $i);
                    [$idx[$i], $idx[$j]] = [$idx[$j], $idx[$i]];
                }
                $failIdx = array_flip(array_slice($idx, 0, $needFail));
            }

            $results = [];
            foreach ($completed as $i => $c) {
                $failed = isset($failIdx[$i]);
                $dn = false;
                $retake = false;
                $firstAttempt = null;
                if ($failed) {
                    $dn = DemoKit::chance(15);
                    $pct = $dn ? mt_rand(2500, 5000) / 100 : mt_rand(3500, 5920) / 100;
                    if (isset($offered[$c['id']]) && DemoKit::chance(45)) {
                        $retake = true;     // أعاد المادة في الصيفي ونجح
                        $firstAttempt = ['pct' => $pct, 'dn' => $dn];
                        $pct = mt_rand(6000, 7600) / 100;
                        $failed = false;
                        $dn = false;
                    }
                } else {
                    $pct = round($this->clamp($m + $this->noise(12), 60, 100), 2);
                    if ($isDone && DemoKit::chance(4) && !$retake) {      // محاولة أولى فاشلة ثم نجاح (محاولة تانية)
                        $firstAttempt = ['pct' => mt_rand(3500, 5900) / 100, 'dn' => false];
                    }
                }
                $results[] = ['c' => $c, 'pct' => $pct, 'fail' => $failed, 'dn' => $dn, 'retake' => $retake, 'first' => $firstAttempt];
            }

            // الخريج/الجاهز لازم GPA >= 2.0 (نرفع شوية لو طلع أقل)
            if ($isDone) {
                for ($pass = 0; $pass < 3; $pass++) {
                    if ($this->gpaOf($results) >= 2.05) {
                        break;
                    }
                    foreach ($results as &$r) {
                        $r['pct'] = round(min(100, $r['pct'] + 6), 2);
                    }
                    unset($r);
                }
            }

            foreach ($results as $r) {
                $c = $r['c'];
                $pct = $r['pct'];
                [$letter, $gp, $isFail] = $r['fail'] ? ($r['dn'] ? [$this->depLetter, 0.0, true] : $this->band($pct)) : $this->band($pct);
                if ($r['fail'] && !$isFail) {
                    [$letter, $gp, $isFail] = $this->band(59.0);
                }
                $sem = $c['sem'];
                $pubYear = $startY + $c['year'];
                $pubAt = $sem === 1 ? Carbon::create($pubYear, 1, mt_rand(15, 25), 12, 0) : Carbon::create($pubYear, 6, mt_rand(5, 15), 12, 0);
                if ($r['retake']) {
                    $pubAt = Carbon::create(2026, 8, mt_rand(10, 20), 12, 0);
                }
                [$parts, $total] = $this->breakdown($comps[$c['id']] ?? [], $pct);
                $finalRows[] = [
                    'course_id' => $c['id'], 'student_id' => $sid, 'points_earned' => $total, 'points_total' => 100, 'percentage' => round($pct, 2),
                    'letter' => $letter, 'grade_points' => $gp, 'is_fail' => $isFail ? 1 : 0, 'deprived' => $r['dn'] ? 1 : 0, 'overridden' => 0,
                    'override_reason' => null, 'status' => 'published', 'breakdown' => json_encode($parts, JSON_UNESCAPED_UNICODE),
                    'calculated_at' => $pubAt->copy()->subDays(2)->format('Y-m-d H:i:s'), 'published_at' => $pubAt->format('Y-m-d H:i:s'),
                    'published_by_user_id' => $f['user_id'], 'created_at' => $pubAt->format('Y-m-d H:i:s'), 'updated_at' => $pubAt->format('Y-m-d H:i:s'),
                ];
                $stats['grades']++;
                $stats['fails'] += $isFail ? 1 : 0;
                $stats['dn'] += $r['dn'] ? 1 : 0;

                if ($r['first']) {
                    [$l1, $g1, $f1] = $r['first']['dn'] ? [$this->depLetter, 0.0, true] : $this->band($r['first']['pct']);
                    $attemptRows[] = ['course_id' => $c['id'], 'student_id' => $sid, 'attempt_no' => 1, 'percentage' => round($r['first']['pct'], 2), 'letter' => $l1,
                        'grade_points' => $g1, 'is_fail' => 1, 'deprived' => $r['first']['dn'] ? 1 : 0,
                        'published_at' => Carbon::create($pubYear - ($r['retake'] ? 0 : 1) , $sem === 1 ? 1 : 6, 15, 12, 0)->format('Y-m-d H:i:s'),
                        'archived_at' => $pubAt->format('Y-m-d H:i:s'), 'created_at' => $pubAt->format('Y-m-d H:i:s'), 'updated_at' => $pubAt->format('Y-m-d H:i:s')];
                    $stats['attempts']++;
                    if ($r['retake'] && $summerTerm) {
                        $summerRows[] = ['term_id' => $summerTerm, 'course_id' => $c['id'], 'student_id' => $sid, 'status' => 'approved',
                            'message' => 'أرغب في إعادة المادة بالفصل الصيفي لاستكمال الساعات المطلوبة.', 'decision_note' => 'تمت الموافقة.',
                            'decided_by_user_id' => $f['user_id'], 'decided_by_role' => 'faculty', 'decided_at' => '2026-06-05 12:00:00',
                            'created_at' => '2026-06-02 10:00:00', 'updated_at' => '2026-06-05 12:00:00'];
                        $stats['summer']++;
                    }
                }
            }

            // تحديث سجل الطالب عشان يطابق الدرجات
            $gpa = $this->gpaOf($results);
            $passed = count(array_filter($results, fn ($r) => !$r['fail']));
            $this->studentUpdates[$sid] = [
                'gpa' => round($gpa, 2), 'earned_hours' => $passed * 3,
                'attempted_hours' => (count($results) + count(array_filter($results, fn ($r) => $r['first']))) * 3,
                'academic_standing' => $gpa < 1.5 ? 'dismissal_risk' : ($gpa < 2.0 ? 'probation' : 'good'),
            ];
            $stats['students']++;

            if (count($finalRows) >= 1500) {
                $this->flush($finalRows, $attemptRows, $summerRows);
            }
        }
        $this->flush($finalRows, $attemptRows, $summerRows);
        $this->applyStudentUpdates();

        $this->command?->line(sprintf('  • طلاب بسجل أكاديمي: %d | درجات منشورة: %d (رسوب: %d، حرمان: %d) | محاولات سابقة: %d | إعادة صيفي: %d',
            $stats['students'], $stats['grades'], $stats['fails'], $stats['dn'], $stats['attempts'], $stats['summer']));
    }

    /** @var array<int,array<string,mixed>> */
    private array $studentUpdates = [];

    private function flush(array &$final, array &$attempts, array &$summer): void
    {
        DemoKit::insertMany('course_final_grades', $final);
        DemoKit::insertMany('course_grade_attempts', $attempts);
        DemoKit::insertMany('summer_registrations', $summer);
        $final = $attempts = $summer = [];
    }

    private function gpaOf(array $results): float
    {
        if (!$results) {
            return 0.0;
        }
        $sum = 0.0;
        foreach ($results as $r) {
            [$l, $gp] = $r['fail'] ? ($r['dn'] ? [$this->depLetter, 0.0] : $this->band(min(59.0, $r['pct']))) : $this->band($r['pct']);
            $sum += $r['fail'] ? 0.0 : $gp;
        }

        return $sum / count($results);
    }

    /** يوزّع النسبة النهائية على مكوّنات المادة (نفس شكل breakdown اللي بيطلّعه نظام الدرجات). @return array{0:array<int,array<string,mixed>>,1:float} */
    private function breakdown(array $comps, float $pct): array
    {
        if (!$comps) {
            return [[], round($pct, 2)];
        }
        $raw = [];
        $sumW = 0.0;
        $acc = 0.0;
        foreach ($comps as $k) {
            $w = (float) $k->weight;
            $pp = $this->clamp($pct + $this->noise(8));
            $raw[] = [$k, $w, $pp];
            $sumW += $w;
            $acc += $w * $pp / 100;
        }
        $scale = $acc > 0 ? ($pct * $sumW / 100) / $acc : 1.0;
        $parts = [];
        $total = 0.0;
        foreach ($raw as [$k, $w, $pp]) {
            $pp = $this->clamp($pp * $scale);
            $pts = round($w * $pp / 100, 2);
            $total += $pts;
            $parts[] = ['key' => 'c' . $k->id, 'type' => $k->kind, 'category' => $k->category ?? 'coursework', 'id' => (int) $k->id, 'title' => $k->title,
                'weight' => $w, 'points' => $pts, 'percentage' => round($pp, 2), 'status' => 'graded',
                'score' => $k->kind === 'manual' && $k->max_score !== null ? round((float) $k->max_score * $pp / 100, 2) : null];
        }

        return [$parts, round($total, 2)];
    }

    private function applyStudentUpdates(): void
    {
        foreach ($this->studentUpdates as $sid => $u) {
            DB::table('students')->where('id', $sid)->update(DemoKit::filter('students', $u + ['updated_at' => DemoKit::now()]));
        }
        // سجلات التخرج: نفس الـ GPA
        if (DemoKit::has('graduation_records')) {
            foreach (DB::table('graduation_records')->where('university_id', $this->uniId)->get(['id', 'student_id']) as $g) {
                if (isset($this->studentUpdates[(int) $g->student_id])) {
                    $gpa = $this->studentUpdates[(int) $g->student_id]['gpa'];
                    DB::table('graduation_records')->where('id', $g->id)->update(DemoKit::filter('graduation_records', [
                        'final_gpa' => $gpa, 'notes' => $gpa >= 3.5 ? 'تقدير امتياز مع مرتبة الشرف' : null, 'updated_at' => DemoKit::now(),
                    ]));
                }
            }
        }
    }
}
