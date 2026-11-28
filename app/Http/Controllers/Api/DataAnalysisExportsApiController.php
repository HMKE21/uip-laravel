<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Repositories\DataExportRepository;
use App\Repositories\ProjectRepository;
use App\Repositories\UniversityRepository;
use App\Services\AnalyticsService;
use App\Services\AuditLogService;
use App\Services\DataAnalysisExamsService;
use App\Services\DataAnalysisSectionExportService;
use App\Services\Export\ExportLocalizer;
use App\Services\Export\ExportFileBuilder;
use App\Services\ExportSchedulerService;
use App\Services\MailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * منقولة من app/Controllers/Api/DataAnalysisExportsApiController.php
 * القديمة — بند 24 batch 2 (Data Analysis Portal — Export Center،
 * enhancement spec section 7). سطح /api/v1/data-analysis/exports/* واحد
 * لتصديرات التحليلات (Export Data + Batch Export + Email Export +
 * Scheduled Exports)، بنفس الـ writers لكل نوع (CSV/XLSX/PDF) ونفس
 * نمط "اكتب على الديسك ثم سجّل" المتزامن اللي DataExportService بتعمله
 * (مفيش queue worker في المشروع ده).
 *
 * الكنترولر ده محتفظ بـ generateFile() بتاعته الخاصة (متطورة عن generateOne()
 * القديمة: بتدعم ملف مجمّع من أكتر من نوع) لمسار "Export Now" التزامني، بدل ما ينادي
 * DataExportService::generate() — نفس قرار DataExportService's docblock
 * بالظبط (السيرفيس إضافي لـ ExportSchedulerService، مش بديل لمنطق
 * الكنترولر). النتيجتين بيكتبوا نفس شكل الملفات وبيسجلوا في نفس الجدول.
 *
 * RBAC: uip.auth بيغطي الجروب؛ كل ميثود كمان بتتأكد data_analyst أو
 * admin — نفس قاعدة DataAnalysisSegmentsApiController. كل صف مربوط بـ
 * $request->attributes->get('uip_user_id') كمنشئ، عمرها مش قيمة جاية من
 * العميل.
 */
class DataAnalysisExportsApiController extends Controller
{
    private const ALLOWED_TYPES = [
        'platform_kpis', 'user_growth', 'category_distribution', 'university_leaderboard', 'full_platform_export',
        // نظام الامتحانات — الصفوف من DataAnalysisExamsService::exportRows (نفس أرقام Exam Analytics)
        'exam_overview', 'exam_scores_detail', 'student_exam_performance', 'exam_summary', 'doctor_exam_performance',
        // بند 2 — أقسام المشاريع والامتحانات العميقة والتفاعل (DataAnalysisSectionExportService)
        ...DataAnalysisSectionExportService::TYPE_KEYS,
    ];

    private const ALLOWED_FORMATS = ExportFileBuilder::FORMATS;

    private const TYPE_LABELS = [
        'platform_kpis'           => 'Platform KPIs',
        'user_growth'             => 'User Growth (12 months)',
        'category_distribution'   => 'Category Distribution',
        'university_leaderboard'  => 'University Leaderboard',
        'full_platform_export'    => 'Everything (Projects + Universities)',
        'exam_overview'            => 'Exam Overview (KPIs)',
        'exam_scores_detail'       => 'Exam Scores (every graded attempt)',
        'student_exam_performance' => 'Student Exam Performance',
        'exam_summary'             => 'Exams Summary (per exam)',
        'doctor_exam_performance'  => 'Doctors Exam Performance',
        ...DataAnalysisSectionExportService::LABELS,
    ];

    public function __construct(
        private DataExportRepository $exports,
        private AnalyticsService $analytics,
        private ProjectRepository $projects,
        private UniversityRepository $universities,
        private MailService $mail,
        private ExportSchedulerService $scheduler,
        private DataAnalysisExamsService $exams,
        private DataAnalysisSectionExportService $sections,
        private AuditLogService $auditLog
    ) {
    }

