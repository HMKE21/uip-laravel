<?php

namespace App\Services;

use App\Services\Export\ExportLocalizer;
use App\Support\AcademicInsights as AI;
use Illuminate\Support\Facades\DB;

/**
 * تقارير الجامعة الأكاديمية الإضافية (صفوف جدول جاهزة للتصدير بأي صيغة عبر ExportFileBuilder).
 *
 * كل نوع بيرجّع [header, rows]. الفلاتر (كلها اختيارية):
 *   faculty_id (int)           — كلية واحدة، الكنترولر بيتأكد إنها تابعة للجامعة.
 *   date_from / date_to (Y-m-d) — بيتطبّق على التاريخ المناسب لكل نوع (حضور: وقت التسجيل، مصاريف: الاستحقاق،
 *                                 جداول: التقديم، امتحانات: التسليم). الأنواع اللي مالهاش بُعد زمني بتتجاهله.
 * القيم الفاضية (مفيش بيانات) بتتكتب فاضية مش 0.
 */
class UniversityReportBuilder
{
    public const TYPES = [
        'university_academic_scorecard',
        'university_gpa_distribution',
        'university_course_catalog',
        'university_attendance_summary',
        'university_fee_collection',
        'university_schedule_requests',
        'university_exam_results',
    ];

    public static function handles(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    /** @return array{0:string[],1:array<int,array<int,mixed>>} */
    public function rows(string $type, int $uid, array $filters = []): array
    {
        $fid = !empty($filters['faculty_id']) ? (int) $filters['faculty_id'] : null;
        [$from, $to] = $this->range($filters);

        return match ($type) {
            'university_academic_scorecard' => $this->scorecard($uid, $fid),
            'university_gpa_distribution'   => $this->gpa($uid, $fid),
            'university_course_catalog'     => $this->courses($uid, $fid),
            'university_attendance_summary' => $this->attendance($uid, $fid, $from, $to),
            'university_fee_collection'     => $this->fees($uid, $fid, $from, $to),
            'university_schedule_requests'  => $this->scheduleRequests($uid, $fid, $from, $to),
            'university_exam_results'       => $this->exams($uid, $fid, $from, $to),
            default => throw new \InvalidArgumentException('Unknown report type.'),
        };
    }

    /** وصف الفلاتر للعنوان (مثال: "Engineering · 2026-01-01 → 2026-03-31") أو '' لو مفيش. */
    public function describeFilters(int $uid, array $filters): string
    {
        $parts = [];
        if (!empty($filters['faculty_id'])) {
            $f = DB::table('faculties')->where('id', (int) $filters['faculty_id'])->where('university_id', $uid)->first(['name_ar', 'name_en']);
            if ($f) {
                $parts[] = $this->facultyName($f->name_ar, $f->name_en);
            }
        }
        $from = $filters['date_from'] ?? null;
        $to = $filters['date_to'] ?? null;
        if ($from || $to) {
            $parts[] = ($from ?: '…') . ' → ' . ($to ?: '…');
        }
        return implode(' · ', $parts);
    }

    // ───────────────────────── reports ─────────────────────────

    private function scorecard(int $uid, ?int $fid): array
    {
        $data = app(UniversityAcademicAnalyticsService::class)->build($uid, $fid);
        $rows = [];
        foreach ($data['faculty_rows'] as $f) {
            $rows[] = [
                $this->facultyName($f['name_ar'], $f['name_en']), $f['students'], $f['avg_gpa'], $f['probation'], $f['courses'], $f['enrollments'],
                $f['coverage_rate'], $f['attendance_rate'], $f['collection_rate'], $f['overdue_pct'], $f['pending_schedules'], $f['exam_pass_rate'], $f['health'],
            ];
        }
        return [['Faculty', 'Students', 'Avg GPA', 'On Probation', 'Active Courses', 'Enrollments', 'Timetable Coverage %', 'Attendance %', 'Fee Collection %', 'Overdue %', 'Pending Schedules', 'Exam Pass Rate %', 'Health Score'], $rows];
    }

    private function gpa(int $uid, ?int $fid): array
    {
        $gpa = app(UniversityAcademicAnalyticsService::class)->build($uid, $fid)['gpa'] ?? null;
        $labels = ['lt1' => '< 1.0', '1_2' => '1.0 – 2.0', '2_25' => '2.0 – 2.5', '25_3' => '2.5 – 3.0', '3_35' => '3.0 – 3.5', 'gte35' => '≥ 3.5'];
        $rows = [];
        foreach (($gpa['buckets'] ?? []) as $b) {
            $rows[] = [$labels[$b['key']] ?? $b['key'], $b['count'], AI::pct($b['count'], $gpa['count'])];
        }
        if ($gpa) {
            $rows[] = [ExportLocalizer::text('Total (students with a GPA)'), $gpa['count'], $gpa['count'] ? 100.0 : null];
            $rows[] = [ExportLocalizer::text('Average GPA'), $gpa['avg'], null];
            $rows[] = [ExportLocalizer::text('On Probation'), $gpa['probation'], AI::pct($gpa['probation'], $gpa['count'])];
            $rows[] = [ExportLocalizer::text('Honors (GPA ≥ 3.5)'), $gpa['honors'], AI::pct($gpa['honors'], $gpa['count'])];
        }
        return [['GPA Range', 'Students', 'Share %'], $rows];
    }

    private function courses(int $uid, ?int $fid): array
    {
        $q = DB::table('courses as c')->leftJoin('faculties as f', 'f.id', '=', 'c.faculty_id')->leftJoin('departments as d', 'd.id', '=', 'c.department_id')
            ->where('c.university_id', $uid);
        $fid && $q->where('c.faculty_id', $fid);
        $courses = $q->orderBy('c.code')->get(['c.id', 'c.code', 'c.name_en', 'c.name_ar', 'c.credit_hours', 'c.academic_year', 'c.semester', 'c.status', 'f.name_ar as f_ar', 'f.name_en as f_en', 'd.name_ar as d_ar', 'd.name_en as d_en']);
        $ids = $courses->pluck('id')->all();

        $count = fn (string $table) => $ids ? DB::table($table)->whereIn('course_id', $ids)->selectRaw('course_id, COUNT(*) as n')->groupBy('course_id')->pluck('n', 'course_id') : collect();
        $enrol = $count('course_enrollments');
        $sess = $count('course_sessions');
        $staff = $count('course_staff');

        $rows = [];
        foreach ($courses as $c) {
            $rows[] = [
                $c->code, $this->localized($c->name_ar, $c->name_en),
                $c->f_en || $c->f_ar ? $this->facultyName($c->f_ar, $c->f_en) : ExportLocalizer::text('All faculties'),
                $c->d_en || $c->d_ar ? $this->localized($c->d_ar, $c->d_en) : '',
                $c->credit_hours, $c->academic_year, $c->semester, $c->status,
                (int) ($enrol[$c->id] ?? 0), (int) ($staff[$c->id] ?? 0), (int) ($sess[$c->id] ?? 0),
                (int) ($sess[$c->id] ?? 0) > 0 ? ExportLocalizer::text('Yes') : ExportLocalizer::text('No'),
            ];
        }
        return [['Code', 'Course', 'Faculty', 'Department', 'Credit Hours', 'Academic Year', 'Semester', 'Status', 'Enrolled Students', 'Teaching Staff', 'Weekly Sessions', 'Has Timetable'], $rows];
    }

    private function attendance(int $uid, ?int $fid, ?string $from, ?string $to): array
    {
        $q = DB::table('attendance_records as a')->join('courses as c', 'c.id', '=', 'a.course_id')->where('c.university_id', $uid);
        $fid && $q->where('c.faculty_id', $fid);
        $from && $q->whereRaw('COALESCE(a.checked_at, a.created_at) >= ?', [$from . ' 00:00:00']);
        $to && $q->whereRaw('COALESCE(a.checked_at, a.created_at) <= ?', [$to . ' 23:59:59']);

        $data = $q->selectRaw("c.id, c.code, c.name_en, c.name_ar,
            COUNT(*) as total,
            SUM(CASE WHEN a.status = 'present' THEN 1 ELSE 0 END) as present,
            SUM(CASE WHEN a.status = 'late' THEN 1 ELSE 0 END) as late,
            SUM(CASE WHEN a.status = 'absent' THEN 1 ELSE 0 END) as absent,
            SUM(CASE WHEN a.status = 'excused' THEN 1 ELSE 0 END) as excused")
            ->groupBy('c.id', 'c.code', 'c.name_en', 'c.name_ar')->orderBy('c.code')->get();

        $rows = [];
        foreach ($data as $r) {
            $counted = (int) $r->total - (int) $r->excused;
            $rows[] = [$r->code, $this->localized($r->name_ar, $r->name_en), (int) $r->total, (int) $r->present, (int) $r->late, (int) $r->absent, (int) $r->excused,
                AI::pct((int) $r->present + (int) $r->late, $counted), AI::pct((int) $r->absent, $counted)];
        }
        return [['Code', 'Course', 'Records', 'Present', 'Late', 'Absent', 'Excused', 'Attendance %', 'Absence %'], $rows];
    }

    private function fees(int $uid, ?int $fid, ?string $from, ?string $to): array
    {
        $q = DB::table('student_fees as sf')->join('fee_items as fi', 'fi.id', '=', 'sf.fee_item_id')->join('students as s', 's.id', '=', 'sf.student_id')
            ->leftJoin('faculties as f', 'f.id', '=', 's.faculty_id')->where('fi.university_id', $uid);
        $fid && $q->where('s.faculty_id', $fid);
        $from && $q->whereRaw('COALESCE(sf.due_on, fi.due_on) >= ?', [$from]);
        $to && $q->whereRaw('COALESCE(sf.due_on, fi.due_on) <= ?', [$to]);

        $today = now()->toDateString();
        $data = $q->selectRaw("f.name_ar as f_ar, f.name_en as f_en, fi.kind,
            COUNT(*) as n,
            COALESCE(SUM(CASE WHEN sf.status <> 'waived' THEN sf.amount ELSE 0 END),0) as billed,
            COALESCE(SUM(CASE WHEN sf.status <> 'waived' THEN sf.paid_amount ELSE 0 END),0) as paid,
            COALESCE(SUM(CASE WHEN sf.status = 'waived' THEN sf.amount ELSE 0 END),0) as waived,
            COALESCE(SUM(CASE WHEN sf.status IN ('unpaid','partial') AND COALESCE(sf.due_on, fi.due_on) < ? THEN sf.amount - sf.paid_amount ELSE 0 END),0) as overdue", [$today])
            ->groupBy('f.name_ar', 'f.name_en', 'fi.kind')->orderBy('f.name_en')->orderBy('fi.kind')->get();

        $rows = [];
        foreach ($data as $r) {
            $billed = (float) $r->billed;
            $paid = (float) $r->paid;
            $rows[] = [
                $r->f_en || $r->f_ar ? $this->facultyName($r->f_ar, $r->f_en) : ExportLocalizer::text('No faculty'),
                $r->kind, (int) $r->n, round($billed, 2), round($paid, 2), round(max(0, $billed - $paid), 2), round((float) $r->overdue, 2), round((float) $r->waived, 2),
                AI::pct($paid, $billed), AI::pct((float) $r->overdue, $billed),
            ];
        }
        return [['Faculty', 'Fee Type', 'Fee Records', 'Billed', 'Collected', 'Outstanding', 'Overdue', 'Waived', 'Collection %', 'Overdue %'], $rows];
    }

    private function scheduleRequests(int $uid, ?int $fid, ?string $from, ?string $to): array
    {
        $q = DB::table('schedule_submissions as ss')->leftJoin('faculties as f', 'f.id', '=', 'ss.faculty_id')->where('ss.university_id', $uid);
        $fid && $q->where('ss.faculty_id', $fid);
        $from && $q->whereRaw('COALESCE(ss.submitted_at, ss.created_at) >= ?', [$from . ' 00:00:00']);
        $to && $q->whereRaw('COALESCE(ss.submitted_at, ss.created_at) <= ?', [$to . ' 23:59:59']);

        $data = $q->selectRaw("f.name_ar as f_ar, f.name_en as f_en, ss.term_label,
            COUNT(*) as total,
            SUM(CASE WHEN ss.status = 'pending' THEN 1 ELSE 0 END) as pending,
            SUM(CASE WHEN ss.status = 'approved' THEN 1 ELSE 0 END) as approved,
            SUM(CASE WHEN ss.status = 'rejected' THEN 1 ELSE 0 END) as rejected,
            SUM(CASE WHEN ss.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
            COALESCE(SUM(ss.total_hours),0) as hours")
            ->groupBy('f.name_ar', 'f.name_en', 'ss.term_label')->orderBy('ss.term_label')->orderBy('f.name_en')->get();

        $rows = [];
        foreach ($data as $r) {
            $rows[] = [
                $r->f_en || $r->f_ar ? $this->facultyName($r->f_ar, $r->f_en) : ExportLocalizer::text('No faculty'),
                $r->term_label, (int) $r->total, (int) $r->pending, (int) $r->approved, (int) $r->rejected, (int) $r->cancelled,
                AI::pct((int) $r->approved, (int) $r->approved + (int) $r->rejected), (int) $r->hours,
            ];
        }
        return [['Faculty', 'Term', 'Requests', 'Pending', 'Approved', 'Rejected', 'Cancelled', 'Approval Rate %', 'Requested Hours'], $rows];
    }

    private function exams(int $uid, ?int $fid, ?string $from, ?string $to): array
    {
        $q = DB::table('exam_attempts as ea')->join('exams as e', 'e.id', '=', 'ea.exam_id')->leftJoin('faculties as f', 'f.id', '=', 'e.faculty_id')
            ->where('e.university_id', $uid)->whereNotNull('ea.score')->whereIn('ea.status', ['submitted', 'auto_submitted', 'graded']);
        $fid && $q->where('e.faculty_id', $fid);
        $from && $q->where('ea.submitted_at', '>=', $from . ' 00:00:00');
        $to && $q->where('ea.submitted_at', '<=', $to . ' 23:59:59');

        $data = $q->selectRaw('e.id, e.title, e.passing_score, f.name_ar as f_ar, f.name_en as f_en,
            COUNT(*) as attempts, COUNT(DISTINCT ea.student_id) as students, AVG(ea.score) as avg_score, MAX(ea.score) as max_score, MIN(ea.score) as min_score,
            SUM(CASE WHEN e.passing_score IS NOT NULL AND ea.score >= e.passing_score THEN 1 ELSE 0 END) as passed')
            ->groupBy('e.id', 'e.title', 'e.passing_score', 'f.name_ar', 'f.name_en')->orderBy('e.title')->get();

        $rows = [];
        foreach ($data as $r) {
            $rows[] = [
                $r->title, $r->f_en || $r->f_ar ? $this->facultyName($r->f_ar, $r->f_en) : ExportLocalizer::text('All faculties'),
                (int) $r->attempts, (int) $r->students, round((float) $r->avg_score, 2), round((float) $r->max_score, 2), round((float) $r->min_score, 2),
                $r->passing_score !== null ? (float) $r->passing_score : null,
                $r->passing_score !== null ? AI::pct((int) $r->passed, (int) $r->attempts) : null,
            ];
        }
        return [['Exam', 'Faculty', 'Attempts', 'Students', 'Average Score', 'Highest Score', 'Lowest Score', 'Passing Score', 'Pass Rate %'], $rows];
    }

    // ───────────────────────── helpers ─────────────────────────

    /** @return array{0:?string,1:?string} */
    private function range(array $filters): array
    {
        $ok = fn ($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false ? $d : null;
        return [$ok($filters['date_from'] ?? null), $ok($filters['date_to'] ?? null)];
    }

    private function localized($ar, $en): string
    {
        $ar = trim((string) $ar);
        $en = trim((string) $en);
        return app()->getLocale() === 'ar' ? ($ar !== '' ? $ar : $en) : ($en !== '' ? $en : $ar);
    }

    private function facultyName($ar, $en): string
    {
        return $this->localized($ar, $en);
    }
}
