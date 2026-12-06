<?php

namespace App\Services;

use App\Services\Export\ExportLocalizer;
use App\Support\AcademicInsights as AI;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * تحليلات أكاديمية لجامعة واحدة (والكليات بتاعتها): طلاب/معدلات، مواد وتسجيل، حضور، امتحانات،
 * مصاريف وتحصيل، تغطية الجداول، طلبات الجداول، درجة صحة لكل كلية، وتنبيهات تلقائية.
 *
 * - كل الأرقام مقيّدة بـ university_id (بيتحل من الـ session في الكنترولر، مش من الـ client).
 * - $facultyId اختياري: بيفلتر كل الأقسام على كلية واحدة (الكنترولر بيتأكد إنها تابعة للجامعة).
 * - كل قسم معزول: لو جدول ناقص أو query فشل القسم ده بس بيرجع null وبيتسجّل في الـ log
 *   والباقي يفضل شغّال (وأي قيمة مفيش ليها بيانات = null، مش 0%).
 * - الحسابات النقية في App\Support\AcademicInsights (متغطية باختبار من غير DB).
 */
class UniversityAcademicAnalyticsService
{
    public function build(int $universityId, ?int $facultyId = null): array
    {
        $faculties = $this->safe('faculties', fn () => $this->faculties($universityId), []);
        $students  = $this->safe('students', fn () => $this->students($universityId, $facultyId));
        $courses   = $this->safe('courses', fn () => $this->courses($universityId, $facultyId));
        $attend    = $this->safe('attendance', fn () => $this->attendance($universityId, $facultyId));
        $fees      = $this->safe('fees', fn () => $this->fees($universityId, $facultyId));
        $sched     = $this->safe('schedule_requests', fn () => $this->scheduleRequests($universityId, $facultyId));
        $exams     = $this->safe('exams', fn () => $this->exams($universityId, $facultyId));
        $trends    = $this->safe('trends', fn () => $this->monthlyTrends($universityId, $facultyId));

        $summary = [
            'students'         => $students['total'] ?? null,
            'avg_gpa'          => $students['gpa']['avg'] ?? null,
            'probation'        => $students['gpa']['probation'] ?? null,
            'probation_pct'    => isset($students) ? AI::pct($students['gpa']['probation'], $students['gpa']['count']) : null,
            'honors'           => $students['gpa']['honors'] ?? null,
            'courses'          => $courses['active'] ?? null,
            'enrollments'      => $courses['enrollments'] ?? null,
            'coverage_rate'    => $courses['coverage_rate'] ?? null,
            'courses_without_timetable' => $courses['without_timetable'] ?? null,
            'courses_without_students'  => $courses['without_students'] ?? null,
            'attendance_rate'  => $attend['rate'] ?? null,
            'collection_rate'  => $fees['collection_rate'] ?? null,
            'overdue_pct'      => $fees['overdue_pct'] ?? null,
            'billed'           => $fees['billed'] ?? null,
            'collected'        => $fees['collected'] ?? null,
            'overdue'          => $fees['overdue'] ?? null,
            'pending_schedules' => $sched['by_status']['pending'] ?? null,
            'pending_old'      => $sched['pending_old'] ?? null,
            'exam_pass_rate'   => $exams['pass_rate'] ?? null,
            'exam_avg_score'   => $exams['avg_score'] ?? null,
        ];

        $facultyRows = $this->facultyRows($faculties, $students, $courses, $attend, $fees, $sched, $exams, $facultyId);

        return [
            'scope'      => ['faculty_id' => $facultyId],
            'thresholds' => AI::THRESHOLDS,
            'faculties'  => array_map(fn ($f) => ['id' => $f['id'], 'name_ar' => $f['name_ar'], 'name_en' => $f['name_en']], $faculties),
            'summary'    => $summary,
            'gpa'        => $students['gpa'] ?? null,
            'courses'    => $courses,
            'attendance' => $attend,
            'fees'       => $fees,
            'schedule_requests' => $sched,
            'exams'      => $exams,
            'trends'     => $trends,
            'faculty_rows' => $facultyRows,
            'alerts'     => AI::alerts($summary, $facultyId ? [] : $facultyRows),
        ];
    }

    /** أقسام التصدير المتاحة (dataset). كل قسم جدول واحد، فيتصدّر بأي صيغة من ExportFileBuilder::FORMATS. */
    public const EXPORT_DATASETS = ['overview', 'faculties', 'gpa', 'fees', 'schedules', 'trends', 'alerts', 'all'];

