<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateAiInsightsJob;
use App\Services\AIInsightsService;
use App\Services\AuditLogService;
use App\Services\Export\AiInsightsReportExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\AiInsightsRun;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * منقولة من app/Controllers/Api/DataAnalysisAiInsightsApiController.php
 * القديمة — بند 24 batch 5 (AI Insights، enhancement spec section 4).
 * سطح /api/v1/data-analysis/ai-insights واحد، بإعادة استخدام نفس نداءات
 * AIInsightsService::isAvailable()/latestCompleted()/latestAny()/
 * history()/generate() — محرك الـ AI analytics الحقيقي فوق مقاييس
 * المنصة الحية. نفس عقد "أبدًا مش مختلق": نداء AI غير مُعدّ أو فاشل
 * بيرجّع apiError حقيقي، أبدًا مش تقرير شكله مختلق.
 *
 * RBAC: uip.auth بيغطي الجروب؛ isDataAnalyst() بيتأكد كمان في كل ميثود
 * (data_analyst أو admin) — نفس قاعدة باقي كنترولرز DataAnalysis*.
 */
class DataAnalysisAiInsightsApiController extends Controller
{
    public function __construct(
        private AIInsightsService $insights,
        private AuditLogService $auditLog,
        private AiInsightsReportExporter $exporter
    ) {
    }

