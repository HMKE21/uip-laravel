<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\UniversityRepository;
use App\Services\AuditLogService;
use App\Services\Comms\CommBadNumberService;
use App\Services\Comms\CommCircuitService;
use App\Services\Comms\CommConfigService;
use App\Services\Comms\CommCostService;
use App\Services\Comms\CommDeliveryService;
use App\Services\Comms\CommSecurityEvents;
use App\Services\Comms\CommUsageService;
use App\Services\Comms\CommWatchService;
use Illuminate\Http\Request;

/**
 * /api/v1/comms/monitoring… — البند 5: المراقبة والحماية لبوابة الاتصالات.
 *
 * أدمن المنصة: كل حاجة (أو جامعة معيّنة بـ ?university_id=). الجامعة: الملخص والاستهلاك بتاعها بس.
 * (الأحداث، القواطع، الأرقام الغلط، الأسعار، البادئات، إعدادات الـ DLR) للأدمن فقط.
 */
class CommsMonitoringApiController extends Controller
{
    public function __construct(
        private CommWatchService $watch,
        private CommUsageService $usage,
        private CommCircuitService $circuits,
        private CommBadNumberService $badNumbers,
        private CommCostService $costs,
        private CommSecurityEvents $events,
        private CommConfigService $config,
        private UniversityRepository $universities,
        private AuditLogService $audit,
    ) {
    }

    /** @return array{0:?int,1:string}|null [universityId|null للعام, role] */
    private function scope(Request $r): ?array
    {
        $role = (string) $r->attributes->get('uip_role');
        if ($role === 'admin') {
            $u = (int) $r->input('university_id', $r->query('university_id', 0));

            return [$u > 0 ? $u : null, $role];
        }
        if ($role === 'university') {
            $user = User::find((int) $r->attributes->get('uip_user_id'));

            return [(int) $this->universities->getOrCreate((int) $r->attributes->get('uip_user_id'), (string) ($user->full_name ?? ''))->id, $role];
        }

        return null;
    }

    private function adminOnly(Request $r): bool
    {
        return $r->attributes->get('uip_role') === 'admin';
    }

    private function denied()
    {
        return $this->apiError('Not allowed.', null, 403);
    }

    private function uid(Request $r): int
    {
        return (int) $r->attributes->get('uip_user_id');
    }

    // ───────────────────────── الملخص والاستهلاك ─────────────────────────

    /** GET /v1/comms/monitoring/overview?hours=24 */
    public function overview(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }

