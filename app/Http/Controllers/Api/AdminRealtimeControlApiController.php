<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\UipHideForbiddenMiddleware;
use App\Models\AuditLog;
use App\Services\AuditLogService;
use App\Services\Realtime\FailoverDecision;
use App\Services\Realtime\FailoverEngine;
use App\Services\Realtime\FailoverStore;
use App\Services\Realtime\HealthMonitor;
use App\Services\Realtime\HealthProbe;
use App\Services\Realtime\PublishBreaker;
use App\Services\Realtime\RealtimeManager;
use App\Services\Realtime\RealtimeSettings;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Admin → Realtime Control (خطة Pusher الاحتياطي، بند 10) — لوحة التحكم في مزوّد الـ realtime (Reverb / Pusher).
 * كل المسارات تحت /api/v1/admin/realtime/control/* ومحمية بـ uip.auth + uip.admin.
 *
 *   GET    overview            الوضع + المزوّد النشط + حالة كل مزوّد (latency/اتصالات/نسبة فشل) + القرار التجريبي
 *   GET    settings            الإعدادات الفعلية ومصدر كل قيمة (db|env|none). الـ secret بيرجع حالة بس، مش قيمة.
 *   PUT    settings            {values:{key:value|null}} — null = ارجع للـ ENV. secret فاضي = سيبه زي ما هو.
 *   POST   test                {provider} فحص اتصال حقيقي بالمزوّد (بيتسجّل في HealthStore زي أي probe). لو نجح بيقفل دايرة الـ breaker بتاعته (بند 11).
 *   POST   failover            {provider} "Failover الآن": تبديل يدوي ثابت لحد failback
 *   POST   failback            بيشيل الـ force ويرجّع الـ primary
 *   POST   evaluate            تقييم فوري لمحرك القرار (زي ما الـ scheduler بيعمل كل دقيقة)
 *   GET    events              سجل التبديل (مين ومتى وليه) — من FailoverStore
 *   GET    audit               سجل نشاط الأدمن على اللوحة (audit_logs بـ action يبدأ بـ admin.realtime.)
 *
 * الإعدادات والحالة على مستوى المنصة كلها (قاعدة المنصة الأم) — فأي حد داخل من tenant بيشوف 404.
 * الأمان: مفيش secret بيرجع من أي endpoint، ومفيش secret بيتكتب في audit_logs (بنسجّل أسماء المفاتيح اللي اتغيّرت بس).
 */
class AdminRealtimeControlApiController extends Controller
{
    public function __construct(private AuditLogService $auditLog)
    {
    }