    /** GET /api/v1/data-analysis/ai-insights */
    public function index(Request $request): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal accounts can view AI Insights.', null, 403);
        }

        $latest = $this->insights->latestCompleted();
        $latestAny = $this->insights->latestAny();
        $run = AiInsightsRun::forApi();

        return $this->apiSuccess([
            'available'   => $this->insights->isAvailable(),
            'running'     => $run !== null, // a generation is queued/running in the background (see regenerate())
            'run'         => $run,          // {state: queued|running, seconds} — "queued" for a long time = no queue worker is running
            'latest'      => $latest,
            'result'      => $latest ? $this->decodeResult($latest['result_json'] ?? null) : null,
            'last_failed' => ($latestAny && $latestAny['status'] === 'failed') ? $latestAny : null,
            'history'     => $this->insights->history(50),
        ], 'AI Insights retrieved successfully.');
    }

    /** POST /api/v1/data-analysis/ai-insights/regenerate */
    public function regenerate(Request $request): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal accounts can regenerate AI Insights.', null, 403);
        }

        if (!$this->insights->isAvailable()) {
            return $this->apiError('AI provider is not configured yet — ask an admin to add an API key under Settings → AI.', null, 422);
        }

        $userId = (int) $request->attributes->get('uip_user_id');

        // Two calls to a slow model can take minutes — longer than the proxy in front of the API waits (that was the 504).
        // So answer right away and generate in a queue worker (`php artisan queue:work`); the page polls GET /ai-insights ('running').
        // The outcome (completed or failed) is always written to the history by AIInsightsService::generate().
        $runId = AiInsightsRun::begin($userId);
        if ($runId === null) {
            return $this->apiSuccess(['status' => 'running'], 'AI Insights generation is already running.', 202);
        }

        try {
            $job = new GenerateAiInsightsJob($userId, app()->getLocale(), $runId);
            if (config('ai.insights.run', 'queue') === 'after_response') {
                // fallback بدون worker (مش مضمون على Railway/proxy — الأفضل queue).
                dispatch($job)->afterResponse();
            } else {
                dispatch($job);
            }
        } catch (\Throwable $e) {
            AiInsightsRun::clear();
            return $this->apiError('Could not start AI Insights generation: ' . $e->getMessage(), null, 500);
        }

        return $this->apiSuccess(['status' => 'started'], 'AI Insights generation started.', 202);
    }

    /**
     * POST /api/v1/data-analysis/ai-insights/cancel — بيوقف التوليد الجاري.
     * بيمسح حالة التشغيلة فورًا (الواجهة تتحرر)، وبيشيل الـ job من الطابور لو لسه ماتاخدتش. لو الـ worker في نص نداء للموديل،
     * النداء بيخلص في الخلفية بس النتيجة بتتجاهل ومابتتسجلش (مفيش تقرير ولا صف فشل).
     */
    public function cancel(Request $request): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal accounts can stop AI Insights generation.', null, 403);
        }

        $was = AiInsightsRun::get();
        AiInsightsRun::clear();

        $removed = 0;
        try {
            if (config('queue.default') === 'database') {
                $removed = \Illuminate\Support\Facades\DB::connection(config('queue.connections.database.connection'))
                    ->table(config('queue.connections.database.table', 'jobs'))
                    ->whereNull('reserved_at')
                    ->where('payload', 'like', '%GenerateAiInsightsJob%')
                    ->delete();
            }
        } catch (\Throwable $e) {
            // مش مهم: الـ job لو اتنفّذت هتلاقي الحالة اتمسحت وتخرج من غير ما تعمل حاجة.
        }

        if ($was) {
            $this->auditLog->record($request->attributes->get('uip_user_id'), 'ai_insights.cancel', 'ai_insight_report', null, null, ['was' => $was['state'] ?? null, 'removed_from_queue' => $removed]);
        }

        return $this->apiSuccess(['cancelled' => $was !== null], $was ? 'AI Insights generation stopped.' : 'No generation is running.');
    }

    /**
     * GET /api/v1/data-analysis/ai-insights/export?format=pdf|docx|xlsx|csv|json|md&id=&lang=ar|en
     * بيصدّر تقرير واحد: الـ id لو اتبعت، وإلا آخر تقرير مكتمل. الفشل مش
     * بيتصدّر (مفيش نتيجة)، ومفيش أي محتوى بيتألّف — الملف مبني من result_json.
     */
    public function export(Request $request): JsonResponse|BinaryFileResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal accounts can export AI Insights.', null, 403);
        }

        $format = strtolower((string) $request->query('format', 'pdf'));
        if (!AiInsightsReportExporter::supports($format)) {
            return $this->apiError('Unsupported export format. Use one of: ' . implode(', ', array_keys(AiInsightsReportExporter::FORMATS)) . '.', null, 422);
        }

        $id = $request->query('id');
        $report = ($id !== null && $id !== '')
            ? (is_numeric($id) ? $this->insights->find((int) $id) : null)
            : $this->insights->latestCompleted();

        if (!$report) {
            return $this->apiError('AI Insights report not found.', null, 404);
        }
        if (($report['status'] ?? '') !== 'completed' || empty($report['result_json'])) {
            return $this->apiError('This generation attempt failed, so there is no report to export.', null, 422);
        }

        $lang = $request->query('lang') === 'ar' ? 'ar' : 'en';
        $userId = $request->attributes->get('uip_user_id');

        try {
            $path = $this->exporter->build($report, $format, $lang);
        } catch (\Throwable $e) {
            return $this->apiError('Could not build the export: ' . $e->getMessage(), null, 500);
        }

        $this->auditLog->record($userId, 'ai_insights.export', 'ai_insight_report', $report['id'], null, ['format' => $format]);

        $stamp = date('Ymd-His', strtotime((string) ($report['created_at'] ?? 'now')) ?: time());
        $filename = 'ai-insights-' . (int) $report['id'] . '-' . $stamp . '.' . $format;

        return \App\Support\SafeFile::download((string) $path, $filename, [
            'Content-Type'                  => AiInsightsReportExporter::FORMATS[$format],
            'Access-Control-Expose-Headers' => 'Content-Disposition',
        ], true);
    }

    /** DELETE /api/v1/data-analysis/ai-insights/{id} — يمسح تشغيلة واحدة من سجل التوليد. */
    public function destroy(Request $request, $id): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal accounts can delete AI Insights history.', null, 403);
        }

        $userId = $request->attributes->get('uip_user_id');
        $report = $this->insights->find((int) $id);
        if (!$report) {
            return $this->apiError('AI Insights report not found.', null, 404);
        }

        $this->insights->deleteByIds([(int) $id]);
        $this->auditLog->record($userId, 'ai_insights.delete', 'ai_insight_report', (int) $id, ['status' => $report['status'] ?? null], null);

        return $this->apiSuccess(['deleted' => 1], 'AI Insights entry deleted.');
    }

    /** POST /api/v1/data-analysis/ai-insights/delete-selected {ids:[...]} */
    public function destroySelected(Request $request): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal accounts can delete AI Insights history.', null, 403);
        }

        $ids = array_values(array_unique(array_map('intval', array_filter((array) $request->input('ids', []), 'is_numeric'))));
        if (!$ids) {
            return $this->apiError('No entries selected.', null, 422);
        }

        $count = $this->insights->deleteByIds($ids);
        $this->auditLog->record($request->attributes->get('uip_user_id'), 'ai_insights.delete_selected', 'ai_insight_report', null, null, ['ids' => $ids, 'deleted' => $count]);

        return $this->apiSuccess(['deleted' => $count], $count . ' entr' . ($count === 1 ? 'y' : 'ies') . ' deleted.');
    }

    /** POST /api/v1/data-analysis/ai-insights/delete-all — يفضّي سجل التوليد كله. */
    public function destroyAll(Request $request): JsonResponse
    {
        if (!$this->isDataAnalyst($request)) {
            return $this->apiError('Only Data Analysis Portal accounts can delete AI Insights history.', null, 403);
        }

        $count = $this->insights->deleteAll();
        $this->auditLog->record($request->attributes->get('uip_user_id'), 'ai_insights.delete_all', 'ai_insight_report', null, null, ['deleted' => $count]);

        return $this->apiSuccess(['deleted' => $count], 'AI Insights history cleared (' . $count . ').');
    }

    private function decodeResult(?string $json): ?array
    {
        if (!$json) {
            return null;
        }
        $decoded = json_decode($json, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function isDataAnalyst(Request $request): bool
    {
        return in_array($request->attributes->get('uip_role'), ['data_analyst', 'admin'], true);
    }
}