    /** GET /api/v1/data-analysis/exports — تصديرات المحلل + جدولاته (مع تاريخ التشغيل). */
    public function index(Request $request): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal staff can view exports.', null, 403);
        }

        $userId = $request->attributes->get('uip_user_id');

        $schedules = $this->scheduler->forCreator($userId);
        foreach ($schedules as &$schedule) {
            $schedule['history'] = $this->exports->forSchedule($schedule['id']);
        }
        unset($schedule);

        // كل صف بيرجع معاه types = الأنواع اللي جوه الملف (ملف مجمّع ممكن يحتوي أكتر من نوع).
        $rows = array_map(function ($row) {
            $row['types'] = $this->typesOfRow($row);
            return $row;
        }, $this->exports->forUser($userId, 50));

        return $this->apiSuccess([
            'exports'   => $rows,
            'schedules' => $schedules,
        ], 'Exports retrieved successfully.', 200, ['allowed_types' => self::ALLOWED_TYPES, 'allowed_formats' => self::ALLOWED_FORMATS, 'exam_types' => DataAnalysisExamsService::EXPORT_TYPES, 'section_types' => DataAnalysisSectionExportService::TYPE_KEYS]);
    }

    /**
     * POST /api/v1/data-analysis/exports — تصدير واحد أو أكتر.
     *
     *  - groups: [[type, type], [type], ...] — كل مجموعة = ملف واحد (ملف مجمّع لو فيها أكتر من نوع).
     *    من غيرها (export_type قديم) كل نوع بياخد ملف لوحده.
     *  - email_groups: [[0, 1], [2]] — أرقام الملفات (بترتيب groups) اللي تتبعت مع بعض في إيميل واحد.
     *    من غيرها كل الملفات في إيميل واحد لكل مستلم. الإيميل فيه رابط صفحة التصدير في الفرونت.
     */
    public function store(Request $request): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal staff can create an export.', null, 403);
        }

        $userId = $request->attributes->get('uip_user_id');

        $groups = $this->groupsFrom($request);

        $format = (string) $request->input('format', 'csv');
        if (!$groups || !in_array($format, self::ALLOWED_FORMATS, true)) {
            return $this->apiError('Unknown export type or format.', null, 422);
        }

        $recipients = [];
        $recipientInput = trim((string) $request->input('recipient_email', ''));
        if ($recipientInput !== '') {
            try {
                $recipients = $this->validateRecipients($recipientInput);
            } catch (\InvalidArgumentException $e) {
                return $this->apiError($e->getMessage(), null, 422);
            }
        }

        $emailGroups = $recipients ? $this->emailGroupsFrom($request, count($groups)) : [];
        $emailedIdx = array_flip(array_merge([], ...$emailGroups));

        $filters = $this->examFiltersFrom($request);

        $batchId = count($groups) > 1 ? bin2hex(random_bytes(8)) : null;
        $emailTo = $recipients ? implode(', ', $recipients) : null;
        $made = [];      // file index => ['id','label','format']
        $failCount = 0;
        $lastError = null;

        foreach ($groups as $i => $types) {
            try {
                $made[$i] = $this->generateFile($types, $format, $userId, isset($emailedIdx[$i]) ? $emailTo : null, $batchId, $filters);
            } catch (\Throwable $e) {
                $failCount++;
                $lastError = $e->getMessage();
            }
        }
        $successCount = count($made);

        // إيميل لكل مجموعة إيميل × مستلم، فيه الملفات اللي اتولّدت بنجاح بس.
        $emailsSent = 0;
        if ($recipients && $made) {
            $locale = ExportLocalizer::isArabic() ? 'ar' : 'en';
            foreach ($emailGroups as $fileIdxs) {
                $files = [];
                foreach ($fileIdxs as $idx) {
                    if (isset($made[$idx])) {
                        $files[] = $made[$idx];
                    }
                }
                if (!$files) {
                    continue;
                }
                $url = $this->mail->dataExportsPageUrl(array_column($files, 'id'));
                $payload = array_map(fn ($f) => ['label' => $f['label'], 'format' => $f['format'], 'file' => \App\Services\FileUploadService::absolutePath($f['path'])], $files);
                foreach ($recipients as $address) {
                    try {
                        $this->mail->sendDataExportBundleReady($address, $payload, $url, $locale);
                        $emailsSent++;
                    } catch (\Throwable $e) {
                        $lastError = $e->getMessage();
                    }
                }
            }
        }

        $data = ['success_count' => $successCount, 'batch_id' => $batchId, 'ids' => array_column($made, 'id'), 'emails_sent' => $emailsSent];

        if ($failCount === 0) {
            return $this->apiSuccess($data, $successCount > 1
                ? "{$successCount} exports ready for download."
                : 'Export ready for download.', 201);
        }

        if ($successCount > 0) {
            return $this->apiSuccess(
                $data + ['fail_count' => $failCount],
                "{$successCount} export(s) succeeded, {$failCount} failed. Check the history for details.",
                207
            );
        }

        return $this->apiError('Export failed.' . ($lastError ? ' ' . $lastError : ''), null, 422);
    }

    /**
     * بتولّد ملف واحد (جدول واحد أو أكتر في نفس الملف)، تسجله في data_exports.
     * الإيميلات بتتبعت بعد كده من store() حسب تجميع الإيميلات. بترمي استثناء عند الفشل.
     *
     * @param string[] $types
     * @return array{id:int,label:string,format:string,path:string}
     */
    private function generateFile(array $types, string $format, $userId, ?string $emailTo, ?string $batchId, array $filters = []): array
    {
        $combined = count($types) > 1;
        $anySensitive = false;
        $anyExam = false;
        foreach ($types as $t) {
            $isExam = in_array($t, DataAnalysisExamsService::EXPORT_TYPES, true);
            $anyExam = $anyExam || $isExam;
            $anySensitive = $anySensitive || $isExam || DataAnalysisSectionExportService::handles($t);
        }

        $storedFilters = $anySensitive ? $filters : [];
        if ($combined) {
            $storedFilters['_types'] = $types;
        }

        $export = $this->exports->create([
            'user_id'     => $userId,
            'export_type' => $combined ? 'combined' : $types[0],
            'format'      => $format,
            'filters'     => $storedFilters,
            'status'      => 'pending',
            'email_to'    => $emailTo,
            'batch_id'    => $batchId,
        ]);

        // لغة الملف جاية من اختيار المستخدم (lang في الريكوست) — بتترجم العنوان وأسماء الأعمدة فقط.
        $ar = ExportLocalizer::isArabic();
        $tables = $this->buildTables($types, $filters);
        $title = $combined ? ExportLocalizer::text('Combined Export') : $tables[0]['title'];

        $dir = \App\Services\FileUploadService::diskDir(rtrim((string) config('upload.paths.reports', 'uploads/reports'), '/')); // خاص: خارج public/
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not prepare the exports folder.');
        }

        $filename = 'export_' . ($combined ? 'combined' : $types[0]) . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes($anySensitive || $combined ? 16 : 4)) . '.' . $format;
        $fullPath = $dir . '/' . $filename;

        ExportFileBuilder::writeMulti($format, $fullPath, $title, $tables, $ar);

        $relativePath = rtrim(config('upload.paths.reports', 'uploads/reports'), '/') . '/' . $filename;
        $this->exports->markCompleted($export->id, $relativePath);

        if ($anySensitive) {
            // بيانات طلاب (أسماء/إيميلات/درجات) — بنسجّل كل تصدير في الـ audit log.
            $this->auditLog->record($userId, $anyExam ? 'data_analysis.exam_exported' : 'data_analysis.section_exported', 'data_export', $export->id, null, [
                'export_type' => $combined ? 'combined' : $types[0],
                'types'       => $types,
                'format'      => $format,
                'filters'     => $filters,
                'emailed_to'  => $emailTo,
            ]);
        }

        return ['id' => (int) $export->id, 'label' => $combined ? $title . ' (' . count($types) . ')' : $title, 'format' => $format, 'path' => $relativePath];
    }

    /**
     * جداول الملف: لكل نوع [title(مترجم), header(مترجم), rows]. الفلاتر بتتطبق على تصديرات الامتحانات
     * والأقسام العميقة بس.
     *
     * @param string[] $types
     * @return array<int,array{title:string,header:array,rows:array}>
     */
    private function buildTables(array $types, array $filters): array
    {
        $tables = [];
        foreach ($types as $type) {
            $isFiltered = in_array($type, DataAnalysisExamsService::EXPORT_TYPES, true) || DataAnalysisSectionExportService::handles($type);
            [$header, $rows] = $this->buildRows($type, $isFiltered ? $filters : []);
            $tables[] = [
                'title'  => ExportLocalizer::text(self::TYPE_LABELS[$type] ?? $type),
                'header' => ExportLocalizer::headers($header),
                'rows'   => $rows,
            ];
        }
        return $tables;
    }

    /**
     * مجموعات الملفات من الريكوست: groups (array أو JSON string) أو export_type القديم (كل نوع لوحده).
     * أنواع غير معروفة بتتشال، والنوع ما بيتكررش بين الملفات، والمجموعات الفاضية بتتشال.
     *
     * @return array<int,string[]>
     */
    private function groupsFrom(Request $request): array
    {
        $raw = $request->input('groups');
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (!is_array($raw) || !$raw) {
            $legacy = $request->input('export_type', []);
            $legacy = is_array($legacy) ? $legacy : [$legacy];
            $raw = array_map(fn ($t) => [$t], $legacy);
        }

        $seen = [];
        $groups = [];
        foreach ($raw as $group) {
            $group = is_array($group) ? $group : [$group];
            $clean = [];
            foreach ($group as $type) {
                if (is_string($type) && in_array($type, self::ALLOWED_TYPES, true) && !isset($seen[$type])) {
                    $seen[$type] = true;
                    $clean[] = $type;
                }
            }
            if ($clean) {
                $groups[] = $clean;
            }
        }

        return array_slice($groups, 0, 40);
    }

    /**
     * تجميع الإيميلات: email_groups = [[fileIdx,...], ...]. مفيش تجميع = إيميل واحد فيه كل الملفات.
     *
     * @return array<int,int[]>
     */
    private function emailGroupsFrom(Request $request, int $fileCount): array
    {
        $all = range(0, $fileCount - 1);
        $raw = $request->input('email_groups');
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (!is_array($raw) || !$raw) {
            return [$all];
        }

        $seen = [];
        $out = [];
        foreach ($raw as $group) {
            $clean = [];
            foreach ((array) $group as $idx) {
                if (is_numeric($idx) && (int) $idx >= 0 && (int) $idx < $fileCount && !isset($seen[(int) $idx])) {
                    $seen[(int) $idx] = true;
                    $clean[] = (int) $idx;
                }
            }
            if ($clean) {
                $out[] = $clean;
            }
        }

        return $out ?: [$all];
    }

    /** @return string[] الأنواع جوه ملف مسجّل (ملف مجمّع بيخزنها في filters._types). */
    private function typesOfRow(array $row): array
    {
        $filters = $row['filters'] ?? null;
        if (is_string($filters)) {
            $filters = json_decode($filters, true);
        }
        if (is_array($filters) && !empty($filters['_types']) && is_array($filters['_types'])) {
            return array_values(array_filter($filters['_types'], 'is_string'));
        }
        return [(string) ($row['export_type'] ?? '')];
    }

    /**
     * بتتحقق من قائمة (ممكن تكون مفصولة بفواصل) عناوين مستلمين — عنوان
     * واحد على الأقل، لحد 10، كل عنوان صحيح الصياغة.
     * @return string[]
     * @throws \InvalidArgumentException
     */
    private function validateRecipients(string $recipientEmail): array
    {
        $addresses = array_values(array_unique(array_filter(array_map('trim', explode(',', $recipientEmail)))));
        if (!$addresses) {
            throw new \InvalidArgumentException('Please provide at least one recipient email.');
        }
        if (count($addresses) > 10) {
            throw new \InvalidArgumentException('An export can be emailed to at most 10 recipients.');
        }
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException("\"{$address}\" is not a valid email address.");
            }
        }
        return $addresses;
    }


    /**
     * GET /api/v1/data-analysis/exports/{id}/preview — أول PREVIEW_ROWS صف
     * من بيانات التصدير (للمعاينة في الموقع قبل التحميل). بيتبني من نفس
     * buildRows بتاع التصدير نفسه، فمعتمدش على قراءة CSV/XLSX/PDF.
     */
    private const PREVIEW_ROWS = 200;

    public function preview(Request $request, $id): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal staff can preview an export.', null, 403);
        }

        $userId = $request->attributes->get('uip_user_id');
        $export = $this->exports->findOwned($id, $userId);
        if (!$export) {
            return $this->apiError('Export not found.', null, 404);
        }

        $types = array_values(array_filter($this->typesOfRow($export->getAttributes()), fn ($t) => in_array($t, self::ALLOWED_TYPES, true)));
        if (!$types) {
            return $this->apiError('Unknown export type.', null, 422);
        }

        $savedFilters = is_string($export->filters) ? (json_decode($export->filters, true) ?: []) : (is_array($export->filters) ? $export->filters : []);
        $tables = $this->buildTables($types, $this->sanitizeExamFilters($savedFilters));
        $first = $tables[0];
        $total = count($first['rows']);

        return $this->apiSuccess([
            'id'        => $export->id,
            'type'      => $types[0],
            'types'     => $types,
            'label'     => count($types) > 1 ? ExportLocalizer::text('Combined Export') : $first['title'],
            'format'    => $export->format,
            'header'    => array_values($first['header']),
            'rows'      => array_map('array_values', array_slice($first['rows'], 0, self::PREVIEW_ROWS)),
            'total'     => $total,
            'truncated' => $total > self::PREVIEW_ROWS,
            'tables'    => array_map(fn ($t) => [
                'title'     => $t['title'],
                'header'    => array_values($t['header']),
                'rows'      => array_map('array_values', array_slice($t['rows'], 0, self::PREVIEW_ROWS)),
                'total'     => count($t['rows']),
                'truncated' => count($t['rows']) > self::PREVIEW_ROWS,
            ], $tables),
        ], 'Preview retrieved successfully.');
    }

    /**
     * GET /api/v1/data-analysis/exports/preview-file — معاينة *قبل* الإنشاء: بتكتب
     * نفس الملف (نفس الأنواع/الصيغة/اللغة/الفلاتر) في مسار مؤقت وتبعته،
     * من غير ما تسجّل صف في data_exports ولا تبعت إيميل. الفرونت بيعرضه
     * في نفس نافذة المعاينة المستخدمة في باقي المنصة.
     *
     * groups (JSON) + index = معاينة الملف رقم index من الخطة (ملف مجمّع لو فيه أكتر من نوع).
     * export_type (نوع واحد) لسه مدعوم.
     */
    public function previewFile(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal staff can preview an export.', null, 403);
        }

        $format = (string) $request->input('format', 'csv');
        $groups = $this->groupsFrom($request);
        $index = max(0, (int) $request->input('index', 0));
        if (!$groups || !isset($groups[$index]) || !in_array($format, self::ALLOWED_FORMATS, true)) {
            return $this->apiError('Unknown export type or format.', null, 422);
        }
        $types = $groups[$index];

        $rawFilters = $request->input('filters', []);
        if (is_string($rawFilters)) {
            $rawFilters = json_decode($rawFilters, true) ?: [];
        }
        $filters = $this->sanitizeExamFilters(is_array($rawFilters) ? $rawFilters : []);

        try {
            $ar = ExportLocalizer::isArabic();
            $tables = $this->buildTables($types, $filters);
            $title = count($types) > 1 ? ExportLocalizer::text('Combined Export') : $tables[0]['title'];

            $dir = storage_path('app/tmp-reports');
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException('Could not prepare the preview folder.');
            }
            $path = $dir . '/preview_' . (count($types) > 1 ? 'combined' : $types[0]) . '_' . bin2hex(random_bytes(6)) . '.' . $format;
            ExportFileBuilder::writeMulti($format, $path, $title, $tables, $ar);
        } catch (\Throwable $e) {
            return $this->apiError('Could not build the preview.', null, 422);
        }

        return response()->file($path, ['Content-Type' => ExportFileBuilder::mime($format)])->deleteFileAfterSend(true);
    }

    /** DELETE /api/v1/data-analysis/exports/{id} */
    public function destroy(Request $request, $id): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal staff can delete an export.', null, 403);
        }

        $userId = $request->attributes->get('uip_user_id');
        $export = $this->exports->findOwned($id, $userId);
        if (!$export) {
            return $this->apiError('Export not found.', null, 404);
        }

        $this->unlinkExportFile($export->file_path);
        $this->exports->delete($export->id, $userId);

        return $this->apiSuccess(null, 'Export deleted.');
    }

    /** POST /api/v1/data-analysis/exports/delete-selected */
    public function destroySelected(Request $request): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal staff can delete exports.', null, 403);
        }

        $userId = $request->attributes->get('uip_user_id');
        $ids = (array) $request->input('ids', []);
        $ids = array_values(array_filter($ids, fn ($id) => is_numeric($id)));

        if (!$ids) {
            return $this->apiError('No exports selected.', null, 422);
        }

        $rows = $this->exports->forUserByIds($userId, $ids);
        foreach ($rows as $row) {
            $this->unlinkExportFile($row['file_path'] ?? null);
        }

        $count = $this->exports->deleteByIds($ids, $userId);

        return $this->apiSuccess(['deleted' => $count], $count . ' export(s) deleted.');
    }

    /** POST /api/v1/data-analysis/exports/delete-all */
    public function destroyAll(Request $request): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal staff can delete exports.', null, 403);
        }

        $userId = $request->attributes->get('uip_user_id');
        $rows = $this->exports->forUser($userId, 1000);
        foreach ($rows as $row) {
            $this->unlinkExportFile($row['file_path'] ?? null);
        }

        $count = $this->exports->deleteAllForUser($userId);

        return $this->apiSuccess(['deleted' => $count], 'All exports deleted (' . $count . ').');
    }

    /** POST /api/v1/data-analysis/exports/schedules */
    public function scheduleCreate(Request $request): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal staff can schedule an export.', null, 403);
        }

        $type = (string) $request->input('export_type', '');
        $frequency = (string) $request->input('frequency', '');
        $format = (string) $request->input('format', 'csv');
        $recipientEmail = (string) $request->input('recipient_email', '');
        $customIntervalDays = $request->input('custom_interval_days');
        $customIntervalDays = $customIntervalDays !== null && $customIntervalDays !== '' ? (int) $customIntervalDays : null;

        try {
            $this->scheduler->create($type, $frequency, $recipientEmail, $request->attributes->get('uip_user_id'), $format, $customIntervalDays);
            return $this->apiSuccess(null, 'Schedule created.', 201);
        } catch (\InvalidArgumentException $e) {
            return $this->apiError($e->getMessage(), null, 422);
        }
    }

    /** PATCH /api/v1/data-analysis/exports/schedules/{id} */
    public function scheduleUpdate(Request $request, $id): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal staff can update a schedule.', null, 403);
        }

        $frequency = (string) $request->input('frequency', '');
        $format = (string) $request->input('format', 'csv');
        $recipientEmail = (string) $request->input('recipient_email', '');
        $customIntervalDays = $request->input('custom_interval_days');
        $customIntervalDays = $customIntervalDays !== null && $customIntervalDays !== '' ? (int) $customIntervalDays : null;

        $ok = $this->scheduler->updateOwnedByCreator($id, $request->attributes->get('uip_user_id'), $frequency, $recipientEmail, $format, $customIntervalDays);

        return $ok
            ? $this->apiSuccess(null, 'Schedule updated.')
            : $this->apiError('Could not update that schedule.', null, 422);
    }

    /** POST /api/v1/data-analysis/exports/schedules/{id}/toggle */
    public function scheduleToggle(Request $request, $id): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal staff can toggle a schedule.', null, 403);
        }

        $ok = $this->scheduler->toggleOwnedByCreator($id, $request->attributes->get('uip_user_id'));

        return $ok
            ? $this->apiSuccess(null, 'Schedule updated.')
            : $this->apiError('Could not update that schedule.', null, 422);
    }

    /** DELETE /api/v1/data-analysis/exports/schedules/{id} */
    public function scheduleDelete(Request $request, $id): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal staff can delete a schedule.', null, 403);
        }

        $ok = $this->scheduler->deleteOwnedByCreator($id, $request->attributes->get('uip_user_id'));

        return $ok
            ? $this->apiSuccess(null, 'Schedule deleted.')
            : $this->apiError('Could not delete that schedule.', null, 422);
    }

    /** POST /api/v1/data-analysis/exports/schedules/{id}/run-now */
    public function scheduleRunNow(Request $request, $id): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal staff can run a schedule.', null, 403);
        }

        $ok = $this->scheduler->runNowOwnedByCreator($id, $request->attributes->get('uip_user_id'));

        return $ok
            ? $this->apiSuccess(null, 'Schedule run.')
            : $this->apiError('Could not run that schedule.', null, 422);
    }

    // -- helpers --------------------------------------------------------------

    /** فلاتر تصديرات الامتحانات من body الطلب: filters = {university_id, faculty_id, course_id, exam_type, from, to}. */
    private function examFiltersFrom(Request $request): array
    {
        $raw = $request->input('filters', []);
        return $this->sanitizeExamFilters(is_array($raw) ? $raw : []);
    }

    /** نفس تنضيف DataAnalysisExamsApiController::filtersFrom — القيم بترجع null لو مش صالحة. */
    private function sanitizeExamFilters(array $in): array
    {
        $date = fn ($v) => (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) ? $v : null;
        $examType = $in['exam_type'] ?? null;

        return [
            'university_id' => (int) ($in['university_id'] ?? 0) ?: null,
            'faculty_id'    => (int) ($in['faculty_id'] ?? 0) ?: null,
            'course_id'     => (int) ($in['course_id'] ?? 0) ?: null,
            'exam_type'     => (is_string($examType) && preg_match('/^[a-z_]{1,20}$/', $examType)) ? $examType : null,
            'from'          => $date($in['from'] ?? null),
            'to'            => $date($in['to'] ?? null),
        ];
    }

    private function isDataAnalyst(Request $request): bool
    {
        // 'admin' متضمنة: نفس قاعدة DataAnalysisSegmentsApiController.
        return in_array($request->attributes->get('uip_role'), ['data_analyst', 'admin'], true);
    }

    /** تنظيف ديسك best-effort — ملف مفقود/متمسوح قبل كده عمره ميوقفش حذف صف قاعدة البيانات. */
    private function unlinkExportFile(?string $relativePath): void
    {
        if (!$relativePath) {
            return;
        }
        app(\App\Services\FileUploadService::class)->delete($relativePath); // خاص + أي نسخة قديمة في public/
    }

    /** @return array{0:string[],1:array<int,array<int,mixed>>} */
    private function buildRows(string $type, array $filters = []): array
    {
        if (in_array($type, DataAnalysisExamsService::EXPORT_TYPES, true)) {
            return $this->exams->exportRows($type, $filters);
        }
        if (DataAnalysisSectionExportService::handles($type)) {
            return $this->sections->rows($type, $filters);
        }

        switch ($type) {
            case 'platform_kpis':
                $overview = $this->analytics->platformOverview();
                $rows = [];
                foreach ($overview as $metric => $value) {
                    $rows[] = [$metric, $value];
                }
                return [['metric', 'value'], $rows];

            case 'user_growth':
                $series = $this->analytics->userGrowthSeries(12);
                $rows = array_map(fn ($p) => [$p['label']['en'] ?? $p['label'], $p['value']], $series);
                return [['month', 'new_users'], $rows];

            case 'category_distribution':
                $dist = $this->analytics->categoryDistribution(20);
                $rows = array_map(fn ($p) => [$p['label']['en'] ?? $p['label'], $p['value']], $dist);
                return [['category', 'projects'], $rows];

            case 'university_leaderboard':
                $board = $this->analytics->universityLeaderboard(50);
                $rows = array_map(fn ($u) => [$u['university']['en'] ?? $u['university'], $u['projects']], $board);
                return [['university', 'projects'], $rows];

            case 'full_platform_export':
                return $this->buildFullPlatformRows();

            default:
                return [[], []];
        }
    }

    /**
     * تصدير "الكل" المجمّع: كل مشروع وشركة وجامعة على المنصة في ملف
     * واحد. الجداول التلاتة شكلها مختلف، فالصفوف بتتشارك مجموعة أعمدة
     * موحدة (Type/Name/Category-Country/Owner-Stats/Status/Created At) بدل
     * ما تتلزق كجداول منفصلة مش قابلة للمحاذاة.
     * @return array{0:string[],1:array<int,array<int,mixed>>}
     */
    private function buildFullPlatformRows(): array
    {
        $rows = [];

        foreach ($this->projects->allWithOwners() as $p) {
            $rows[] = [
                'project',
                $p['title_en'] ?: $p['title_ar'],
                $p['category'] ?? '',
                $p['owner_name'] ?? '',
                $p['status'] ?? '',
                $p['created_at'] ?? '',
            ];
        }

        foreach ($this->universities->allWithStats() as $u) {
            $rows[] = [
                'university',
                $u['official_name_en'] ?: $u['official_name_ar'],
                $u['country'] ?? '',
                $u['students_count'] . ' students / ' . $u['projects_count'] . ' projects',
                $u['verification_status'] ?? '',
                $u['created_at'] ?? '',
            ];
        }

        return [['Type', 'Name', 'Category / Country', 'Owner / Stats', 'Status', 'Created At'], $rows];
    }
}
