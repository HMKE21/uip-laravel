<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MemberBillingService;
use Illuminate\Http\Request;

/** دفع العضو العام: الخطط وطرق الدفع، بدء الدفع، سجل المدفوعات، الإيصالات، وwebhook بتاع Paymob. */
class MemberBillingApiController extends Controller
{
    public function __construct(private MemberBillingService $billing) {}

    private function uid(Request $r): int
    {
        return (int) $r->attributes->get('uip_user_id');
    }

    private function memberOnly(Request $r): ?\Illuminate\Http\JsonResponse
    {
        return $r->attributes->get('uip_role') === 'member' ? null : $this->apiError('Members only.', null, 403);
    }

    /** الخطط + طرق الدفع المتاحة. */
    public function catalog(Request $r)
    {
        return $this->apiSuccess($this->billing->catalog(), 'OK');
    }

    public function payments(Request $r)
    {
        return $this->apiSuccess($this->billing->forUser($this->uid($r)), 'OK');
    }

    /** بدء دفعة: multipart للدفع اليدوي (proof إجباري)، أو gateway=paymob بيرجّع redirect_url. */
    public function pay(Request $r)
    {
        if ($deny = $this->memberOnly($r)) return $deny;
        $d = $r->validate([
            'request_id' => 'required|integer', 'gateway' => 'nullable|in:manual,paymob', 'method_id' => 'nullable|integer',
            'reference' => 'nullable|string|max:120', 'proof' => 'nullable|file|max:5120|mimes:jpg,jpeg,png,webp,pdf',
        ]);
        try {
            $res = $this->billing->start($this->uid($r), (int) $d['request_id'], $d['gateway'] ?? 'manual', isset($d['method_id']) ? (int) $d['method_id'] : null, $d['reference'] ?? null, $r->file('proof'));
        } catch (\DomainException $e) {
            return $this->apiError($e->getMessage(), null, $e->getCode() ?: 422);
        }
        $p = $res['payment'];
        return $this->apiSuccess(['payment' => collect((array) $p)->only($this->billing->publicCols()), 'redirect_url' => $res['redirect_url']],
            $res['redirect_url'] ? 'تحويل لصفحة الدفع' : 'تم إرسال الإيصال للمراجعة', 201);
    }

    public function cancel(Request $r, $id)
    {
        try {
            $this->billing->cancel($this->uid($r), (int) $id);
        } catch (\DomainException $e) {
            return $this->apiError($e->getMessage(), null, $e->getCode() ?: 422);
        }
        return $this->apiSuccess(null, 'تم الإلغاء');
    }

    /** حالة دفعة (للـ polling بعد الرجوع من Paymob). */
    public function show(Request $r, $id)
    {
        $p = \Illuminate\Support\Facades\DB::table('member_payments')->where('id', (int) $id)->where('user_id', $this->uid($r))->first($this->billing->publicCols());
        return $p ? $this->apiSuccess($p, 'OK') : $this->apiError('Not found.', null, 404);
    }

    public function receipt(Request $r, $id)
    {
        try {
            return $this->apiSuccess($this->billing->receipt($this->uid($r), (int) $id), 'OK');
        } catch (\DomainException $e) {
            return $this->apiError($e->getMessage(), null, $e->getCode() ?: 404);
        }
    }

    /** صورة الإيصال اللي رفعها العضو نفسه. */
    public function proof(Request $r, $id)
    {
        $p = \Illuminate\Support\Facades\DB::table('member_payments')->where('id', (int) $id)->where('user_id', $this->uid($r))->whereNotNull('proof_path')->first();
        $f = $p ? $this->billing->proofPath($p) : null;
        return $f ? $this->file($f) : $this->apiError('Not found.', null, 404);
    }

    public function file(array $f)
    {
        $disp = 'inline; filename="' . addcslashes(preg_replace('/[^\x20-\x7E]/', '_', $f['name']), '"\\') . '"; filename*=UTF-8\'\'' . rawurlencode($f['name']);
        return response()->file($f['path'], ['Content-Type' => $f['mime'], 'Content-Disposition' => $disp,
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=0, must-revalidate']);
    }

    /** Paymob transaction-processed callback. التوقيع هو الحماية الوحيدة (مفيش auth)، فبنفحصه قبل أي حاجة. */
    public function paymobWebhook(Request $r)
    {
        $obj = $r->json('obj');
        if (!is_array($obj) || !$this->billing->paymobSignatureValid($obj, (string) $r->query('hmac', ''))) {
            return response()->json(['success' => false], 403);
        }
        $this->billing->handlePaymobTransaction($obj);
        return response()->json(['success' => true]);
    }
}
