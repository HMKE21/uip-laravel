<?php
namespace App\Services;

use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * دفع العضو العام (الخطوة 4):
 *  - دفع يدوي: العضو يحوّل (فودافون كاش / إنستاباي ...) ويرفع الإيصال، والأدمن يأكد أو يرفض.
 *  - Paymob: بوابة إلكترونية، التأكيد بيجي من webhook موقّع (HMAC) مش من المتصفح.
 *  - التأكيد (من أي طريقة) بيفعّل الخدمة: once = من غير انتهاء، monthly = مدة وتتجدد من آخر انتهاء لو لسه ساري.
 *  - انتهاء الاشتراك بيقفل الخدمة (MemberAccess بتفحص expires_at لحظيًا + أمر member:expire-subscriptions بيحدّث الحالة ويبعت إشعارات).
 * الأخطاء بتترمي DomainException ومعاها كود HTTP.
 */
class MemberBillingService
{
    public const SERVICES = ['posts' => 'المنشورات', 'chat' => 'الشات', 'calls' => 'المكالمات', 'meetings' => 'الاجتماعات', 'devtools' => 'أدوات المطوّر', 'ai' => 'المساعد الذكي'];
    private const RENEW_WINDOW_DAYS = 7;

    public function __construct(private NotificationService $notifier, private FileUploadService $uploader) {}

    // ───────── كتالوج (خطط + طرق دفع) ─────────

    public function catalog(): array
    {
        return [
            'plans' => DB::table('member_plans')->where('active', 1)->orderBy('service')->orderBy('sort')->orderBy('price')->get(),
            'methods' => DB::table('member_payment_methods')->where('active', 1)->orderBy('sort')->orderBy('id')->get(),
            'paymob' => $this->paymobEnabled(),
            'currency' => (string) config('member.currency', 'EGP'),
        ];
    }

    public function paymobEnabled(): bool
    {
        $c = (array) config('member.paymob');
        return !empty($c['enabled']) && !empty($c['api_key']) && !empty($c['hmac_secret']) && !empty($c['integration_id']) && !empty($c['iframe_id']);
    }

    // ───────── بدء دفعة ─────────

    /** @return array{payment:object, redirect_url:?string} */
    public function start(int $userId, int $requestId, string $gateway, ?int $methodId, ?string $reference, ?UploadedFile $proof): array
    {
        $req = DB::table('member_service_requests')->where('id', $requestId)->where('user_id', $userId)->first();
        if (!$req) throw new \DomainException('الطلب غير موجود.', 404);
        if (!$this->payable($req)) throw new \DomainException('هذا الطلب لا يحتاج دفع حاليًا.', 422);
        $amount = (float) $req->price;

        if ($gateway === 'paymob') {
            if (!$this->paymobEnabled()) throw new \DomainException('الدفع الإلكتروني غير متاح حاليًا.', 422);
            return $this->startPaymob($userId, $req, $amount);
        }

        // يدوي: إيصال إجباري + طريقة دفع فعّالة، ودفعة يدوية معلّقة واحدة بس للطلب.
        $method = DB::table('member_payment_methods')->where('id', (int) $methodId)->where('active', 1)->first();
        if (!$method) throw new \DomainException('اختر طريقة دفع صحيحة.', 422);
        if (!$proof) throw new \DomainException('ارفع صورة الإيصال.', 422);
        if (DB::table('member_payments')->where('request_id', $requestId)->where('gateway', 'manual')->where('status', 'pending')->exists()) {
            throw new \DomainException('عندك دفعة قيد المراجعة لهذا الطلب.', 422);
        }
        try {
            $r = $this->uploader->store($proof, 'fee_proofs', 'member/' . date('Y-m'), 5120);
        } catch (\RuntimeException $e) {
            throw new \DomainException('تعذّر رفع الإيصال: ' . $e->getMessage(), 422);
        }
        $id = DB::table('member_payments')->insertGetId($this->baseRow($userId, $req, $amount) + [
            'gateway' => 'manual', 'method_id' => $method->id, 'method_label' => mb_substr($method->label, 0, 120),
            'reference' => $reference ? mb_substr($reference, 0, 120) : null,
            'proof_path' => $r['stored_path'], 'proof_name' => mb_substr((string) $r['original_name'], 0, 255),
            'proof_mime' => $r['mime_type'] ?? null, 'proof_size' => (int) $r['size_bytes'],
        ]);
        $this->notifyAdmins('member_payment', 'إيصال دفع جديد للمراجعة: ' . (self::SERVICES[$req->service] ?? $req->service), number_format($amount, 2) . ' ' . config('member.currency', 'EGP'));
        return ['payment' => $this->find($id), 'redirect_url' => null];
    }