    /**
     * جدول جاهز للتصدير من نتيجة build(). اللغة بتتحدد من app()->getLocale() (الكنترولر بيضبطها) عن طريق ExportLocalizer.
     * @return array{0:string,1:string[],2:array<int,array<int,mixed>>} [title, header, rows] — العناوين بالإنجليزي، الكنترولر بيترجمها.
     */
    public function exportDataset(array $data, string $dataset): array
    {
        $T = fn (string $en) => ExportLocalizer::text($en);
        $loc = app()->getLocale() === 'ar' ? 'ar' : 'en';
        $name = fn (array $f) => $loc === 'ar' ? (($f['name_ar'] ?? '') !== '' ? $f['name_ar'] : ($f['name_en'] ?? '')) : (($f['name_en'] ?? '') !== '' ? $f['name_en'] : ($f['name_ar'] ?? ''));
        $S = $data['summary'] ?? [];

        $overview = [
            ['Students', $S['students'] ?? null], ['Average GPA', $S['avg_gpa'] ?? null], ['On Probation', $S['probation'] ?? null],
            ['Probation %', $S['probation_pct'] ?? null], ['Honors', $S['honors'] ?? null],
            ['Active Courses', $S['courses'] ?? null], ['Enrollments', $S['enrollments'] ?? null],
            ['Timetable Coverage %', $S['coverage_rate'] ?? null], ['Courses Without Timetable', $S['courses_without_timetable'] ?? null],
            ['Courses Without Students', $S['courses_without_students'] ?? null],
            ['Attendance %', $S['attendance_rate'] ?? null],
            ['Fee Collection %', $S['collection_rate'] ?? null], ['Overdue %', $S['overdue_pct'] ?? null],
            ['Billed Amount', $S['billed'] ?? null], ['Collected Amount', $S['collected'] ?? null], ['Overdue Amount', $S['overdue'] ?? null],
            ['Pending Schedules', $S['pending_schedules'] ?? null], ['Pending Over 7 Days', $S['pending_old'] ?? null],
            ['Exam Pass Rate %', $S['exam_pass_rate'] ?? null], ['Exam Average Score', $S['exam_avg_score'] ?? null],
        ];

        $faculties = [];
        foreach ($data['faculty_rows'] ?? [] as $f) {
            $faculties[] = [$name($f), $f['students'], $f['avg_gpa'], $f['probation'], $f['courses'], $f['enrollments'], $f['coverage_rate'], $f['attendance_rate'],
                $f['collection_rate'], $f['overdue_pct'], $f['pending_schedules'], $f['exam_pass_rate'], $f['health']];
        }
        $facultyHeader = ['Faculty', 'Students', 'Avg GPA', 'On Probation', 'Active Courses', 'Enrollments', 'Timetable Coverage %', 'Attendance %', 'Fee Collection %', 'Overdue %', 'Pending Schedules', 'Exam Pass Rate %', 'Health Score'];

        $gpa = [];
        $g = $data['gpa'] ?? null;
        $labels = ['lt1' => '< 1.0', '1_2' => '1.0 – 2.0', '2_25' => '2.0 – 2.5', '25_3' => '2.5 – 3.0', '3_35' => '3.0 – 3.5', 'gte35' => '≥ 3.5'];
        foreach ($g['buckets'] ?? [] as $b) {
            $gpa[] = [$labels[$b['key']] ?? $b['key'], $b['count'], AI::pct($b['count'], $g['count'])];
        }
        if ($g) {
            $gpa[] = [$T('Total'), $g['count'], $g['count'] ? 100.0 : null];
        }

        $fees = [];
        foreach ($data['fees']['by_kind'] ?? [] as $k) {
            $fees[] = [$k['kind'], $k['billed'], $k['paid'], $k['collection_rate']];
        }
        if (!empty($data['fees'])) {
            $fees[] = [$T('Total'), $data['fees']['billed'], $data['fees']['collected'], $data['fees']['collection_rate']];
        }

        $schedules = [];
        foreach ($data['schedule_requests']['by_status'] ?? [] as $status => $n) {
            $schedules[] = [$status, $n];
        }
        if (!empty($data['schedule_requests'])) {
            $schedules[] = [$T('Total'), $data['schedule_requests']['total']];
        }

        $trends = array_map(fn ($r) => [$r['month'], $r['enrollments'], $r['attendance_rate']], $data['trends'] ?? []);

        $sev = ['block' => $T('Blocking'), 'warn' => $T('Warning'), 'info' => $T('Info')];
        $alerts = array_map(fn ($a) => [$sev[$a['severity']] ?? $a['severity'], $loc === 'ar' ? $a['ar'] : $a['en']], $data['alerts'] ?? []);

        $tables = [
            'overview'  => ['University Analytics Overview', ['Metric', 'Value'], array_map(fn ($r) => [$T($r[0]), $r[1]], $overview)],
            'faculties' => ['University Analytics Faculties', $facultyHeader, $faculties],
            'gpa'       => ['University Analytics GPA', ['GPA Range', 'Students', 'Share %'], $gpa],
            'fees'      => ['University Analytics Fees', ['Fee Type', 'Billed', 'Collected', 'Collection %'], $fees],
            'schedules' => ['University Analytics Schedule Requests', ['Status', 'Count'], $schedules],
            'trends'    => ['University Analytics Monthly Trends', ['Month', 'Enrollments', 'Attendance %'], $trends],
            'alerts'    => ['University Analytics Alerts', ['Severity', 'Alert'], $alerts],
        ];

        if ($dataset === 'all') {
            $sections = ['overview' => 'Overview', 'faculties' => 'Faculty Scorecard', 'gpa' => 'GPA Distribution', 'fees' => 'Fees by Type', 'schedules' => 'Schedule Requests', 'trends' => 'Monthly Trends', 'alerts' => 'Alerts'];
            $rows = [];
            foreach ($sections as $key => $label) {
                [, $header, $body] = $tables[$key];
                foreach ($body as $r) {
                    // أول عمود = اسم البند، والباقي بيتجمّع في "القيمة" بصيغة "عمود: قيمة" عشان جدول واحد يشيل كل الأقسام.
                    $first = array_shift($r);
                    $parts = [];
                    foreach ($r as $i => $v) {
                        $parts[] = (count($r) > 1 ? ExportLocalizer::text($header[$i + 1]) . ': ' : '') . ($v ?? '—');
                    }
                    $rows[] = [$T($label), $first, implode(' | ', $parts)];
                }
            }
            return ['University Analytics Full Report', ['Section', 'Item', 'Value'], $rows];
        }

        if (!isset($tables[$dataset])) {
            throw new \InvalidArgumentException('Unknown dataset.');
        }
        return $tables[$dataset];
    }

