<?php

namespace App\Services;

use App\Services\Export\ExportFileBuilder;
use App\Services\Export\ExportLocalizer;
use App\Models\Report;
use App\Models\University;
use App\Models\User;
use App\Repositories\AuditLogRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\ReportRepository;
use App\Repositories\SecurityIncidentRepository;
use App\Repositories\StudentRepository;
use App\Repositories\UniversityRepository;
use App\Repositories\UserRepository;
use App\Repositories\VulnerabilityRepository;

/**
 * منقولة من app/Services/ReportService.php القديمة (635 سطر) — بس
 * الأنواع اللي وراها بيانات حقيقية *متاحة فعلًا* في اللارافيل دلوقتي.
 *
 * security_incident_summary و vulnerability_summary اتضافوا في بند 25
 * batch 5 (Security Portal — Reports) — SecurityIncidentRepository/
 * VulnerabilityRepository بقوا جاهزين فعليًا من batch 1-3، فمفيش داعي
 * لتأجيلهم زي ما كانوا قبل كده. مُنطاقة self::SECURITY_TYPES بس بدون
 * scope_id (platform-wide، زي self::TYPES بالظبط — نفس سلوك
 * SecurityReportsApiController القديمة اللي كانت بتبعت null دايمًا).
 *
 * كل باقي الأنواع (platform-wide + University
 * المُنطاقة) منقولة بالظبط، من غير أي بيانات مُخترعة.
 * @package UIP
 */
class ReportService
{
    /** الأنواع المتاحة فعلًا platform-wide دلوقتي. */
    public const TYPES = [
        'platform_usage_summary', 'university_onboarding_digest', 'audit_log_export', 'platform_growth_report',
        'analytics_platform_export',
    ];

    /** بند 25 batch 5 — تقارير Security Portal، platform-wide زي القديمة بالظبط. */
    public const SECURITY_TYPES = ['security_incident_summary', 'vulnerability_summary'];

    /**
     * تقارير الجامعة. أول اتنين قديمين، والباقي في UniversityReportBuilder::TYPES (لازم القايمتين يفضلوا متطابقتين —
     * مغطّى بـ tests/university_reports_test.php).
     */
    public const UNIVERSITY_TYPES = [
        'university_student_roster', 'university_project_log',
        'university_academic_scorecard', 'university_gpa_distribution', 'university_course_catalog',
        'university_attendance_summary', 'university_fee_collection', 'university_schedule_requests', 'university_exam_results',
    ];

    public function __construct(
        private ReportRepository $reports,
        private UserRepository $users,
        private UniversityRepository $universities,
        private ProjectRepository $projects,
        private AuditLogRepository $auditLogs,
        private StudentRepository $students,
        private AnalyticsService $analytics,
        private SecurityIncidentRepository $securityIncidents,
        private VulnerabilityRepository $vulnerabilities
    ) {
    }

    /**
     * @param int|null $scopeId مطلوب (وليه معنى) بس لـ self::UNIVERSITY_TYPES
     * @param string $format أي صيغة في ExportFileBuilder::FORMATS (pdf/docx/xlsx/csv/json/html/md/txt/xml)
     * @param int|null $scheduleId لو الجري ده جه من صف report_schedules، بيربط reports.schedule_id بيه
     *        عشان ReportRepository::forSchedule() تعرض تاريخ تنفيذ حقيقي لكل جدولة.
     * @param string|null $lang 'ar'|'en' لغة عناوين/أعمدة الملف. null = زي الأول (إنجليزي، من غير تعريب).
     * @param array $filters faculty_id / date_from / date_to — لتقارير الجامعة بس (التانيين بيتجاهلوها). الكنترولر هو اللي بيتحقق منها.
     * @throws \InvalidArgumentException|\RuntimeException
     */
    public function generate(string $type, $userId, ?int $scopeId = null, string $format = 'csv', ?int $scheduleId = null, ?string $lang = null, array $filters = []): Report
    {
        $this->assertValid($type, $scopeId, $format);

        $relativeDir = rtrim((string) config('upload.paths.reports', 'uploads/reports'), '/'); // معزول لكل عميل (TenantStorage)
        $dir = \App\Services\FileUploadService::diskDir($relativeDir); // خاص: خارج public/
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not prepare the reports folder.');
        }

