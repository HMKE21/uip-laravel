<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\DeenReimportJob;
use App\Services\AuditLogService;
use App\Services\Deen\DeenContentVersions;
use App\Services\Deen\DeenRecitationModels;
use App\Services\Deen\DeenReimport;
use App\Services\Deen\DeenReviewException;
use App\Services\Deen\DeenReviewService;
use App\Services\Deen\DeenSourcesReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * قسم الدين — بند 4: إدارة المحتوى. /api/v1/deen/admin/*
 *
 * القراءة: deen.manage أو deen.review (نفس مجموعة admin). التنفيذ (لقطة، إعادة استيراد، فحص بصمات الموديلات): deen.manage (محدّدة على الـ routes).
 * المعاينة (GET sources/{key}/preview) موجودة من F3 في DeenAdminController وبتغطي كل المجالات.
 */
class DeenContentAdminController extends Controller
{
    public function __construct(
        private DeenContentVersions $versions,
        private DeenReimport $reimport,
        private DeenSourcesReport $report,
        private DeenRecitationModels $models,
        private AuditLogService $audit
    ) {
    }

    private function fail(DeenReviewException $e): JsonResponse
    {
        return $this->apiError($e->getMessage(), ['code' => $e->errorCode], $e->httpStatus);
    }

    private function reviewReady(): ?JsonResponse
    {
        if (!DeenReviewService::tablesReady()) {
            return $this->apiError('Review tables are missing. Run php artisan migrate.', ['code' => 'deen_review_not_ready'], 503);
        }

        return null;
    }

    private function versionsReady(): ?JsonResponse
    {
        if (!DeenContentVersions::tableReady()) {
            return $this->apiError('Versions table is missing. Run php artisan migrate.', ['code' => 'deen_versions_not_ready'], 503);
        }

        return $this->reviewReady();
    }

    private function actor(Request $request): ?int
    {
        return (int) $request->attributes->get('uip_user_id') ?: null;
    }

    private function sourceExists(string $key): bool
    {
        return DeenContentVersions::validKey($key) && DB::table('deen_content_sources')->where('source_key', $key)->exists();
    }

    // ------------------------------------------------------------------ versions

    /** GET sources/{key}/versions */
    public function versions(Request $request, string $key): JsonResponse
    {
        if ($r = $this->reviewReady()) {
            return $r;
        }
        if (!$this->sourceExists($key)) {
            return $this->apiError('Content source not found.', ['code' => 'source_not_found'], 404);
        }

        return $this->apiSuccess($this->versions->list($key))->header('Cache-Control', 'no-store');
    }

    /** GET sources/{key}/compare?a=<sha-prefix|current>&b=<sha-prefix|current> */
    public function compare(Request $request, string $key): JsonResponse
    {
        if ($r = $this->versionsReady()) {
            return $r;
        }
        $a = $request->query('a');
        $b = $request->query('b', 'current');
        if (!is_string($a) || !is_string($b) || $a === '') {
            return $this->apiError('Both versions are required.', ['a' => ['required'], 'b' => ['required']], 422);
        }
        try {
            return $this->apiSuccess($this->versions->compare($key, $a, $b))->header('Cache-Control', 'no-store');
        } catch (DeenReviewException $e) {
            return $this->fail($e);
        }
    }

    /** POST sources/{key}/snapshot — لقطة من المحتوى الحالي (مفيد قبل أي استيراد من الطرفية). */
    public function snapshot(Request $request, string $key): JsonResponse
    {
        if ($r = $this->versionsReady()) {
            return $r;
        }
        if (!$this->sourceExists($key)) {
            return $this->apiError('Content source not found.', ['code' => 'source_not_found'], 404);
        }
        $snap = $this->versions->capture($key, 'snapshot', $this->actor($request));
        if ($snap === null) {
            return $this->apiError('This source has no content fingerprint yet; import it first.', ['code' => 'content_missing'], 422);
        }
        $this->audit->record($this->actor($request), 'deen.source.snapshot', 'deen_source', null, null, ['source' => $key, 'sha256' => $snap['sha256']], $request->ip());

        return $this->apiSuccess($snap, 'OK');
    }

    // ------------------------------------------------------------------ reimport