    // ───────────────────────── sections ─────────────────────────

    private function faculties(int $uid): array
    {
        return DB::table('faculties')->where('university_id', $uid)->orderBy('name_en')
            ->get(['id', 'name_ar', 'name_en'])->map(fn ($r) => ['id' => (int) $r->id, 'name_ar' => (string) $r->name_ar, 'name_en' => (string) $r->name_en])->all();
    }

    private function students(int $uid, ?int $fid): array
    {
        $q = DB::table('students')->where('university_id', $uid);
        $fid && $q->where('faculty_id', $fid);
        $rows = $q->get(['faculty_id', 'gpa', 'academic_year']);

        $byFaculty = [];
        $byYear = [];
        foreach ($rows as $r) {
            $k = (int) ($r->faculty_id ?? 0);
            $byFaculty[$k]['gpas'][] = $r->gpa;
            $byFaculty[$k]['n'] = ($byFaculty[$k]['n'] ?? 0) + 1;
            $y = (int) ($r->academic_year ?? 0);
            $byYear[$y] = ($byYear[$y] ?? 0) + 1;
        }
        ksort($byYear);

        $per = [];
        foreach ($byFaculty as $k => $v) {
            $g = AI::gpaDistribution($v['gpas']);
            $per[$k] = ['students' => $v['n'], 'avg_gpa' => $g['avg'], 'probation' => $g['probation'], 'gpa_count' => $g['count']];
        }

        return [
            'total'      => $rows->count(),
            'gpa'        => AI::gpaDistribution($rows->pluck('gpa')->all()),
            'per_faculty' => $per,
            'by_year'    => array_map(fn ($y, $n) => ['year' => $y, 'count' => $n], array_keys($byYear), array_values($byYear)),
            'without_gpa' => $rows->filter(fn ($r) => $r->gpa === null)->count(),
        ];
    }

