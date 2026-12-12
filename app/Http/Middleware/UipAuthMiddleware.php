<?php

namespace App\Http\Middleware;

use App\Services\UipJwtService;
use Closure;
use Illuminate\Http\Request;

/**
 * يطابق سلوك AuthMiddleware القديمة لكن بس على الجزء الخاص بـ Bearer
 * token (JSON API) — التحقق من الـ session cookie للويب الـ server-rendered
 * مش منقول هنا لأننا بنغطي الـ React SPA بس.
 *
 * لو التوكن صالح، بيحط $request->attributes: uip_user_id و uip_role
 * (بديل بسيط عن Auth::user() لحد ما نربط Guard كامل).
 */
class UipAuthMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        $header = $request->header('Authorization', '');

        if (!str_starts_with($header, 'Bearer ')) {
            return response()->json([
                'success' => false,
                'message' => 'Authentication required.',
                'data'    => null,
                'errors'  => null,
                'meta'    => (object) [],
            ], 401);
        }

        $token = substr($header, 7);
        $claims = UipJwtService::decodeAccess($token);

        if (!$claims || !isset($claims['sub'])) {
            return response()->json([
                'success' => false,
                'message' => 'Your session has expired. Please log in again.',
                'data'    => null,
                'errors'  => null,
                'meta'    => (object) [],
            ], 401);
        }

        // وضع الصيانة — بيتطبق على كل ريكوست محمي، فأي مستخدم غير أدمن (حتى لو كان مسجّل دخول من قبل التفعيل)
        // بياخد 503 + errors.code=maintenance_mode والفرونت بيخرّجه. الأدمن بس مستثنى، وlogout متاح عشان الخروج يشتغل.
        $maintenance = app(\App\Services\MaintenanceModeService::class);
        if (!$request->is('api/v1/auth/logout') && $maintenance->blocksRole((string) ($claims['role'] ?? ''))) {
            return $maintenance->response($request->header('X-Locale', 'en') === 'ar' ? 'ar' : 'en');
        }

        // Device Restrictions Policy — بتتطبق على كل ريكوست محمي، فالجلسات اللي كانت
        // شغالة على نوع جهاز اتحظر بعد كده بتتقطع فورًا (مش بس اللوجين الجديد).
        $devicePolicy = app(\App\Services\DeviceRestrictionPolicyService::class);
        $claimRole = (string) ($claims['role'] ?? '');
        if (!$devicePolicy->isAllowed($request->userAgent(), $claimRole)) {
            return response()->json([
                'success' => false,
                'message' => $devicePolicy->blockedMessage($request->header('X-Locale', 'en') === 'ar' ? 'ar' : 'en', $claimRole),
                'data'    => [
                    'device_blocked' => true,
                    'device_type'    => $devicePolicy->classify($request->userAgent()),
                    'role'           => $claimRole,
                ],
                'errors'  => ['code' => 'device_blocked'],
                'meta'    => (object) [],
            ], 403);
        }

        // IP allowlist بتاعة المنصة المعزولة: جلسة شغّالة من شبكة اتشالت من القايمة بتتقفل فورًا.
        if (\App\Services\Tenancy\TenantSecurity::ipBlocked($request->ip())) {
            return response()->json([
                'success' => false,
                'message' => 'Access from this network is not allowed on this platform.',
                'data'    => null,
                'errors'  => ['code' => 'ip_not_allowed'],
                'meta'    => (object) [],
            ], 403);
        }

        // قاعدة الـ IP الخاصة بالحساب (وضع "كل الدخول"): جلسة شغّالة من IP برّه القايمة بتتقفل فورًا. تسجيل الخروج متاح عشان الخروج يشتغل.
        if (!$request->is('api/v1/auth/logout')
            && app(\App\Services\AccountAccessPolicyService::class)->ipDenial((int) $claims['sub'], $request->ip(), 'session')) {
            return response()->json([
                'success' => false,
                'message' => $request->header('X-Locale', 'en') === 'ar'
                    ? 'صاحب الحساب حدّد عناوين IP معيّنة للوصول، وعنوانك الحالي غير مسموح.'
                    : 'The account owner restricted access to specific IP addresses, and yours is not allowed.',
                'data'    => null,
                'errors'  => ['code' => 'account_ip_not_allowed'],
                'meta'    => (object) [],
            ], 403);
        }

        // جلسة اتلغت من بورتال الأمان (أو خلصت) => الـ access token بيبطل فورًا.
        $sid = isset($claims['sid']) ? (int) $claims['sid'] : null;
        // توكن من غير sid مينفعش يتلغى بالـ logout — نرفضه لو AUTH_REQUIRE_SID=true.
        if (!$sid && (bool) config('security.jwt.require_sid', false)) {
            return response()->json([
                'success' => false,
                'message' => 'Your session has expired. Please log in again.',
                'data'    => null,
                'errors'  => null,
                'meta'    => (object) [],
            ], 401);
        }
        if ($sid) {
            $sessions = app(\App\Services\UserSessionService::class);
            if (!$sessions->isActive($sid)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This session was ended. Please log in again.',
                    'data'    => null,
                    'errors'  => null,
                    'meta'    => (object) [],
                ], 401);
            }
            $sessions->touch($sid);
            $request->attributes->set('uip_session_id', $sid);

            // جهاز مربوط بـ QR (ثانوي): ممنوع من الأفعال الحساسة (كلمة السر/2FA/الإيميل/الأجهزة…) — فحص مركزي على كل الأدوار.
            if (\App\Http\Middleware\UipPrimaryDeviceMiddleware::deniesLinked($request) && $sessions->isQrLinkedStrict($sid)) {
                \App\Support\SecurityLog::write('Privileged action refused - device was linked by QR', [
                    'user_id' => (int) ($claims['sub'] ?? 0), 'sid' => $sid,
                    'route' => $request->method() . ' ' . $request->path(), 'ip' => $request->ip(),
                ]);

                return \App\Http\Middleware\UipPrimaryDeviceMiddleware::refuse($request);
            }
        }

        // حساب اتحذف/اتوقف/اتحظر (مثلاً الجامعة اتحذفت وطلابها اتوقفوا) => الـ token
        // بيبطل فورًا بدل ما يفضل شغال لحد ما يخلص.
        // كاش 10 ثواني لحالة الحساب: كان استعلام users في كل ريكويست محمي (مع 10k مستخدم = آلاف الاستعلامات/ثانية).
        $uid = (int) $claims['sub'];
        try {
            $acc = \Illuminate\Support\Facades\Cache::remember('acct:status:' . \App\Services\Tenancy\TenantContext::ns() . $uid, 10, function () use ($uid) {
                // first() من غير قايمة أعمدة: tokens_valid_after (المرحلة 5) تتجاب لو العمود موجود، ومن غير ما الكود يقع قبل الـ migration.
                $r = \Illuminate\Support\Facades\DB::table('users')->where('id', $uid)->first();
                return $r ? ['status' => $r->status, 'deleted_at' => $r->deleted_at, 'tokens_valid_after' => $r->tokens_valid_after ?? null] : false;
            });
            $account = $acc ? (object) $acc : null;
        } catch (\Throwable $e) {
            $account = \Illuminate\Support\Facades\DB::table('users')->where('id', $uid)->first(['status', 'deleted_at']);
        }
        // "خروج من كل الأجهزة": أي access token صدر قبل tokens_valid_after بيبطل (حتى لو من غير sid).
        $cutoff = $account->tokens_valid_after ?? null;
        if ($account && $cutoff && (int) ($claims['iat'] ?? 0) < strtotime((string) $cutoff . ' UTC')) {
            return response()->json([
                'success' => false,
                'message' => 'This session was ended. Please log in again.',
                'data'    => null,
                'errors'  => null,
                'meta'    => (object) [],
            ], 401);
        }
        if (!$account || $account->deleted_at !== null || in_array($account->status, ['suspended', 'banned'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Your account is no longer active. Please contact platform support.',
                'data'    => null,
                'errors'  => ['code' => 'account_inactive'],
                'meta'    => (object) [],
            ], 401);
        }

        $request->attributes->set('uip_user_id', (int) $claims['sub']);
        $request->attributes->set('uip_role', (string) ($claims['role'] ?? ''));

        // مساحة مشتركة (/w/<slug> أو دومين عميل): حساب مش عضو فيها مبيستخدمهاش حتى لو معاه توكن صالح من المنصة.
        if ($wsDeny = \App\Services\Tenancy\WorkspaceAccess::check($request, (int) $claims['sub'], (string) ($claims['role'] ?? ''))) {
            return response()->json([
                'success' => false,
                'message' => $request->header('X-Locale', 'en') === 'ar' ? $wsDeny['message_ar'] : $wsDeny['message_en'],
                'data'    => null,
                'errors'  => ['code' => $wsDeny['code']],
                'meta'    => (object) [],
            ], 403);
        }

        // MFA Requirements Policy — لو دور المستخدم ملزم بـ 2FA ومفعّلهوش وخلصت مهلة التسجيل،
        // كل الـ API بيتقفل ماعدا /auth/* (منها endpoints تفعيل 2FA + logout + permissions)
        // و /session/* (heartbeat/release) لحد ما يفعّل 2FA. بتتطبق على كل ريكوست محمي
        // فالجلسات المفتوحة بتتقيّد فورًا لما السياسة تتغير.
        if (!$request->is('api/v1/auth/*', 'api/v1/session/*')) {
            $mfa = app(\App\Services\MfaPolicyService::class)->status((int) $claims['sub'], $claimRole);
            if ($mfa['restricted']) {
                $ar = $request->header('X-Locale', 'en') === 'ar';
                return response()->json([
                    'success' => false,
                    'message' => $ar
                        ? 'يجب تفعيل المصادقة الثنائية (2FA) قبل متابعة استخدام المنصة.'
                        : 'You must enable two-factor authentication before you can keep using the platform.',
                    'data'    => $mfa,
                    'errors'  => ['code' => 'mfa_setup_required'],
                    'meta'    => (object) [],
                ], 403);
            }
        }

        // الحساب مش مرتبط بجامعة => مفيش استخدام للمنصة غير البروفايل/طلب الانضمام/الإشعارات لحد ما الجامعة أو الكلية
        // توافق، أو أدمن/جامعة/كلية يمنحه ميزات (رسائل/اجتماعات/مشاريع/جهازي...). شوف AccountAccessGate.
        [$allowed, $gate, $feature] = app(\App\Services\AccountAccessGate::class)->check((int) $claims['sub'], $claimRole, $request->path());
        if (!$allowed) {
            $ar = $request->header('X-Locale', 'en') === 'ar';
            return response()->json([
                'success' => false,
                'message' => $ar
                    ? 'حسابك غير مرتبط بجامعة. يجب أن تنضم إلى جامعة وتنتظر موافقتها، أو تحصل على صلاحية من الإدارة/الجامعة/الكلية قبل استخدام هذه الميزة.'
                    : 'Your account is not linked to a university. Join a university and wait for its approval, or get access from the admin, university or faculty, before using this feature.',
                'data'    => $gate + ['required_feature' => $feature],
                'errors'  => ['code' => 'university_approval_required', 'feature' => $feature],
                'meta'    => (object) [],
            ], 403);
        }

        // سياسات خدمات الموظفين (جامعة/كلية/وظيفة/موظف): خدمة معطّلة أو للقراءة بس بتتقفل فورًا حتى على الجلسات المفتوحة.
        if ($claimRole === 'employee' && ($svc = app(\App\Services\StaffServicePolicyService::class)->check((int) $claims['sub'], $request->path(), $request->method()))) {
            $ar = $request->header('X-Locale', 'en') === 'ar';
            $blocked = $svc['code'] === 'staff_service_blocked';
            $needsPermission = $svc['code'] === 'staff_permission_required';
            return response()->json([
                'success' => false,
                'message' => $needsPermission
                    ? ($ar ? 'هذه الخدمة غير مفتوحة لحسابك. اطلب الصلاحية من الجهة المسؤولة عنك.' : 'This service is not enabled for your account. Request access from your administration.')
                    : ($ar
                        ? ($blocked ? 'هذه الخدمة معطّلة لحسابك بقرار من الإدارة.' : 'هذه الخدمة للقراءة فقط على حسابك بقرار من الإدارة.')
                        : ($blocked ? 'This service is disabled for your account by your administration.' : 'This service is read-only for your account by your administration.')),
                'data'    => ['service' => $svc['service'], 'mode' => $svc['mode'], 'source' => $svc['source'], 'reason' => $svc['reason'], 'permission' => $svc['permission'] ?? null],
                'errors'  => ['code' => $svc['code'], 'service' => $svc['service']],
                'meta'    => (object) [],
            ], 403);
        }

        if (\App\Services\MemberAccess::blocks($request, (string) $request->attributes->get('uip_role', ''))) {
            return response()->json(['success' => false, 'message' => 'This service is not enabled for your account.'], 403);
        }

        return $next($request);
    }
}