        $filename = $type . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $format;
        $fullPath = $dir . '/' . $filename;

        $this->writeFile($type, $format, $fullPath, $scopeId, $lang, $filters);

        return $this->reports->create([
            'generated_by' => $userId,
            'schedule_id'  => $scheduleId,
            'report_type'  => $type,
            'format'       => $format,
            'file_path'    => $relativeDir . '/' . $filename,
            'status'       => 'ready',
        ]);
    }

    /**
     * معاينة قبل الإنشاء: بتكتب *نفس الملف* (نفس الكاتب ونفس اللغة) في
     * مسار مؤقت من غير ما تسجّل أي صف في reports. الكنترولر بيبعته للمستخدم
     * ويمسحه بعد الإرسال.
     * @throws \InvalidArgumentException|\RuntimeException
     */
    public function previewFile(string $type, string $format, ?string $lang = null, ?int $scopeId = null, array $filters = []): string
    {
        $this->assertValid($type, $scopeId, $format);

        $dir = storage_path('app/tmp-reports');
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not prepare the preview folder.');
        }
        $fullPath = $dir . '/preview_' . $type . '_' . bin2hex(random_bytes(6)) . '.' . $format;
        $this->writeFile($type, $format, $fullPath, $scopeId, $lang, $filters);

        return $fullPath;
    }

    /** اسم التقرير بالإنجليزي (بيتترجم عبر ExportLocalizer لو اللغة عربي). */
    public static function typeLabel(string $type): string
    {
        return ucwords(str_replace(['_', '-'], ' ', $type));
    }

    private function assertValid(string $type, ?int $scopeId, string $format): void
    {
        $isScoped = in_array($type, self::UNIVERSITY_TYPES, true);
        $isUnscopedExtra = in_array($type, self::SECURITY_TYPES, true);
        if (!in_array($type, self::TYPES, true) && !$isUnscopedExtra && !$isScoped) {
            throw new \InvalidArgumentException('Unknown report type.');
        }
        if ($isScoped && !$scopeId) {
            throw new \InvalidArgumentException('Missing scope for this report.');
        }
        if (!ExportFileBuilder::supports($format)) {
            throw new \InvalidArgumentException('Unknown export format.');
        }
    }

    /** بيبني الصفوف ويكتب الملف بالصيغة واللغة المطلوبة (بيرجّع لغة التطبيق زي ما كانت بعدها). */
    private function writeFile(string $type, string $format, string $fullPath, ?int $scopeId, ?string $lang, array $filters = []): void
    {
        $previous = app()->getLocale();
        $ar = $lang === 'ar';
        // بدون lang نرجع للسلوك القديم (إنجليزي) بغض النظر عن لغة الواجهة، عشان باقي البورتالات ماتتغيرش.
        app()->setLocale($ar ? 'ar' : 'en');

        try {
            [$header, $rows] = $this->buildRows($type, $scopeId, $filters);
            $title = self::typeLabel($type);
            if ($ar) {
                $header = ExportLocalizer::headers($header);
                $title = ExportLocalizer::text($title);
            }
            // نطاق الفلاتر في عنوان الملف (كلية / فترة) عشان اللي بيقرأ التقرير يعرف هو عن إيه.
            if ($scopeId && in_array($type, self::UNIVERSITY_TYPES, true) && ($scope = app(UniversityReportBuilder::class)->describeFilters($scopeId, $filters)) !== '') {
                $title .= ' — ' . $scope;
            }
            ExportFileBuilder::write($format, $fullPath, $title, $header, $rows, $ar);
        } finally {
            app()->setLocale($previous);
        }
    }

    /**
     * حذف آمن: بيتحقق من الملكية، بيشيل الملف المولّد من الديسك (مش صف
     * الداتابيز بس — ملف يتيم تحت public/uploads/reports هيفضل قابل
     * للتحميل لأي حد كان عنده اللينك)، وبعدين صف reports نفسه.
     */
    public function delete($reportId, $userId): bool
    {
        $report = $this->reports->findOwned($reportId, $userId);
        if (!$report) {
            return false;
        }

        if ($report->file_path) {
            app(\App\Services\FileUploadService::class)->delete((string) $report->file_path); // خاص + أي نسخة قديمة في public/
        }

        return $this->reports->delete($reportId, $userId);
    }

    /** @return array{0:string[],1:array<int,array<int,mixed>>} */
    private function buildRows(string $type, ?int $scopeId = null, array $filters = []): array
    {
        if (UniversityReportBuilder::handles($type)) {
            return app(UniversityReportBuilder::class)->rows($type, (int) $scopeId, $filters);
        }

        return match ($type) {
            'platform_usage_summary'        => $this->platformUsageSummary(),
            'university_onboarding_digest'  => $this->universityOnboardingDigest(),
            'audit_log_export'              => $this->auditLogExport(),
            'platform_growth_report'        => $this->platformGrowthReport(),
            'university_student_roster'     => $this->universityStudentRoster($scopeId, $filters),
            'university_project_log'        => $this->universityProjectLog($scopeId, $filters),
            'analytics_platform_export'     => $this->analyticsPlatformExport(),
            'security_incident_summary'     => $this->securityIncidentSummary(),
            'vulnerability_summary'         => $this->vulnerabilitySummary(),
            default => throw new \InvalidArgumentException('Unknown report type.'),
        };
    }

    // -- بند 25 batch 5: Security Portal reports -----------------------------

    private function securityIncidentSummary(): array
    {
        $rows = [];
        foreach ($this->securityIncidents->allWithAssignee(1000) as $i) {
            $rows[] = [
                $i['reference_code'], $i['title'], $i['category'], $i['severity'], $i['status'],
                $i['assignee_name'] ?? 'Unassigned', $i['detected_at'], $i['resolved_at'] ?? '',
            ];
        }
        return [['Reference', 'Title', 'Category', 'Severity', 'Status', 'Assigned To', 'Detected', 'Resolved'], $rows];
    }

    private function vulnerabilitySummary(): array
    {
        $rows = [];
        foreach ($this->vulnerabilities->allWithAssignee(1000) as $v) {
            $rows[] = [
                $v['title'], $v['affected_component'] ?? '', $v['severity'], $v['cvss_score'] ?? '',
                $v['status'], $v['assignee_name'] ?? 'Unassigned', $v['discovered_at'], $v['resolved_at'] ?? '',
            ];
        }
        return [['Title', 'Component', 'Severity', 'CVSS', 'Status', 'Assigned To', 'Discovered', 'Resolved'], $rows];
    }

    private function analyticsPlatformExport(): array
    {
        $rows = [];
        $loc = app()->getLocale() === 'ar' ? 'ar' : 'en';
        foreach ($this->analytics->usersByRoleSeries() as $r) {
            $rows[] = [ExportLocalizer::text('Users - ') . ($r['label'][$loc] ?? $r['label']['en'] ?? ''), $r['value']];
        }
        foreach ($this->analytics->categoryDistribution(10) as $c) {
            $rows[] = [ExportLocalizer::text('Projects - ') . ($c['label'][$loc] ?? $c['label']['en'] ?? ''), $c['value']];
        }
        foreach ($this->analytics->platformOverview() as $key => $value) {
            if (!is_array($value)) {
                $rows[] = [ExportLocalizer::text('Overview - ') . $key, $value];
            }
        }
        return [['Metric', 'Value'], $rows];
    }

    private function universityStudentRoster(int $universityId, array $filters = []): array
    {
        $rows = [];
        $fid = !empty($filters['faculty_id']) ? (int) $filters['faculty_id'] : null;
        foreach ($this->students->forUniversityWithStats($universityId) as $s) {
            if ($fid && (int) ($s['faculty_id'] ?? 0) !== $fid) {
                continue;
            }
            $rows[] = [
                $s['full_name'],
                $s['student_number'],
                $s['faculty'] ?? '',
                $s['department'] ?? '',
                $s['academic_year'] ?? '',
                (int) $s['projects_count'],
                (int) $s['published_count'],
                $s['account_status'],
            ];
        }
        return [['Student', 'Student No.', 'Faculty', 'Department', 'Year', 'Projects', 'Published', 'Account Status'], $rows];
    }

    private function universityProjectLog(int $universityId, array $filters = []): array
    {
        $rows = [];
        $fid = !empty($filters['faculty_id']) ? (int) $filters['faculty_id'] : null;
        $from = $this->validDate($filters['date_from'] ?? null);
        $to = $this->validDate($filters['date_to'] ?? null);
        foreach ($this->projects->forUniversityWithOwner($universityId) as $p) {
            if ($fid && (int) ($p['owner_faculty_id'] ?? 0) !== $fid) {
                continue;
            }
            $day = substr((string) ($p['created_at'] ?? ''), 0, 10);
            if (($from && $day < $from) || ($to && $day > $to)) {
                continue;
            }
            $rows[] = [
                $p['title_en'] ?: $p['title_ar'],
                $p['owner_name'],
                $p['owner_faculty'] ?? '',
                $p['status'],
                $p['category'] ?: '',
                $p['created_at'],
                $p['published_at'] ?: '',
            ];
        }
        return [['Title', 'Student', 'Faculty', 'Status', 'Category', 'Submitted', 'Published'], $rows];
    }

    private function validDate($d): ?string
    {
        return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : null;
    }

    private function platformUsageSummary(): array
    {
        $rows = [
            [ExportLocalizer::text('Total Users'), User::count()],
            [ExportLocalizer::text('Suspended Users'), User::where('status', 'suspended')->count()],
            [ExportLocalizer::text('Total Universities'), University::count()],
            [ExportLocalizer::text('Verified Universities'), University::where('verification_status', 'verified')->count()],
            [ExportLocalizer::text('Pending Universities'), University::where('verification_status', 'pending')->count()],
            [ExportLocalizer::text('Published Projects'), $this->projects->countByStatus('published')],
            [ExportLocalizer::text('Pending Approvals'), $this->projects->countByStatus('submitted')],
            [ExportLocalizer::text('Rejected Projects'), $this->projects->countByStatus('rejected')],
        ];
        return [['Metric', 'Value'], $rows];
    }

    private function universityOnboardingDigest(): array
    {
        $rows = [];
        foreach ($this->universities->allWithStats() as $u) {
            $rows[] = [
                $u['official_name_en'] ?: $u['official_name_ar'],
                $u['verification_status'],
                $u['city'] ?? '',
                $u['country'] ?? '',
                (int) $u['students_count'],
                (int) $u['projects_count'],
                $u['created_at'],
            ];
        }
        return [['University', 'Status', 'City', 'Country', 'Students', 'Projects', 'Joined'], $rows];
    }

    private function auditLogExport(): array
    {
        $rows = [];
        foreach ($this->auditLogs->recent(5000) as $log) {
            $rows[] = [
                $log['created_at'],
                $log['actor_name'] ?? 'System',
                $log['action'],
                $log['subject_type'] ? $log['subject_type'] . ' #' . $log['subject_id'] : '',
            ];
        }
        return [['Time', 'Actor', 'Action', 'Target'], $rows];
    }

    private function platformGrowthReport(): array
    {
        $rows = [];
        foreach ($this->users->monthlySignups(12) as $point) {
            $rows[] = [$point['month'], $point['total']];
        }
        return [['Month', 'New Users'], $rows];
    }
}