    public function payable(object $req): bool
    {
        if ((float) $req->price <= 0) return false;
        if (in_array($req->status, ['awaiting_payment', 'expired'], true)) return true;
        // تجديد بدري للشهري قبل الانتهاء بأيام.
        return $req->status === 'approved' && $req->billing === 'monthly' && $req->expires_at
            && Carbon::parse($req->expires_at)->lte(now()->addDays(self::RENEW_WINDOW_DAYS));
    }

    private function baseRow(int $userId, object $req, float $amount): array
    {
        return [
            'user_id' => $userId, 'request_id' => $req->id, 'service' => $req->service, 'plan_id' => $req->plan_id,
            'billing' => $req->billing ?: 'once', 'amount' => $amount, 'currency' => (string) config('member.currency', 'EGP'),
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    // ───────── تأكيد / رفض (أدمن) ─────────

    public function confirm(int $paymentId, int $adminId): object
    {
        DB::transaction(fn () => $this->markPaid($paymentId, ['confirmed_by' => $adminId], ['pending']));
        $p = $this->find($paymentId);
        $this->notifier->notify($p->user_id, 'member_payment', 'تم تأكيد دفعتك وتفعيل ' . (self::SERVICES[$p->service] ?? $p->service), 'رقم الإيصال: ' . $p->receipt_no, '/member/services');
        return $p;
    }

    public function reject(int $paymentId, string $reason): object
    {
        $n = DB::table('member_payments')->where('id', $paymentId)->where('status', 'pending')->where('gateway', 'manual')
            ->update(['status' => 'rejected', 'reject_reason' => mb_substr($reason, 0, 255), 'updated_at' => now()]);
        if (!$n) throw new \DomainException('لا يمكن رفض هذه الدفعة.', 422);
        $p = $this->find($paymentId);
        $this->notifier->notify($p->user_id, 'member_payment', 'تم رفض إيصال الدفع', $reason, '/member/services');
        return $p;
    }

    public function cancel(int $userId, int $paymentId): void
    {
        $n = DB::table('member_payments')->where('id', $paymentId)->where('user_id', $userId)->where('status', 'pending')
            ->update(['status' => 'cancelled', 'updated_at' => now()]);
        if (!$n) throw new \DomainException('لا يمكن إلغاء هذه الدفعة.', 422);
    }

    /**
     * يعلّم الدفعة مدفوعة ويفعّل الاشتراك — لازم جوه transaction. idempotent: لو اتأكدت قبل كده بيرمي 422.
     * @param array<int,string> $fromStatuses
     */
    private function markPaid(int $paymentId, array $extra, array $fromStatuses): void
    {
        $p = DB::table('member_payments')->where('id', $paymentId)->lockForUpdate()->first();
        if (!$p || !in_array($p->status, $fromStatuses, true)) throw new \DomainException('الدفعة غير قابلة للتأكيد.', 422);
        $req = DB::table('member_service_requests')->where('id', $p->request_id)->lockForUpdate()->first();
        if (!$req) throw new \DomainException('الطلب غير موجود.', 404);

        $now = now();
        $end = null;
        $start = $now;
        if (($p->billing ?: 'once') === 'monthly') {
            $days = (int) ($req->duration_days ?: config('member.monthly_days', 30));
            // لو لسه ساري، التجديد بيتضاف على آخر انتهاء مش على النهارده.
            $base = ($req->status === 'approved' && $req->expires_at && Carbon::parse($req->expires_at)->gt($now)) ? Carbon::parse($req->expires_at) : $now;
            $start = $base;
            $end = $base->copy()->addDays($days);
        }
        DB::table('member_payments')->where('id', $paymentId)->update($extra + [
            'status' => 'paid', 'paid_at' => $now, 'reject_reason' => null,
            'receipt_no' => 'MR-' . $now->format('Y') . '-' . str_pad((string) $paymentId, 6, '0', STR_PAD_LEFT),
            'period_start' => $start, 'period_end' => $end, 'updated_at' => $now,
        ]);
        DB::table('member_service_requests')->where('id', $req->id)->update([
            'status' => 'approved', 'activated_at' => $req->activated_at ?: $now, 'expires_at' => $end,
            'reminded_at' => null, 'note' => null, 'updated_at' => $now,
        ]);
    }

    // ───────── Paymob ─────────

    private function startPaymob(int $userId, object $req, float $amount): array
    {
        $c = (array) config('member.paymob');
        $base = rtrim((string) $c['base_url'], '/');
        $currency = (string) config('member.currency', 'EGP');
        $cents = (int) round($amount * 100);

        // محاولات Paymob المعلّقة القديمة للطلب دي بتتلغي (الجديدة بتاخد مكانها).
        DB::table('member_payments')->where('request_id', $req->id)->where('gateway', 'paymob')->where('status', 'pending')
            ->update(['status' => 'cancelled', 'updated_at' => now()]);

        $ref = 'mp-' . $req->id . '-' . bin2hex(random_bytes(5));
        $id = DB::table('member_payments')->insertGetId($this->baseRow($userId, $req, $amount) + ['gateway' => 'paymob', 'method_label' => 'Paymob', 'gateway_ref' => $ref]);

        try {
            $token = Http::timeout(15)->acceptJson()->post("$base/api/auth/tokens", ['api_key' => $c['api_key']])->throw()->json('token');
            $orderId = Http::timeout(15)->acceptJson()->post("$base/api/ecommerce/orders", [
                'auth_token' => $token, 'delivery_needed' => false, 'amount_cents' => $cents, 'currency' => $currency,
                'merchant_order_id' => $ref, 'items' => [],
            ])->throw()->json('id');
            $u = DB::table('users')->where('id', $userId)->first(['full_name', 'email', 'phone']);
            $name = trim((string) ($u->full_name ?? '')) ?: 'Member';
            $parts = preg_split('/\s+/', $name, 2);
            $payKey = Http::timeout(15)->acceptJson()->post("$base/api/acceptance/payment_keys", [
                'auth_token' => $token, 'amount_cents' => $cents, 'expiration' => 3600, 'order_id' => $orderId,
                'currency' => $currency, 'integration_id' => (int) $c['integration_id'],
                'billing_data' => [
                    'first_name' => $parts[0] ?: 'Member', 'last_name' => $parts[1] ?? 'NA', 'email' => $u->email ?? 'NA',
                    'phone_number' => $u->phone ?: 'NA', 'apartment' => 'NA', 'floor' => 'NA', 'street' => 'NA', 'building' => 'NA',
                    'shipping_method' => 'NA', 'postal_code' => 'NA', 'city' => 'NA', 'country' => 'EG', 'state' => 'NA',
                ],
            ])->throw()->json('token');
            if (!$token || !$orderId || !$payKey) throw new \RuntimeException('Incomplete Paymob response.');
        } catch (\Throwable $e) {
            Log::warning('Paymob start failed: ' . $e->getMessage());
            DB::table('member_payments')->where('id', $id)->update(['status' => 'failed', 'updated_at' => now()]);
            throw new \DomainException('تعذّر بدء الدفع الإلكتروني. جرّب لاحقًا أو استخدم الدفع اليدوي.', 502);
        }
        DB::table('member_payments')->where('id', $id)->update(['gateway_order_id' => (string) $orderId, 'updated_at' => now()]);
        return ['payment' => $this->find($id), 'redirect_url' => "$base/api/acceptance/iframes/{$c['iframe_id']}?payment_token=$payKey"];
    }

    /** يتحقق من توقيع Paymob (HMAC-SHA512) على حقول المعاملة بالترتيب الرسمي. */
    public function paymobSignatureValid(array $obj, string $hmac): bool
    {
        $secret = (string) config('member.paymob.hmac_secret');
        if ($secret === '' || $hmac === '') return false;
        $keys = ['amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction', 'id', 'integration_id', 'is_3d_secure',
            'is_auth', 'is_capture', 'is_refunded', 'is_standalone_payment', 'is_voided', 'order.id', 'owner', 'pending',
            'source_data.pan', 'source_data.sub_type', 'source_data.type', 'success'];
        $str = '';
        foreach ($keys as $k) {
            $v = data_get($obj, $k);
            $str .= is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
        }
        return hash_equals(hash_hmac('sha512', $str, $secret), strtolower($hmac));
    }

    /** معالجة webhook المعاملة. التوقيع اتفحص قبل كده. */
    public function handlePaymobTransaction(array $obj): void
    {
        $ref = (string) data_get($obj, 'order.merchant_order_id');
        $p = $ref !== '' ? DB::table('member_payments')->where('gateway', 'paymob')->where('gateway_ref', $ref)->first() : null;
        if (!$p) return;
        if ($p->status === 'paid') return; // webhook متكرر

        $ok = data_get($obj, 'success') === true && data_get($obj, 'pending') !== true
            && data_get($obj, 'is_voided') !== true && data_get($obj, 'is_refunded') !== true;
        if (!$ok) {
            if ($p->status === 'pending') {
                DB::table('member_payments')->where('id', $p->id)->update(['status' => 'failed', 'updated_at' => now()]);
            }
            return;
        }
        // لازم المبلغ والعملة يطابقوا اللي اتسجّل عندنا.
        if ((int) data_get($obj, 'amount_cents') !== (int) round(((float) $p->amount) * 100) || strtoupper((string) data_get($obj, 'currency')) !== strtoupper($p->currency)) {
            Log::warning('Paymob amount mismatch for member payment ' . $p->id);
            return;
        }
        try {
            DB::transaction(fn () => $this->markPaid($p->id, ['gateway_txn_id' => (string) data_get($obj, 'id')], ['pending', 'cancelled', 'failed']));
        } catch (\DomainException $e) {
            return;
        }
        $paid = $this->find($p->id);
        $this->notifier->notify($paid->user_id, 'member_payment', 'تم الدفع وتفعيل ' . (self::SERVICES[$paid->service] ?? $paid->service), 'رقم الإيصال: ' . $paid->receipt_no, '/member/services');
    }

    // ───────── قراءة ─────────

    public function find(int $id): ?object
    {
        return DB::table('member_payments')->where('id', $id)->first();
    }

    public function forUser(int $userId): \Illuminate\Support\Collection
    {
        return DB::table('member_payments')->where('user_id', $userId)->orderByDesc('id')->limit(200)->get($this->publicCols());
    }

    /** أعمدة آمنة للعرض (من غير مسار الملف الداخلي). */
    public function publicCols(): array
    {
        return ['id', 'request_id', 'service', 'plan_id', 'billing', 'amount', 'currency', 'gateway', 'method_label', 'status', 'reference',
            'proof_name', 'reject_reason', 'paid_at', 'receipt_no', 'period_start', 'period_end', 'created_at'];
    }

    public function receipt(int $userId, int $paymentId): array
    {
        $p = DB::table('member_payments as p')->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.id', $paymentId)->where('p.user_id', $userId)->where('p.status', 'paid')
            ->first(['p.*', 'u.full_name', 'u.email']);
        if (!$p) throw new \DomainException('الإيصال غير متاح.', 404);
        return [
            'receipt_no' => $p->receipt_no, 'member' => $p->full_name, 'email' => $p->email,
            'service' => $p->service, 'service_label' => self::SERVICES[$p->service] ?? $p->service,
            'billing' => $p->billing, 'amount' => (float) $p->amount, 'currency' => $p->currency,
            'method' => $p->method_label, 'reference' => $p->reference ?: $p->gateway_txn_id,
            'paid_at' => $p->paid_at, 'period_start' => $p->period_start, 'period_end' => $p->period_end,
        ];
    }

    /** مسار ملف الإيصال على الديسك (للمالك أو الأدمن). null لو مش موجود. */
    public function proofPath(object $p): ?array
    {
        $rel = \App\Support\SafePath::clean((string) $p->proof_path);
        $full = $rel ? FileUploadService::diskDir(dirname($rel)) . '/' . basename($rel) : null;
        return ($full && is_file($full)) ? ['path' => $full, 'name' => $p->proof_name ?: basename($full), 'mime' => $p->proof_mime ?: 'application/octet-stream'] : null;
    }

    // ───────── انتهاء الاشتراكات ─────────

    /** @return array{expired:int,reminded:int} */
    public function expireDue(): array
    {
        $expired = 0;
        $due = DB::table('member_service_requests')->where('status', 'approved')->whereNotNull('expires_at')->where('expires_at', '<=', now())->get();
        foreach ($due as $r) {
            $n = DB::table('member_service_requests')->where('id', $r->id)->where('status', 'approved')->where('expires_at', '<=', now())
                ->update(['status' => 'expired', 'updated_at' => now()]);
            if ($n) {
                $expired++;
                $this->notifier->notify($r->user_id, 'member_request', 'انتهى اشتراك ' . (self::SERVICES[$r->service] ?? $r->service), 'جدّد الاشتراك لإعادة تفعيل الخدمة.', '/member/services');
            }
        }

        $reminded = 0;
        $soon = DB::table('member_service_requests')->where('status', 'approved')->whereNotNull('expires_at')->whereNull('reminded_at')
            ->where('expires_at', '>', now())->where('expires_at', '<=', now()->addDays((int) config('member.expiry_reminder_days', 3)))->get();
        foreach ($soon as $r) {
            DB::table('member_service_requests')->where('id', $r->id)->update(['reminded_at' => now()]);
            $this->notifier->notify($r->user_id, 'member_request', 'اشتراك ' . (self::SERVICES[$r->service] ?? $r->service) . ' هينتهي قريبًا', 'ينتهي في ' . Carbon::parse($r->expires_at)->format('Y-m-d'), '/member/services');
            $reminded++;
        }
        return ['expired' => $expired, 'reminded' => $reminded];
    }

    private function notifyAdmins(string $type, string $title, ?string $body = null): void
    {
        $admins = DB::table('user_roles as u')->join('roles as r', 'r.id', '=', 'u.role_id')->whereIn('r.slug', ['admin', 'super_admin'])->distinct()->pluck('u.user_id');
        foreach ($admins as $a) $this->notifier->notify($a, $type, $title, $body, '/admin/member-requests');
    }
}