    private function adminId(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    private function log(Request $request, string $action, $subjectId = null, ?array $old = null, ?array $new = null): void
    {
        $this->auditLog->record($this->adminId($request), 'admin.realtime.' . $action, 'RealtimeProvider', $subjectId, $old, $new, $request->ip());
    }

    /** الإعدادات منصة-كاملة: دخول من tenant = 404 (زي أي endpoint أدمن لمستخدم مش أدمن). */
    private function tenantDenied()
    {
        return TenantContext::active() ? UipHideForbiddenMiddleware::notFound() : null;
    }

    // ------------------------------------------------------------------
    // Overview
    // ------------------------------------------------------------------

    public function overview()
    {
        if ($denied = $this->tenantDenied()) {
            return $denied;
        }

        return $this->apiSuccess($this->buildOverview(), 'Realtime overview retrieved successfully.');
    }

    /** @return array<string,mixed> */
    private function buildOverview(): array
    {
        $now = time();
        $settings = RealtimeManager::settings();
        $state = FailoverStore::state(true);
        $snapshot = HealthMonitor::snapshot();
        $preview = FailoverEngine::preview($now);
        [$health, $thresholds] = FailoverEngine::inputs($now);
        $activeNow = RealtimeManager::activeProviders();
        $circuits = $this->circuits();

        $providers = [];
        foreach (RealtimeManager::PROVIDERS as $name) {
            $m = $snapshot[$name] ?? [];
            $h = $health[$name] ?? [];
            $assess = FailoverDecision::assess($h, $thresholds);
            $probe = is_array($m['probe_state'] ?? null) ? $m['probe_state'] : [];
            $publish = is_array($m['publish_state'] ?? null) ? $m['publish_state'] : [];
            $meta = is_array($m['meta'] ?? null) ? $m['meta'] : [];

            $lastProbeAt = max((int) ($probe['last_ok_at'] ?? 0), (int) ($probe['last_fail_at'] ?? 0));
            [$lastError, $lastErrorAt] = $this->currentError($probe, $publish);

            $providers[] = [
                'name'                  => $name,
                'role'                  => $name === $settings['primary'] ? 'primary' : 'backup',
                'configured'            => (bool) ($m['configured'] ?? false),
                'receiving'             => in_array($name, $activeNow, true), // بيستقبل broadcast دلوقتي
                'status'                => $assess['status'],
                'reasons'               => $assess['reasons'],
                'latency_ms'            => $h['latency_ms'] ?? null,
                'publish_ok'            => (int) ($m['publish']['ok'] ?? 0),
                'publish_fail'          => (int) ($m['publish']['fail'] ?? 0),
                'publish_fail_rate_pct' => $m['publish']['fail_rate_pct'] ?? null,
                'probe_failures'        => (int) ($h['probe_failures'] ?? 0),
                'probe_fresh'           => (bool) ($m['probe_fresh'] ?? false),
                'last_probe_at'         => $lastProbeAt ?: null,
                'connections'           => $meta['connections'] ?? null,
                'channels'              => $meta['channels'] ?? null,
                'clients'               => [
                    'reporters'        => (int) ($m['clients']['reporters'] ?? 0),
                    'fail_rate_pct'    => $m['clients']['fail_rate_pct'] ?? null,
                    'avg_handshake_ms' => $m['clients']['avg_handshake_ms'] ?? null,
                    'enough_evidence'  => (bool) ($m['clients']['enough_evidence'] ?? false),
                ],
                'healthy_since'         => $h['healthy_since'] ?? null,
                'circuit'               => $circuits[$name] ?? null,
                // نص الخطأ بيتنضّف (HealthStore::sanitize) قبل التخزين: من غير مفاتيح ولا tokens.
                // بيظهر بس لو آخر حاجة حصلت فشل: خطأ قديم بعده نجاح مابيتعرضش (كان بيفضل أحمر بعد ما المزوّد يرجع).
                'last_error'            => $lastError,
                'last_error_at'         => $lastErrorAt,
            ];
        }

        $decision = $preview['decision'] ?? null;

        return [
            'mode'      => $settings['mode'],
            'primary'   => $settings['primary'],
            'active'    => $state['active'] ?? $settings['primary'],
            'forced'    => $state['forced'],
            'forced_at' => $state['forced_at'],
            'forced_by' => $this->userName($state['forced_by'] ?? null),
            'changed_at' => $state['changed_at'] ?: null,
            'last_reason' => $state['last_reason'],
            'evaluated_at' => $state['evaluated_at'] ?: null,
            'receiving' => $activeNow,
            'breaker_enabled' => (bool) PublishBreaker::config()['enabled'],
            'busy'      => (bool) ($preview['busy'] ?? false), // في اجتماع شغّال: الـ failback والتبديل بسبب البطء متأجّلين
            'providers' => $providers,
            'decision'  => $decision === null ? null : [
                'switch'   => (bool) ($decision['switch'] ?? false),
                'provider' => $decision['provider'] ?? null,
                'reason'   => $decision['reason'] ?? null,
            ],
            'thresholds' => $thresholds,
            'now'       => $now,
        ];
    }

    /**
     * آخر خطأ "لسه شغّال": أحدث فشل (فحص أو إرسال) بشرط إنه بعد آخر نجاح من نفس المصدر.
     *
     * @param array<string,mixed> $probe
     * @param array<string,mixed> $publish
     * @return array{0:?string,1:?int}
     */
    private function currentError(array $probe, array $publish): array
    {
        $best = [null, null];
        foreach ([$probe, $publish] as $s) {
            $failAt = (int) ($s['last_fail_at'] ?? 0);
            $error = (string) ($s['last_error'] ?? '');
            if ($error === '' || $failAt <= 0 || $failAt < (int) ($s['last_ok_at'] ?? 0)) {
                continue;
            }
            if ($best[1] === null || $failAt > $best[1]) {
                $best = [$error, $failAt];
            }
        }

        return $best;
    }

    /**
     * حالة دايرة الـ publish لكل مزوّد (بند 11) — أرقام وحالات بس. لو التخزين تعطّل اللوحة تكمّل من غيرها.
     *
     * @return array<string,array{state:string,failures:int,opens:int,opened_at:int,next_probe_at:?int}>
     */
    private function circuits(): array
    {
        try {
            return PublishBreaker::snapshot();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function userName($id): ?string
    {
        $id = (int) $id;
        if ($id <= 0) {
            return null;
        }
        try {
            return DB::table('users')->where('id', $id)->value('full_name') ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    public function settings()
    {
        if ($denied = $this->tenantDenied()) {
            return $denied;
        }

        return $this->apiSuccess($this->settingsPayload());
    }

    /** @return array<string,mixed> */
    private function settingsPayload(): array
    {
        return [
            'settings'   => RealtimeSettings::snapshot(),
            'configured' => [
                'reverb' => RealtimeManager::isConfigured(RealtimeManager::REVERB),
                'pusher' => RealtimeManager::isConfigured(RealtimeManager::PUSHER),
            ],
        ];
    }

    public function updateSettings(Request $request)
    {
        if ($denied = $this->tenantDenied()) {
            return $denied;
        }

        $values = $request->input('values');
        if (!is_array($values) || !$values) {
            return $this->apiError('values is required.', null, 422);
        }

        $before = RealtimeSettings::snapshot();
        $oldMode = RealtimeManager::settings()['mode'];

        try {
            $changed = RealtimeSettings::set($values, $this->adminId($request));
        } catch (InvalidArgumentException $e) {
            return $this->apiError($e->getMessage(), null, 422);
        }

        if ($changed !== []) {
            $after = RealtimeSettings::snapshot();
            $old = [];
            $new = [];
            foreach ($changed as $key) {
                if (RealtimeSettings::isSecret($key)) {
                    $new[$key] = 'changed'; // قيمة الـ secret ماتتسجّلش أبداً، لا قبل ولا بعد
                    continue;
                }
                $old[$key] = $before[$key]['value'] ?? null;
                $new[$key] = $after[$key]['value'] ?? null;
            }
            $this->log($request, 'settings_updated', null, $old, $new);

            // تغيير الوضع أو الـ primary بيخلّي المحرك يقيّم فوراً (من غير ما نستنى دقيقة الـ scheduler).
            try {
                FailoverEngine::evaluate();
            } catch (\Throwable $e) {
            }
        }

        $warnings = [];
        $s = RealtimeManager::settings();
        if (in_array($s['mode'], [RealtimeManager::MODE_PUSHER, RealtimeManager::MODE_BOTH, RealtimeManager::MODE_AUTO], true)
            && !RealtimeManager::isConfigured(RealtimeManager::PUSHER)) {
            $warnings[] = 'pusher_not_configured'; // الرسايل هتكمّل على Reverb لحد ما المفاتيح تتحط
        }
        if ($s['mode'] === RealtimeManager::MODE_BOTH && $oldMode !== RealtimeManager::MODE_BOTH) {
            $warnings[] = 'both_doubles_load'; // كل event بيتبعت مرتين: تحويل مؤقت فقط
        }

        return $this->apiSuccess(
            $this->settingsPayload() + ['changed' => $changed, 'warnings' => $warnings],
            'Realtime settings saved.'
        );
    }

    // ------------------------------------------------------------------
    // Test / Failover / Failback / Evaluate
    // ------------------------------------------------------------------

    public function test(Request $request)
    {
        if ($denied = $this->tenantDenied()) {
            return $denied;
        }

        $provider = strtolower(trim((string) $request->input('provider', '')));
        if (!in_array($provider, RealtimeManager::PROVIDERS, true)) {
            return $this->apiError('Unknown provider.', null, 422);
        }

        $result = HealthProbe::run($provider);
        if ($result === null) {
            return $this->apiError('Provider keys are incomplete.', ['code' => 'not_configured'], 422);
        }

        // اتصال سليم = المزوّد رجع: نقفل الدايرة فوراً بدل ما نستنى التبريد (بيفتح تاني لو رجع يفشل).
        $circuitReset = false;
        if ($result['ok']) {
            $before = $this->circuits()[$provider]['state'] ?? PublishBreaker::CLOSED;
            if ($before === PublishBreaker::OPEN) {
                PublishBreaker::reset($provider);
                $circuitReset = true;
            }
        }

        $this->log($request, 'test', $provider, null, [
            'ok'            => (bool) $result['ok'],
            'latency_ms'    => $result['latency_ms'] ?? null,
            'circuit_reset' => $circuitReset,
        ]);

        return $this->apiSuccess([
            'provider'   => $provider,
            'ok'         => (bool) $result['ok'],
            'latency_ms' => $result['latency_ms'] ?? null,
            'error'      => $result['error'] ?? null,
            'circuit_reset' => $circuitReset,
            'meta'       => [
                'channels'    => $result['meta']['channels'] ?? null,
                'connections' => $result['meta']['connections'] ?? null,
            ],
        ], $result['ok'] ? 'Connection OK.' : 'Connection failed.');
    }

    public function failover(Request $request)
    {
        if ($denied = $this->tenantDenied()) {
            return $denied;
        }

        $provider = strtolower(trim((string) $request->input('provider', '')));
        $before = FailoverStore::state(true);
        $res = FailoverEngine::forceTo($provider, $this->adminId($request));

        return $this->manualResult($request, $res, 'failover', $provider, $before);
    }

    public function failback(Request $request)
    {
        if ($denied = $this->tenantDenied()) {
            return $denied;
        }

        $before = FailoverStore::state(true);
        $res = FailoverEngine::failback($this->adminId($request));

        return $this->manualResult($request, $res, 'failback', RealtimeManager::settings()['primary'], $before);
    }

    /** @param array{ok:bool,error?:string,state?:array<string,mixed>} $res */
    private function manualResult(Request $request, array $res, string $action, string $provider, array $before)
    {
        if (!$res['ok']) {
            $err = (string) ($res['error'] ?? 'failed');
            $status = $err === 'storage_unavailable' ? 503 : 422;

            return $this->apiError($err === 'not_configured' ? 'Provider keys are incomplete.' : 'Action failed.', ['code' => $err], $status);
        }

        $this->log($request, $action, $provider, ['active' => $before['active'] ?? null, 'forced' => $before['forced'] ?? null], [
            'active' => $res['state']['active'] ?? null,
            'forced' => $res['state']['forced'] ?? null,
        ]);

        return $this->apiSuccess($this->buildOverview(), $action === 'failover' ? 'Switched.' : 'Failback done.');
    }

    public function evaluate(Request $request)
    {
        if ($denied = $this->tenantDenied()) {
            return $denied;
        }

        $r = FailoverEngine::evaluate();
        if ($r['switched']) {
            $this->log($request, 'evaluate_switched', $r['decision']['provider'] ?? null, null, ['reason' => $r['decision']['reason'] ?? null]);
        }

        return $this->apiSuccess($this->buildOverview() + ['switched' => (bool) $r['switched']]);
    }

    // ------------------------------------------------------------------
    // Events / Audit
    // ------------------------------------------------------------------

    public function events(Request $request)
    {
        if ($denied = $this->tenantDenied()) {
            return $denied;
        }

        $limit = max(1, min(200, (int) $request->query('limit', 50)));
        $rows = FailoverStore::events($limit);

        $ids = collect($rows)->pluck('actor_id')->filter()->unique()->all();
        $names = [];
        try {
            $names = $ids ? DB::table('users')->whereIn('id', $ids)->pluck('full_name', 'id')->all() : [];
        } catch (\Throwable $e) {
        }

        $items = array_map(static fn (array $r) => [
            'id'         => (int) ($r['id'] ?? 0),
            'from'       => $r['from_provider'] ?? null,
            'to'         => $r['to_provider'] ?? null,
            'source'     => $r['source'] ?? null,   // auto | manual
            'reason'     => $r['reason'] ?? null,
            'actor_id'   => $r['actor_id'] ?? null,
            'actor_name' => $names[$r['actor_id'] ?? 0] ?? null,
            'snapshot'   => $r['snapshot'] ?? [],
            'created_at' => (int) ($r['created_at'] ?? 0),
        ], $rows);

        return $this->apiSuccess(['items' => $items]);
    }

    public function audit(Request $request)
    {
        if ($denied = $this->tenantDenied()) {
            return $denied;
        }

        $q = AuditLog::where('action', 'like', 'admin.realtime.%')->orderByDesc('id');
        $perPage = max(10, min(100, (int) $request->query('per_page', 30)));
        $page = $q->paginate($perPage, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        $userIds = $page->pluck('user_id')->filter()->unique()->all();
        $names = $userIds ? DB::table('users')->whereIn('id', $userIds)->pluck('full_name', 'id')->all() : [];

        return $this->apiSuccess([
            'items' => $page->getCollection()->map(fn (AuditLog $a) => [
                'id'         => (int) $a->id,
                'user_id'    => $a->user_id,
                'user_name'  => $names[$a->user_id] ?? null,
                'action'     => $a->action,
                'subject_id' => $a->subject_id,
                'old_values' => $a->old_values,
                'new_values' => $a->new_values,
                'ip_address' => $a->ip_address,
                'created_at' => $a->created_at,
            ])->all(),
            'meta'  => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }
}