    /** GET sources/{key}/reimport-plan — إيه اللي هيحصل لو ضغط إعادة الاستيراد (من غير تنفيذ). */
    public function reimportPlan(Request $request, string $key): JsonResponse
    {
        if ($r = $this->reviewReady()) {
            return $r;
        }
        if (!$this->sourceExists($key)) {
            return $this->apiError('Content source not found.', ['code' => 'source_not_found'], 404);
        }
        $plan = DeenReimport::plan($key);
        $running = DeenReimport::tableReady()
            ? DB::table(DeenReimport::T)->whereIn('status', ['queued', 'running'])->orderByDesc('id')->first(['id', 'source_key', 'status'])
            : null;

        return $this->apiSuccess([
            'supported'       => $plan !== null,
            'command'         => $plan ? DeenReimport::commandLine($plan) : null,
            'scope'           => $plan['scope'] ?? null,          // source | domain (domain = المجال كله بيتعاد بناؤه)
            'network'         => $plan['network'] ?? false,
            'network_allowed' => (bool) config('deen_admin.reimport.network', true),
            'mode'            => (string) config('deen_admin.reimport.mode', 'after_response'),
            'tasks_ready'     => DeenReimport::tableReady(),
            'running'         => $running ? ['id' => (int) $running->id, 'source' => $running->source_key, 'status' => $running->status] : null,
        ])->header('Cache-Control', 'no-store');
    }

    /** POST sources/{key}/reimport — بيعمل مهمة ويرجّع 202؛ المتابعة من GET tasks/{id}. */
    public function reimport(Request $request, string $key): JsonResponse
    {
        if ($r = $this->versionsReady()) {
            return $r;
        }
        try {
            $task = $this->reimport->enqueue($key, $this->actor($request), $request->ip());
        } catch (DeenReviewException $e) {
            return $this->fail($e);
        }
        $this->audit->record($this->actor($request), 'deen.source.reimport_requested', 'deen_source', null, null, ['source' => $key, 'task' => $task['id'], 'command' => $task['command']], $request->ip());
        DeenReimportJob::send((int) $task['id']);

        return $this->apiSuccess($task, 'Queued', 202)->header('Cache-Control', 'no-store');
    }

    /** GET tasks?source=&limit= */
    public function tasks(Request $request): JsonResponse
    {
        if (!DeenReimport::tableReady()) {
            return $this->apiSuccess(['ready' => false, 'items' => []]);
        }
        $this->reimport->recoverStale();
        $src = $request->query('source');
        $src = is_string($src) && DeenContentVersions::validKey($src) ? $src : null;

        return $this->apiSuccess(['ready' => true, 'items' => $this->reimport->tasks($src, (int) $request->query('limit', 30))])->header('Cache-Control', 'no-store');
    }

    /** GET tasks/{id} */
    public function task(Request $request, int $id): JsonResponse
    {
        if (!DeenReimport::tableReady()) {
            return $this->apiError('Tasks table is missing. Run php artisan migrate.', ['code' => 'tasks_not_ready'], 503);
        }
        $t = $this->reimport->task($id);

        return $t ? $this->apiSuccess($t)->header('Cache-Control', 'no-store') : $this->apiError('Task not found.', ['code' => 'task_not_found'], 404);
    }

    // ------------------------------------------------------------------ report

    /** GET report?format=json|csv&domain=&status= */
    public function report(Request $request): Response
    {
        if ($r = $this->reviewReady()) {
            return $r;
        }
        $filters = ['domain' => $request->query('domain'), 'status' => $request->query('status')];
        $data = $this->report->build(array_map(fn ($v) => is_string($v) ? $v : null, $filters));
        $this->audit->record($this->actor($request), 'deen.report.export', 'deen_report', null, null, ['format' => $request->query('format') === 'csv' ? 'csv' : 'json', 'rows' => count($data['rows'])], $request->ip());

        if ($request->query('format') === 'csv') {
            return response($this->report->csv($data), 200, [
                'Content-Type'           => 'text/csv; charset=utf-8',
                'Content-Disposition'    => 'attachment; filename="deen-sources-' . date('Ymd-His') . '.csv"',
                'Cache-Control'          => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return $this->apiSuccess($data)->header('Cache-Control', 'no-store');
    }

    // ------------------------------------------------------------------ recitation models

    /** GET recitation-models */
    public function models(Request $request): JsonResponse
    {
        return $this->apiSuccess($this->models->list())->header('Cache-Control', 'no-store');
    }

    /** GET recitation-models/{code} */
    public function model(Request $request, string $code): JsonResponse
    {
        $m = $this->models->get($code);

        return $m ? $this->apiSuccess($m)->header('Cache-Control', 'no-store') : $this->apiError('Model not found.', ['code' => 'model_not_found'], 404);
    }

    /** POST recitation-models/{code}/verify — بيعيد حساب بصمات ملفات الموديل من الديسك. */
    public function verifyModel(Request $request, string $code): JsonResponse
    {
        @set_time_limit(300);
        $v = $this->models->verify($code);
        if ($v === null) {
            return $this->apiError('Model is not registered.', ['code' => 'model_not_found'], 404);
        }
        $this->audit->record($this->actor($request), 'deen.model.verify', 'deen_source', null, null, ['model' => $code, 'ok' => $v['ok']], $request->ip());

        return $this->apiSuccess($v)->header('Cache-Control', 'no-store');
    }
}