        return $this->apiSuccess($this->watch->overview($s[0], (int) $r->query('hours', 24)));
    }

    /** GET /v1/comms/usage?from=YYYY-MM-DD&to=YYYY-MM-DD (الافتراضي آخر 30 يوم) */
    public function usage(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        $to = $this->date((string) $r->query('to', ''), now()->toDateString());
        $from = $this->date((string) $r->query('from', ''), now()->subDays(29)->toDateString());

        return $this->apiSuccess($this->usage->report($from, $to, $s[0]));
    }

    private function date(string $v, string $fallback): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v) !== false ? $v : $fallback;
    }

    // ───────────────────────── الأحداث (audit) ─────────────────────────

    /** GET /v1/comms/events?kind=&severity=&university_id=&page=&per_page= */
    public function events(Request $r)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }
        $kind = trim((string) $r->query('kind', ''));
        $sev = trim((string) $r->query('severity', ''));
        $per = max(1, min(100, (int) $r->query('per_page', 25)));
        $page = max(1, (int) $r->query('page', 1));
        $res = $this->events->page(
            in_array($kind, CommSecurityEvents::KINDS, true) ? $kind : null,
            in_array($sev, ['info', 'warning', 'high'], true) ? $sev : null,
            ($u = (int) $r->query('university_id', 0)) > 0 ? $u : null,
            $page,
            $per,
        );

        return $this->apiSuccess($res['items'], 'OK', 200, ['total' => $res['total'], 'page' => $page, 'per_page' => $per, 'kinds' => CommSecurityEvents::KINDS]);
    }

    // ───────────────────────── قواطع الدايرة ─────────────────────────

    /** GET /v1/comms/circuits */
    public function circuits(Request $r)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }
        $u = (int) $r->query('university_id', 0);

        return $this->apiSuccess($this->circuits->list($u > 0 ? $u : null, $r->boolean('open_only')));
    }

    /** POST /v1/comms/circuits  {scope: "g"|"u:12", minutes: 60, reason?} — إيقاف يدوي لأكواد الـ SMS. */
    public function openCircuit(Request $r)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }
        $scope = trim((string) $r->input('scope', 'g'));
        $minutes = (int) $r->input('minutes', 60);
        if (!preg_match('/^(g|u:\d{1,10})$/', $scope) || $minutes < 1 || $minutes > 60 * 24 * 7) {
            return $this->apiError('scope must be "g" or "u:{id}", minutes 1–10080.', null, 422);
        }
        $this->circuits->open($scope, 'manual', $minutes, ['note' => mb_substr((string) $r->input('reason', ''), 0, 120)], $this->uid($r), false);
        $this->audit->record($this->uid($r), 'comms.circuit.open', 'comm_circuit', 0, null, ['scope' => $scope, 'minutes' => $minutes], $r->ip());

        return $this->apiSuccess($this->circuits->list(null, true), 'Paused.');
    }

    /** DELETE /v1/comms/circuits/{scope}  (g أو u:12) — تشغيل أكواد الـ SMS تاني. */
    public function closeCircuit(Request $r, string $scope)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }
        if (!preg_match('/^(g|u:\d{1,10})$/', $scope)) {
            return $this->apiError('Invalid scope.', null, 422);
        }
        $ok = $this->circuits->close($scope, $this->uid($r));
        $this->audit->record($this->uid($r), 'comms.circuit.close', 'comm_circuit', 0, null, ['scope' => $scope], $r->ip());

        return $ok ? $this->apiSuccess($this->circuits->list(null, true), 'Resumed.') : $this->apiError('No open circuit for that scope.', null, 404);
    }

    // ───────────────────────── الأرقام الغلط ─────────────────────────

    /** GET /v1/comms/bad-numbers?status=active|watching|all */
    public function badNumbers(Request $r)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }
        $status = in_array((string) $r->query('status'), ['active', 'watching'], true) ? (string) $r->query('status') : 'all';
        $per = max(1, min(100, (int) $r->query('per_page', 25)));
        $page = max(1, (int) $r->query('page', 1));
        $res = $this->badNumbers->page($status, $page, $per);

        return $this->apiSuccess($res['items'], 'OK', 200, ['total' => $res['total'], 'page' => $page, 'per_page' => $per]);
    }

    /** POST /v1/comms/bad-numbers {phone, days, university_id?} — حظر يدوي لرقم. */
    public function addBadNumber(Request $r)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }
        $uni = (int) $r->input('university_id', 0);
        $res = $this->badNumbers->addManual((string) $r->input('phone'), (int) $r->input('days', 365), $uni > 0 ? $uni : null);
        if (!$res['ok']) {
            return $this->apiError((string) $res['error'], null, 422);
        }
        $this->audit->record($this->uid($r), 'comms.bad_number.add', 'comm_bad_number', 0, null, ['days' => (int) $r->input('days', 365)], $r->ip());

        return $this->apiSuccess(null, 'Blocked.');
    }

    /** DELETE /v1/comms/bad-numbers/{id} */
    public function removeBadNumber(Request $r, int $id)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }
        $ok = $this->badNumbers->remove($id);
        $this->audit->record($this->uid($r), 'comms.bad_number.remove', 'comm_bad_number', $id, null, null, $r->ip());

        return $ok ? $this->apiSuccess(null, 'Removed.') : $this->apiError('Not found.', null, 404);
    }

    // ───────────────────────── أسعار الشريحة (عدّاد التكلفة) ─────────────────────────

    /** GET /v1/comms/rates */
    public function rates(Request $r)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }

        return $this->apiSuccess($this->costs->list());
    }

    /** PUT /v1/comms/rates {driver?, country?, per_segment, currency} — driver/country فاضيين = أي مزوّد/أي دولة. */
    public function saveRate(Request $r)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }
        $res = $this->costs->save($r->input('driver'), $r->input('country'), $r->input('per_segment'), (string) $r->input('currency', 'USD'), $this->uid($r));
        if (!$res['ok']) {
            return $this->apiError((string) $res['error'], null, 422);
        }
        $this->events->record('config_change', 'SMS segment rate saved.', ['driver' => $r->input('driver') ?: '*', 'country' => $r->input('country') ?: '*', 'per_segment' => $r->input('per_segment'), 'currency' => $r->input('currency')], 'info', null, $this->uid($r));

        return $this->apiSuccess($this->costs->list(), 'Saved.');
    }

    /** DELETE /v1/comms/rates/{id} */
    public function removeRate(Request $r, int $id)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }
        $ok = $this->costs->remove($id);
        if ($ok) {
            $this->events->record('config_change', 'SMS segment rate removed.', ['id' => $id], 'info', null, $this->uid($r));
        }

        return $ok ? $this->apiSuccess($this->costs->list(), 'Removed.') : $this->apiError('Not found.', null, 404);
    }

    // ───────────────────────── البادئات المحظورة ─────────────────────────

    /** GET /v1/comms/prefixes */
    public function prefixes(Request $r)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }

        return $this->apiSuccess(['extra' => $this->circuits->extraPrefixes(), 'effective' => $this->circuits->blockedPrefixes()]);
    }

    /** PUT /v1/comms/prefixes {prefixes: ["20155","96650"]} */
    public function savePrefixes(Request $r)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }
        $res = $this->circuits->saveExtraPrefixes((array) $r->input('prefixes', []), $this->uid($r));
        if (!$res['ok']) {
            return $this->apiError((string) $res['error'], null, 422);
        }

        return $this->apiSuccess(['extra' => $res['prefixes'], 'effective' => $this->circuits->blockedPrefixes()], 'Saved.');
    }

    // ───────────────────────── تقارير التسليم (DLR) ─────────────────────────

    /** GET /v1/comms/dlr-info[?university_id=] — الروابط اللي تتلصق في لوحة المزوّد. */
    public function dlrInfo(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        // الجامعة اللي ليها مزوّد خاص بيتبعتلها تقارير على رابطها؛ غير كده (مزوّد المنصة) الرابط العام.
        $scope = ($s[0] && ($this->config->resolve($s[0])['scope'] ?? 'global') === 'university') ? 'u' . $s[0] : 'g';

        return $this->apiSuccess([
            'scope' => $scope,
            'https_ready' => CommDeliveryService::callbackUrl('twilio', $scope) !== null,
            'providers' => CommDeliveryService::info($scope),
        ]);
    }
}