    private function courses(int $uid, ?int $fid): array
    {
        $q = DB::table('courses as c')->where('c.university_id', $uid)->where('c.status', 'active');
        $fid && $q->where('c.faculty_id', $fid);

        $courses = (clone $q)->get(['c.id', 'c.faculty_id']);
        $ids = $courses->pluck('id')->all();

        $withSessions = $ids ? DB::table('course_sessions')->whereIn('course_id', $ids)->distinct()->pluck('course_id')->flip() : collect();
        $enrol = $ids ? DB::table('course_enrollments')->whereIn('course_id', $ids)->selectRaw('course_id, COUNT(*) as n')->groupBy('course_id')->pluck('n', 'course_id') : collect();

        $per = [];
        foreach ($courses as $c) {
            $k = (int) ($c->faculty_id ?? 0);
            $per[$k]['courses'] = ($per[$k]['courses'] ?? 0) + 1;
            $per[$k]['with_timetable'] = ($per[$k]['with_timetable'] ?? 0) + ($withSessions->has($c->id) ? 1 : 0);
            $per[$k]['enrollments'] = ($per[$k]['enrollments'] ?? 0) + (int) ($enrol[$c->id] ?? 0);
        }

        $total = $courses->count();
        $with = $courses->filter(fn ($c) => $withSessions->has($c->id))->count();
        $empty = $courses->filter(fn ($c) => (int) ($enrol[$c->id] ?? 0) === 0)->count();

        // أكتر المواد تسجيلًا (top 5)
        $top = [];
        if ($ids) {
            $top = DB::table('course_enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
                ->whereIn('e.course_id', $ids)
                ->selectRaw('c.id, c.code, c.name_en, c.name_ar, COUNT(*) as n')
                ->groupBy('c.id', 'c.code', 'c.name_en', 'c.name_ar')->orderByDesc('n')->limit(5)->get()
                ->map(fn ($r) => ['id' => (int) $r->id, 'code' => $r->code, 'name_en' => $r->name_en, 'name_ar' => $r->name_ar, 'enrolled' => (int) $r->n])->all();
        }

        return [
            'active'           => $total,
            'enrollments'      => (int) $enrol->sum(),
            'avg_per_course'   => $total ? round($enrol->sum() / $total, 1) : null,
            'coverage_rate'    => AI::pct($with, $total),
            'without_timetable' => $total - $with,
            'without_students' => $empty,
            'top_enrolled'     => $top,
            'per_faculty'      => $per,
        ];
    }

    /** الحضور: (present+late) ÷ (كل السجلات − excused). */
    private function attendance(int $uid, ?int $fid): array
    {
        $q = DB::table('attendance_records as a')->join('courses as c', 'c.id', '=', 'a.course_id')->where('c.university_id', $uid);
        $fid && $q->where('c.faculty_id', $fid);

        $rows = (clone $q)->selectRaw('c.faculty_id, a.status, COUNT(*) as n')->groupBy('c.faculty_id', 'a.status')->get();

        $tot = ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];
        $per = [];
        foreach ($rows as $r) {
            $st = isset($tot[$r->status]) ? $r->status : null;
            if (!$st) {
                continue;
            }
            $tot[$st] += (int) $r->n;
            $k = (int) ($r->faculty_id ?? 0);
            $per[$k][$st] = ($per[$k][$st] ?? 0) + (int) $r->n;
        }
        $rate = fn (array $t) => AI::pct(($t['present'] ?? 0) + ($t['late'] ?? 0), array_sum($t) - ($t['excused'] ?? 0));

        // أكتر المواد غيابًا (فيها ≥ 20 سجل عشان الرقم يبقى له معنى)
        $worst = (clone $q)->selectRaw("c.id, c.code, c.name_en, c.name_ar, COUNT(*) as total, SUM(CASE WHEN a.status = 'absent' THEN 1 ELSE 0 END) as absent")
            ->groupBy('c.id', 'c.code', 'c.name_en', 'c.name_ar')->havingRaw('COUNT(*) >= 20')->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'code' => $r->code, 'name_en' => $r->name_en, 'name_ar' => $r->name_ar, 'absence_rate' => AI::pct($r->absent, $r->total), 'records' => (int) $r->total])
            ->sortByDesc('absence_rate')->take(5)->values()->all();

        return [
            'rate'    => $rate($tot),
            'totals'  => $tot,
            'records' => array_sum($tot),
            'worst_courses' => $worst,
            'per_faculty' => array_map(fn ($t) => ['rate' => $rate($t), 'records' => array_sum($t)], $per),
        ];
    }

    /** المصاريف: المطلوب (من غير المعفي) − المحصّل − المتأخر. الفلترة بكلية الطالب. */
    private function fees(int $uid, ?int $fid): array
    {
        $q = DB::table('student_fees as sf')
            ->join('fee_items as fi', 'fi.id', '=', 'sf.fee_item_id')
            ->join('students as s', 's.id', '=', 'sf.student_id')
            ->where('fi.university_id', $uid);
        $fid && $q->where('s.faculty_id', $fid);

        $today = now()->toDateString();
        $row = fn ($qq) => $qq->selectRaw("
                COALESCE(SUM(CASE WHEN sf.status <> 'waived' THEN sf.amount ELSE 0 END),0) as billed,
                COALESCE(SUM(CASE WHEN sf.status <> 'waived' THEN sf.paid_amount ELSE 0 END),0) as paid,
                COALESCE(SUM(CASE WHEN sf.status IN ('unpaid','partial') AND COALESCE(sf.due_on, fi.due_on) < ? THEN sf.amount - sf.paid_amount ELSE 0 END),0) as overdue,
                COALESCE(SUM(CASE WHEN sf.status = 'waived' THEN sf.amount ELSE 0 END),0) as waived
            ", [$today]);

        $t = $row(clone $q)->first();
        $billed = (float) $t->billed;
        $paid = (float) $t->paid;
        $overdue = (float) $t->overdue;

        $statusRows = (clone $q)->selectRaw('sf.status, COUNT(*) as n')->groupBy('sf.status')->pluck('n', 'status');
        $kindRows = (clone $q)->selectRaw("fi.kind, COALESCE(SUM(CASE WHEN sf.status <> 'waived' THEN sf.amount ELSE 0 END),0) as billed, COALESCE(SUM(CASE WHEN sf.status <> 'waived' THEN sf.paid_amount ELSE 0 END),0) as paid")
            ->groupBy('fi.kind')->get()->map(fn ($r) => ['kind' => $r->kind, 'billed' => round((float) $r->billed, 2), 'paid' => round((float) $r->paid, 2), 'collection_rate' => AI::pct($r->paid, $r->billed)])->all();

        $perRows = (clone $q)->selectRaw("s.faculty_id,
                COALESCE(SUM(CASE WHEN sf.status <> 'waived' THEN sf.amount ELSE 0 END),0) as billed,
                COALESCE(SUM(CASE WHEN sf.status <> 'waived' THEN sf.paid_amount ELSE 0 END),0) as paid,
                COALESCE(SUM(CASE WHEN sf.status IN ('unpaid','partial') AND COALESCE(sf.due_on, fi.due_on) < ? THEN sf.amount - sf.paid_amount ELSE 0 END),0) as overdue", [$today])
            ->groupBy('s.faculty_id')->get();
        $per = [];
        foreach ($perRows as $r) {
            $per[(int) ($r->faculty_id ?? 0)] = ['billed' => round((float) $r->billed, 2), 'collection_rate' => AI::pct($r->paid, $r->billed), 'overdue_pct' => AI::pct($r->overdue, $r->billed)];
        }

        // أكبر الطلاب متأخرين (ملخّص — من غير بيانات شخصية: رقم الطالب بس)
        $topOverdue = (clone $q)->whereIn('sf.status', ['unpaid', 'partial'])->whereRaw('COALESCE(sf.due_on, fi.due_on) < ?', [$today])
            ->selectRaw('s.student_number, SUM(sf.amount - sf.paid_amount) as owed')->groupBy('s.id', 's.student_number')->orderByDesc('owed')->limit(5)->get()
            ->map(fn ($r) => ['student_number' => $r->student_number, 'owed' => round((float) $r->owed, 2)])->all();

        return [
            'currency'        => DB::table('fee_items')->where('university_id', $uid)->value('currency') ?: 'EGP',
            'billed'          => round($billed, 2),
            'collected'       => round($paid, 2),
            'overdue'         => round($overdue, 2),
            'waived'          => round((float) $t->waived, 2),
            'outstanding'     => round(max(0, $billed - $paid), 2),
            'collection_rate' => AI::pct($paid, $billed),
            'overdue_pct'     => AI::pct($overdue, $billed),
            'by_status'       => ['unpaid' => (int) ($statusRows['unpaid'] ?? 0), 'partial' => (int) ($statusRows['partial'] ?? 0), 'paid' => (int) ($statusRows['paid'] ?? 0), 'waived' => (int) ($statusRows['waived'] ?? 0)],
            'by_kind'         => $kindRows,
            'top_overdue'     => $topOverdue,
            'per_faculty'     => $per,
        ];
    }

    private function scheduleRequests(int $uid, ?int $fid): array
    {
        $q = DB::table('schedule_submissions')->where('university_id', $uid);
        $fid && $q->where('faculty_id', $fid);

        $by = (clone $q)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $cut = now()->subDays(AI::THRESHOLDS['pending_days']);
        $old = (clone $q)->where('status', 'pending')->where(fn ($w) => $w->where('submitted_at', '<', $cut)->orWhere(fn ($x) => $x->whereNull('submitted_at')->where('created_at', '<', $cut)))->count();

        $per = (clone $q)->selectRaw('faculty_id, status, COUNT(*) as n')->groupBy('faculty_id', 'status')->get();
        $pf = [];
        foreach ($per as $r) {
            $pf[(int) ($r->faculty_id ?? 0)][$r->status] = (int) $r->n;
        }

        // متوسط أيام القرار (بالـ PHP عشان يشتغل على أي driver)
        $decided = (clone $q)->whereIn('status', ['approved', 'rejected'])->whereNotNull('decided_at')->whereNotNull('submitted_at')->limit(2000)->get(['submitted_at', 'decided_at']);
        $days = $decided->map(fn ($r) => max(0, (strtotime($r->decided_at) - strtotime($r->submitted_at)) / 86400));

        $s = fn ($k) => (int) ($by[$k] ?? 0);
        return [
            'by_status'     => ['pending' => $s('pending'), 'approved' => $s('approved'), 'rejected' => $s('rejected'), 'cancelled' => $s('cancelled')],
            'total'         => (int) $by->sum(),
            'pending_old'   => $old,
            'approval_rate' => AI::pct($s('approved'), $s('approved') + $s('rejected')),
            'avg_decision_days' => $days->count() ? round($days->avg(), 1) : null,
            'per_faculty'   => $pf,
        ];
    }

    private function exams(int $uid, ?int $fid): array
    {
        $q = DB::table('exam_attempts as ea')->join('exams as e', 'e.id', '=', 'ea.exam_id')
            ->where('e.university_id', $uid)->whereNotNull('ea.score')->whereIn('ea.status', ['submitted', 'auto_submitted', 'graded']);
        $fid && $q->where('e.faculty_id', $fid);

        $t = (clone $q)->selectRaw('COUNT(*) as n, AVG(ea.score) as avg_score, COUNT(DISTINCT ea.exam_id) as exams,
            SUM(CASE WHEN e.passing_score IS NOT NULL THEN 1 ELSE 0 END) as scored,
            SUM(CASE WHEN e.passing_score IS NOT NULL AND ea.score >= e.passing_score THEN 1 ELSE 0 END) as passed')->first();

        $per = (clone $q)->selectRaw('e.faculty_id, COUNT(*) as n, SUM(CASE WHEN e.passing_score IS NOT NULL THEN 1 ELSE 0 END) as scored, SUM(CASE WHEN e.passing_score IS NOT NULL AND ea.score >= e.passing_score THEN 1 ELSE 0 END) as passed')
            ->groupBy('e.faculty_id')->get();
        $pf = [];
        foreach ($per as $r) {
            $pf[(int) ($r->faculty_id ?? 0)] = ['attempts' => (int) $r->n, 'pass_rate' => AI::pct($r->passed, $r->scored)];
        }

        return [
            'attempts'  => (int) $t->n,
            'exams'     => (int) $t->exams,
            'avg_score' => $t->n ? round((float) $t->avg_score, 1) : null,
            'pass_rate' => AI::pct($t->passed, $t->scored),
            'per_faculty' => $pf,
        ];
    }

    /** آخر 6 شهور: تسجيلات المواد + نسبة الحضور. */
    private function monthlyTrends(int $uid, ?int $fid): array
    {
        $start = now()->subMonths(5)->startOfMonth();
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $months[now()->subMonths($i)->format('Y-m')] = ['month' => now()->subMonths($i)->format('Y-m'), 'enrollments' => 0, 'attendance_rate' => null, '_p' => 0, '_t' => 0];
        }

        $e = DB::table('course_enrollments as ce')->join('courses as c', 'c.id', '=', 'ce.course_id')->where('c.university_id', $uid)
            ->where(DB::raw('COALESCE(ce.enrolled_at, ce.created_at)'), '>=', $start);
        $fid && $e->where('c.faculty_id', $fid);
        foreach ($e->get([DB::raw('COALESCE(ce.enrolled_at, ce.created_at) as d')]) as $r) {
            $m = substr((string) $r->d, 0, 7);
            isset($months[$m]) && $months[$m]['enrollments']++;
        }

        $a = DB::table('attendance_records as a')->join('courses as c', 'c.id', '=', 'a.course_id')->where('c.university_id', $uid)
            ->where(DB::raw('COALESCE(a.checked_at, a.created_at)'), '>=', $start)->where('a.status', '<>', 'excused');
        $fid && $a->where('c.faculty_id', $fid);
        foreach ($a->get([DB::raw('COALESCE(a.checked_at, a.created_at) as d'), 'a.status']) as $r) {
            $m = substr((string) $r->d, 0, 7);
            if (isset($months[$m])) {
                $months[$m]['_t']++;
                in_array($r->status, ['present', 'late'], true) && $months[$m]['_p']++;
            }
        }

        return array_values(array_map(function ($m) {
            $m['attendance_rate'] = AI::pct($m['_p'], $m['_t']);
            unset($m['_p'], $m['_t']);
            return $m;
        }, $months));
    }

    // ───────────────────────── per-faculty table ─────────────────────────

    private function facultyRows(array $faculties, ?array $students, ?array $courses, ?array $attend, ?array $fees, ?array $sched, ?array $exams, ?int $onlyId): array
    {
        $rows = [];
        foreach ($faculties as $f) {
            $id = $f['id'];
            if ($onlyId && $id !== $onlyId) {
                continue;
            }
            $st = $students['per_faculty'][$id] ?? null;
            $co = $courses['per_faculty'][$id] ?? null;
            $at = $attend['per_faculty'][$id] ?? null;
            $fe = $fees['per_faculty'][$id] ?? null;
            $sc = $sched['per_faculty'][$id] ?? [];
            $ex = $exams['per_faculty'][$id] ?? null;

            $coverage = $co ? AI::pct($co['with_timetable'], $co['courses']) : null;
            $approved = $sc['approved'] ?? 0;
            $approval = AI::pct($approved, $approved + ($sc['rejected'] ?? 0));

            $health = AI::healthScore([
                'attendance' => $at['rate'] ?? null,
                'collection' => $fe['collection_rate'] ?? null,
                'coverage'   => $coverage,
                'gpa'        => $st['avg_gpa'] ?? null,
                'approval'   => $approval,
            ]);

            $rows[] = [
                'id'              => $id,
                'name_ar'         => $f['name_ar'],
                'name_en'         => $f['name_en'],
                'students'        => $st['students'] ?? 0,
                'avg_gpa'         => $st['avg_gpa'] ?? null,
                'probation'       => $st['probation'] ?? 0,
                'courses'         => $co['courses'] ?? 0,
                'enrollments'     => $co['enrollments'] ?? 0,
                'coverage_rate'   => $coverage,
                'attendance_rate' => $at['rate'] ?? null,
                'collection_rate' => $fe['collection_rate'] ?? null,
                'overdue_pct'     => $fe['overdue_pct'] ?? null,
                'pending_schedules' => $sc['pending'] ?? 0,
                'exam_pass_rate'  => $ex['pass_rate'] ?? null,
                'health'          => $health,
                'tone'            => AI::healthTone($health),
            ];
        }
        usort($rows, fn ($a, $b) => [$b['health'] ?? -1, $b['students']] <=> [$a['health'] ?? -1, $a['students']]);
        return $rows;
    }

    /** يعزل فشل قسم واحد (جدول ناقص/خطأ SQL) من غير ما يوقّع الصفحة كلها. */
    private function safe(string $section, callable $fn, $fallback = null)
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            Log::warning("university academic analytics section [$section] failed: " . $e->getMessage());
            return $fallback;
        }
    }
}
