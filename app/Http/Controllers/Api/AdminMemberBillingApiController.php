<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MemberBillingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** أدمن: خطط الأسعار، طرق الدفع اليدوي، ومراجعة/تأكيد المدفوعات. */
class AdminMemberBillingApiController extends Controller
{
    public function __construct(private MemberBillingService $billing) {}

    private function audit(Request $r, string $action, $id, array $meta = []): void
    {
        try {
            app(\App\Services\AuditLogService::class)->record((int) $r->attributes->get('uip_user_id') ?: null, $action, 'MemberBilling', $id, null, $meta, (string) $r->ip());
        } catch (\Throwable $e) {
            // التسجيل مايكسرش العملية
        }
    }

    // ── الخطط ──
    public function plans()
    {
        return $this->apiSuccess(DB::table('member_plans')->orderBy('service')->orderBy('sort')->orderBy('id')->get(), 'OK');
    }

    private function planRules(): array
    {
        return ['service' => 'required|in:posts,chat,calls,meetings,devtools,ai', 'name_ar' => 'required|string|max:120', 'name_en' => 'nullable|string|max:120',
            'billing' => 'required|in:once,monthly', 'price' => 'required|numeric|min:1|max:1000000', 'duration_days' => 'nullable|integer|min:1|max:3650',
            'active' => 'boolean', 'sort' => 'nullable|integer|min:0|max:65000'];
    }

    public function storePlan(Request $r)
    {
        $d = $r->validate($this->planRules());
        $d['duration_days'] = $d['billing'] === 'monthly' ? ($d['duration_days'] ?? (int) config('member.monthly_days', 30)) : null;
        $id = DB::table('member_plans')->insertGetId($d + ['active' => $d['active'] ?? true, 'sort' => $d['sort'] ?? 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($r, 'member_plan.created', $id, ['service' => $d['service'], 'price' => $d['price']]);
        return $this->apiSuccess(DB::table('member_plans')->find($id), 'تم', 201);
    }

    public function updatePlan(Request $r, $id)
    {
        if (!DB::table('member_plans')->where('id', $id)->exists()) return $this->apiError('Not found.', null, 404);
        $d = $r->validate($this->planRules());
        $d['duration_days'] = $d['billing'] === 'monthly' ? ($d['duration_days'] ?? (int) config('member.monthly_days', 30)) : null;
        DB::table('member_plans')->where('id', $id)->update($d + ['updated_at' => now()]);
        $this->audit($r, 'member_plan.updated', (int) $id, ['price' => $d['price']]);
        return $this->apiSuccess(DB::table('member_plans')->find($id), 'تم');
    }

    /** الحذف بيعطّل بس (الاشتراكات والمدفوعات القديمة بتفضل مرتبطة). */
    public function deletePlan(Request $r, $id)
    {
        $n = DB::table('member_plans')->where('id', $id)->update(['active' => 0, 'updated_at' => now()]);
        if (!$n) return $this->apiError('Not found.', null, 404);
        $this->audit($r, 'member_plan.disabled', (int) $id);
        return $this->apiSuccess(null, 'تم');
    }

    // ── طرق الدفع اليدوي ──
    public function methods()
    {
        return $this->apiSuccess(DB::table('member_payment_methods')->orderBy('sort')->orderBy('id')->get(), 'OK');
    }

    private function methodRules(): array
    {
        return ['kind' => 'required|in:vodafone_cash,instapay,bank,other', 'label' => 'required|string|max:120', 'account' => 'required|string|max:190',
            'holder_name' => 'nullable|string|max:120', 'instructions' => 'nullable|string|max:2000', 'active' => 'boolean', 'sort' => 'nullable|integer|min:0|max:65000'];
    }

    public function storeMethod(Request $r)
    {
        $d = $r->validate($this->methodRules());
        $id = DB::table('member_payment_methods')->insertGetId($d + ['active' => $d['active'] ?? true, 'sort' => $d['sort'] ?? 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($r, 'member_payment_method.created', $id);
        return $this->apiSuccess(DB::table('member_payment_methods')->find($id), 'تم', 201);
    }

    public function updateMethod(Request $r, $id)
    {
        if (!DB::table('member_payment_methods')->where('id', $id)->exists()) return $this->apiError('Not found.', null, 404);
        DB::table('member_payment_methods')->where('id', $id)->update($r->validate($this->methodRules()) + ['updated_at' => now()]);
        $this->audit($r, 'member_payment_method.updated', (int) $id);
        return $this->apiSuccess(DB::table('member_payment_methods')->find($id), 'تم');
    }

    public function deleteMethod(Request $r, $id)
    {
        $n = DB::table('member_payment_methods')->where('id', $id)->update(['active' => 0, 'updated_at' => now()]);
        if (!$n) return $this->apiError('Not found.', null, 404);
        $this->audit($r, 'member_payment_method.disabled', (int) $id);
        return $this->apiSuccess(null, 'تم');
    }

    // ── المدفوعات ──
    public function payments(Request $r)
    {
        $q = DB::table('member_payments as p')->join('users as u', 'u.id', '=', 'p.user_id');
        if ($s = $r->query('status')) $q->where('p.status', (string) $s);
        if ($g = $r->query('gateway')) $q->where('p.gateway', (string) $g);
        $rows = $q->orderByRaw("p.status = 'pending' desc")->orderByDesc('p.id')->limit(200)
            ->get(['p.id', 'p.user_id', 'p.request_id', 'p.service', 'p.billing', 'p.amount', 'p.currency', 'p.gateway', 'p.method_label', 'p.status', 'p.reference',
                'p.proof_name', 'p.reject_reason', 'p.paid_at', 'p.receipt_no', 'p.period_end', 'p.created_at', 'u.full_name', 'u.email']);
        $sum = DB::table('member_payments')->where('status', 'paid')->selectRaw('count(*) as n, coalesce(sum(amount),0) as total')->first();
        return $this->apiSuccess($rows, 'OK', 200, ['paid_count' => (int) $sum->n, 'paid_total' => (float) $sum->total]);
    }

    public function proof(Request $r, $id)
    {
        $p = DB::table('member_payments')->where('id', (int) $id)->whereNotNull('proof_path')->first();
        $f = $p ? $this->billing->proofPath($p) : null;
        if (!$f) return $this->apiError('Not found.', null, 404);
        $this->audit($r, 'member_payment.proof_viewed', (int) $id);
        return app(MemberBillingApiController::class)->file($f);
    }

    public function confirm(Request $r, $id)
    {
        try {
            $p = $this->billing->confirm((int) $id, (int) $r->attributes->get('uip_user_id'));
        } catch (\DomainException $e) {
            return $this->apiError($e->getMessage(), null, $e->getCode() ?: 422);
        }
        $this->audit($r, 'member_payment.confirmed', (int) $id, ['amount' => $p->amount, 'receipt_no' => $p->receipt_no]);
        return $this->apiSuccess(['receipt_no' => $p->receipt_no], 'تم التأكيد وتفعيل الخدمة');
    }

    public function reject(Request $r, $id)
    {
        $d = $r->validate(['reason' => 'required|string|max:255']);
        try {
            $this->billing->reject((int) $id, $d['reason']);
        } catch (\DomainException $e) {
            return $this->apiError($e->getMessage(), null, $e->getCode() ?: 422);
        }
        $this->audit($r, 'member_payment.rejected', (int) $id, ['reason' => $d['reason']]);
        return $this->apiSuccess(null, 'تم الرفض');
    }
}
