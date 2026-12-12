<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Repositories\SupervisorRepository;
use App\Services\Export\ExportFileBuilder;
use App\Services\SupervisorReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * تقارير المشرف وتصديرها — الدفعة 5.
 *
 *   GET /api/v1/supervisor/reports                       الكتالوج (الداتاسيتس + الصيغ + can.preview/can.export)
 *   GET /api/v1/supervisor/reports/{dataset}             معاينة JSON (header + rows) — صلاحية view_reports
 *   GET /api/v1/supervisor/reports/{dataset}/export      تنزيل ملف — صلاحية export_data
 *
 * Query مشتركة: status (حالة المشروع)، project (uuid)، from/to (YYYY-MM-DD)، lang (ar|en).
 * التصدير: format من ExportFileBuilder::FORMATS (pdf/docx/xlsx/csv/json/html/md/txt/xml)، dataset=all = ملف مجمّع.
 *
 * النطاق والصلاحيات بتتحسب على كل مشروع/طالب بالذات جوّه SupervisorReportService (نفس منطق الدفعة 1) —
 * user id بييجي من التوكن بس. الملف مؤقت ومبيتخزّنش (deleteFileAfterSend).
 */
class SupervisorReportsApiController extends Controller
{
    private const STATUSES = ['draft', 'submitted', 'under_review', 'approved', 'published', 'rejected'];

    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorReportService $reports
    ) {
    }

    /** GET /api/v1/supervisor/reports */
    public function catalog(Request $request)
    {
        [$error, $supervisor, $userId] = $this->resolve($request);
        if ($error) {
            return $error;
        }

        return $this->apiSuccess([
            'datasets'     => $this->reports->catalog(),
            'formats'      => ExportFileBuilder::FORMATS,
            'statuses'     => self::STATUSES,
            'preview_limit' => SupervisorReportService::PREVIEW_LIMIT,
            'can'          => [
                'preview' => $this->reports->hasPermission($supervisor, $userId, 'view_reports'),
                'export'  => $this->reports->hasPermission($supervisor, $userId, 'export_data'),
            ],
        ], 'Supervisor reports catalog retrieved successfully.');
    }

    /** GET /api/v1/supervisor/reports/{dataset} */
    public function preview(Request $request, string $dataset)
    {
        [$error, $supervisor, $userId] = $this->resolve($request);
        if ($error) {
            return $error;
        }
        if (!in_array($dataset, SupervisorReportService::DATASETS, true)) {
            return $this->apiError('Unknown dataset.', ['dataset' => ['Must be one of ' . implode(', ', SupervisorReportService::DATASETS) . '.']], 422);
        }
        if (!$this->reports->hasPermission($supervisor, $userId, 'view_reports')) {
            return $this->apiError('You do not have permission to view reports.', null, 403);
        }

        [$filters, $filterError] = $this->filters($request);
        if ($filterError) {
            return $filterError;
        }

        $lang = $this->lang($request);
        $limit = SupervisorReportService::PREVIEW_LIMIT;

        try {
            $data = $this->reports->dataset($supervisor, $userId, $dataset, $filters, 'view_reports', $lang, $limit + 1);
        } catch (\Throwable $e) {
            report($e);
            return $this->apiError('Could not build the report.', null, 422);
        }

        $truncated = count($data['rows']) > $limit;

        return $this->apiSuccess([
            'dataset'   => $dataset,
            'title'     => $data['title'],
            'header'    => $data['header'],
            'rows'      => array_slice($data['rows'], 0, $limit),
            'count'     => min(count($data['rows']), $limit),
            'truncated' => $truncated,
            'filters'   => $filters,
            'lang'      => $lang,
        ], 'Supervisor report retrieved successfully.');
    }

    /** GET /api/v1/supervisor/reports/{dataset}/export */
    public function export(Request $request, string $dataset)
    {
        [$error, $supervisor, $userId] = $this->resolve($request);
        if ($error) {
            return $error;
        }

        $format = strtolower((string) $request->input('format', 'csv'));
        if (!in_array($dataset, SupervisorReportService::EXPORT_DATASETS, true)) {
            return $this->apiError('Unknown dataset.', ['dataset' => ['Must be one of ' . implode(', ', SupervisorReportService::EXPORT_DATASETS) . '.']], 422);
        }
        if (!ExportFileBuilder::supports($format)) {
            return $this->apiError('Unknown export format.', ['format' => ['Must be one of ' . implode(', ', ExportFileBuilder::FORMATS) . '.']], 422);
        }
        if (!$this->reports->hasPermission($supervisor, $userId, 'export_data')) {
            return $this->apiError('You do not have permission to export data.', null, 403);
        }

        [$filters, $filterError] = $this->filters($request);
        if ($filterError) {
            return $filterError;
        }

        $lang = $this->lang($request);
        $rtl = $lang === 'ar';
        $previous = app()->getLocale();
        $dir = storage_path('app/tmp-reports');
        $path = $dir . '/supervisor_' . $dataset . '_' . bin2hex(random_bytes(6)) . '.' . $format;

        try {
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException('Could not prepare the export folder.');
            }
            app()->setLocale($lang);

            if ($dataset === 'all') {
                $tables = $this->reports->all($supervisor, $userId, $filters, 'export_data', $lang, SupervisorReportService::EXPORT_LIMIT);
                $title = $rtl ? 'التقرير المجمّع للمشرف' : 'Supervisor Combined Report';
                ExportFileBuilder::writeMulti($format, $path, $title, $tables, $rtl);
            } else {
                $data = $this->reports->dataset($supervisor, $userId, $dataset, $filters, 'export_data', $lang, SupervisorReportService::EXPORT_LIMIT);
                ExportFileBuilder::write($format, $path, $data['title'], $data['header'], $data['rows'], $rtl);
            }
        } catch (\Throwable $e) {
            report($e);
            @is_file($path) && @unlink($path);
            return $this->apiError('Could not build the export.', null, 422);
        } finally {
            app()->setLocale($previous);
        }

        Log::info('supervisor.report.export', ['user_id' => $userId, 'dataset' => $dataset, 'format' => $format, 'filters' => $filters]);

        return response()->download($path, 'supervisor-' . $dataset . '-' . date('Y-m-d') . '.' . $format, ['Content-Type' => ExportFileBuilder::mime($format)])->deleteFileAfterSend(true);
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{0:mixed,1:?object,2:int} [errorResponse, supervisor, userId] */
    private function resolve(Request $request): array
    {
        if ($request->attributes->get('uip_role') !== 'supervisor') {
            return [$this->apiError('Only supervisor accounts can access this page.', null, 403), null, 0];
        }
        $userId = (int) $request->attributes->get('uip_user_id');
        $supervisor = $this->supervisors->findActiveByUserId($userId);
        if (!$supervisor) {
            return [$this->apiError('Supervisor not found.', null, 404), null, $userId];
        }
        return [null, $supervisor, $userId];
    }

    /** @return array{0:array<string,?string>,1:mixed} [filters, errorResponse] */
    private function filters(Request $request): array
    {
        $status = $request->input('status');
        $project = $request->input('project');
        $from = $request->input('from');
        $to = $request->input('to');

        $errors = [];
        if ($status !== null && $status !== '' && !in_array($status, self::STATUSES, true)) {
            $errors['status'] = ['Must be one of ' . implode(', ', self::STATUSES) . '.'];
        }
        foreach (['from' => $from, 'to' => $to] as $key => $value) {
            if ($value !== null && $value !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
                $errors[$key] = ['Must be a date in YYYY-MM-DD format.'];
            }
        }
        if ($from && $to && (string) $from > (string) $to) {
            $errors['to'] = ['Must be on or after the from date.'];
        }
        if ($project !== null && $project !== '' && !preg_match('/^[0-9a-fA-F-]{8,64}$/', (string) $project)) {
            $errors['project'] = ['Invalid project id.'];
        }
        if ($errors) {
            return [[], $this->apiError('Invalid filters.', $errors, 422)];
        }

        return [[
            'status'  => $status !== '' ? $status : null,
            'project' => $project !== '' ? $project : null,
            'from'    => $from !== '' ? $from : null,
            'to'      => $to !== '' ? $to : null,
        ], null];
    }

    private function lang(Request $request): string
    {
        return (string) ($request->input('lang') ?: $request->header('X-Locale', 'en')) === 'ar' ? 'ar' : 'en';
    }
}
