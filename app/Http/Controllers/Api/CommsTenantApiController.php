<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\UniversityRepository;
use App\Services\AuditLogService;
use App\Services\Comms\CommConfigService;
use App\Services\Comms\CommQuotaService;
use App\Services\Comms\CommTenantService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * /api/v1/comms/tenant … — إعدادات الاتصال لكل جامعة + الحصص والأرصدة.
 *
 *   GET  /tenant            إعدادات الجامعة (+ القيم الفعّالة + الحصة + الأوضاع + حالة المزوّد)
 *   PUT  /tenant            حفظ جزئي. الجامعة: brand_ar/brand_en/sender_id/default_locale/modes.
 *                           الأدمن بس: sms_enabled/allow_global_provider/allowed_countries/limits.
 *   GET  /tenant/quota      ملخص الحصة والاستهلاك والرصيد
 *   PUT  /tenant/quota      (أدمن) monthly_limit / credits_enabled / low_threshold / hard_stop
 *   POST /tenant/credits    (أدمن) شحن/تسوية الرصيد: {delta, reason: topup|adjust, note}
 *   GET  /tenant/ledger     دفتر حركات الرصيد (للجامعة وللأدمن)
 *   GET  /tenants           (أدمن) نظرة عامة على كل الجامعات: SMS مفعّل؟ استهلاك الشهر، الرصيد، مزوّد خاص؟
 *
 * الأدمن بيحدد الجامعة بـ ?university_id= (أو في الـ body)؛ الجامعة بتشوف نفسها بس.
 */
class CommsTenantApiController extends Controller
{
    public function __construct(
        private CommTenantService $tenants,
        private CommQuotaService $quota,
        private CommConfigService $config,
        private UniversityRepository $universities,
        private AuditLogService $audit,
    ) {
    }

    /** @return array{0:?int,1:string}|null [universityId|null, role] أو null لو مش مسموح (الدور غلط) */
    private function scope(Request $r): ?array
    {
        $role = (string) $r->attributes->get('uip_role');
        $uid = (int) $r->attributes->get('uip_user_id');
        if ($role === 'admin') {
            $u = (int) $r->input('university_id', $r->query('university_id', 0));

            return [$u > 0 ? $u : null, $role];
        }
        if ($role === 'university') {
            $user = User::find($uid);

            return [(int) $this->universities->getOrCreate($uid, (string) ($user->full_name ?? ''))->id, $role];
        }

        return null;
    }

    private function denied()
    {
        return $this->apiError('Not allowed.', null, 403);
    }

    private function needUniversity()
    {
        return $this->apiError('Choose a university first (university_id).', null, 422);
    }

    private function adminOnly(Request $r): bool
    {
        return (string) $r->attributes->get('uip_role') === 'admin';
    }

    /** حالة المزوّد للجامعة: عندها مزوّد خاص؟ مزوّد المنصة شغال؟ هل الإرسال ممكن فعلًا؟ (من غير أي أسرار). */
    private function providerState(int $uni): array
    {
        $own = $this->config->present($uni);
        $globalOk = $this->config->resolve(null) !== null;
        $allowGlobal = $this->tenants->allowGlobalProvider($uni);

        return [
            'own_provider' => (bool) ($own['exists'] ?? false),
            'own_driver' => !empty($own['exists']) ? ($own['driver'] ?? null) : null,
            'global_available' => $globalOk,
            'global_allowed' => $allowGlobal,
            'usable' => $this->config->resolve($uni) !== null && $this->tenants->smsEnabled($uni),
        ];
    }

    private function snapshot(int $uni): array
    {
        return [
            'settings' => $this->tenants->present($uni),
            'quota' => $this->quota->summary($uni),
            'modes' => $this->tenants->effectiveModes($uni),
            'provider' => $this->providerState($uni),
            'modes_allowed' => CommTenantService::MODES,
        ];
    }

    public function show(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        if (!$s[0]) {
            return $this->needUniversity();
        }

        return $this->apiSuccess($this->snapshot($s[0]));
    }

    public function update(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        if (!$s[0]) {
            return $this->needUniversity();
        }
        $allowed = ['brand_ar', 'brand_en', 'sender_id', 'default_locale', 'modes', 'sms_enabled', 'allow_global_provider', 'allowed_countries', 'limits'];
        $in = [];
        foreach ($allowed as $f) {
            if ($r->has($f)) {
                $in[$f] = $r->input($f);
            }
        }
        if (!$in) {
            return $this->apiError('Nothing to update.', null, 422);
        }
        $uid = (int) $r->attributes->get('uip_user_id');
        $res = $this->tenants->save($s[0], $in, $s[1], $uid);
        if (!$res['ok']) {
            return $this->apiError((string) $res['error'], null, str_starts_with((string) $res['error'], 'Only the platform admin') ? 403 : 422);
        }
        $this->audit->record($uid, 'comms.tenant.save', 'comm_tenant_settings', $s[0], null, $in, $r->ip());

        return $this->apiSuccess($this->snapshot($s[0]), 'Saved.');
    }

    public function quota(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        if (!$s[0]) {
            return $this->needUniversity();
        }

        return $this->apiSuccess($this->quota->summary($s[0]));
    }

    public function saveQuota(Request $r)
    {
        if (!$this->adminOnly($r) || !($s = $this->scope($r))) {
            return $this->denied();
        }
        if (!$s[0]) {
            return $this->needUniversity();
        }
        $in = [];
        foreach (['monthly_limit', 'credits_enabled', 'low_threshold', 'hard_stop'] as $f) {
            if ($r->has($f)) {
                $in[$f] = $r->input($f);
            }
        }
        $uid = (int) $r->attributes->get('uip_user_id');
        $res = $this->quota->configure($s[0], $in, $uid);
        if (!$res['ok']) {
            return $this->apiError((string) $res['error'], null, 422);
        }
        $this->audit->record($uid, 'comms.quota.save', 'comm_quotas', $s[0], null, $in, $r->ip());

        return $this->apiSuccess($this->quota->summary($s[0]), 'Saved.');
    }

    public function credits(Request $r)
    {
        if (!$this->adminOnly($r) || !($s = $this->scope($r))) {
            return $this->denied();
        }
        if (!$s[0]) {
            return $this->needUniversity();
        }
        $delta = $r->input('delta');
        if (!is_numeric($delta) || (int) $delta != $delta) {
            return $this->apiError('delta must be a whole number (positive to add, negative to deduct).', null, 422);
        }
        $uid = (int) $r->attributes->get('uip_user_id');
        $res = $this->quota->adjustCredits($s[0], (int) $delta, (string) $r->input('reason', 'topup'), $r->filled('note') ? (string) $r->input('note') : null, $uid);
        if (!$res['ok']) {
            return $this->apiError((string) $res['error'], null, 422);
        }
        $this->audit->record($uid, 'comms.credits.adjust', 'comm_quotas', $s[0], null, ['delta' => (int) $delta, 'reason' => $r->input('reason'), 'balance' => $res['balance'] ?? null], $r->ip());

        return $this->apiSuccess($this->quota->summary($s[0]), 'Balance updated.');
    }

    public function ledger(Request $r)
    {
        if (!($s = $this->scope($r))) {
            return $this->denied();
        }
        if (!$s[0]) {
            return $this->needUniversity();
        }
        $per = max(1, min(100, (int) $r->query('per_page', 25)));
        $page = max(1, (int) $r->query('page', 1));
        $res = $this->quota->ledgerPage($s[0], $page, $per);

        return $this->apiSuccess($res['items'], 'OK', 200, ['total' => $res['total'], 'page' => $page, 'per_page' => $per]);
    }

    /** نظرة عامة على كل الجامعات (أدمن): فلتر q (بالاسم)، page/per_page. */
    public function overview(Request $r)
    {
        if (!$this->adminOnly($r)) {
            return $this->denied();
        }
        $per = max(1, min(100, (int) $r->query('per_page', 25)));
        $q = trim((string) $r->query('q', ''));
        try {
            $query = DB::table('universities')->select(['id', 'name'])->orderBy('id');
            if ($q !== '') {
                $query->where('name', 'like', '%' . str_replace(['%', '_'], ['\\%', '\\_'], mb_substr($q, 0, 80)) . '%');
            }
            $page = $query->paginate($per);
        } catch (Throwable) {
            return $this->apiSuccess([], 'OK', 200, ['total' => 0, 'page' => 1, 'per_page' => $per]);
        }
        $ids = collect($page->items())->pluck('id')->all();

        $settings = DB::table('comm_tenant_settings')->whereIn('university_id', $ids)->get()->keyBy('university_id');
        $quotas = DB::table('comm_quotas')->whereIn('university_id', $ids)->get()->keyBy('university_id');
        $own = DB::table('comm_provider_configs')->where('channel', 'sms')->where('enabled', true)->whereIn('university_id', $ids)->pluck('driver', 'university_id');
        $used = DB::table('comm_messages')->where('channel', 'sms')->whereIn('university_id', $ids)
            ->whereIn('status', ['queued', 'sent', 'delivered'])->where('created_at', '>=', now()->startOfMonth())
            ->groupBy('university_id')->selectRaw('university_id, SUM(segments) as seg, COUNT(*) as msgs')->get()->keyBy('university_id');

        $rows = [];
        foreach ($page->items() as $u) {
            $st = $settings[$u->id] ?? null;
            $qt = $quotas[$u->id] ?? null;
            $us = $used[$u->id] ?? null;
            $limit = $qt && $qt->monthly_limit !== null ? (int) $qt->monthly_limit : null;
            $rows[] = [
                'university_id' => (int) $u->id,
                'name' => $u->name,
                'sms_enabled' => $st ? (bool) $st->sms_enabled : true,
                'allow_global_provider' => $st ? (bool) $st->allow_global_provider : true,
                'brand_ar' => $st->brand_ar ?? null,
                'brand_en' => $st->brand_en ?? null,
                'sender_id' => $st->sender_id ?? null,
                'own_provider' => $own[$u->id] ?? null,
                'used_this_month' => (int) ($us->seg ?? 0),
                'messages_this_month' => (int) ($us->msgs ?? 0),
                'monthly_limit' => $limit,
                'credits_enabled' => $qt ? (bool) $qt->credits_enabled : false,
                'credit_balance' => $qt ? (int) $qt->credit_balance : 0,
                'low' => $qt && $qt->credits_enabled && (int) $qt->low_threshold > 0 && (int) $qt->credit_balance <= (int) $qt->low_threshold,
            ];
        }

        return $this->apiSuccess($rows, 'OK', 200, ['total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $per]);
    }
}
