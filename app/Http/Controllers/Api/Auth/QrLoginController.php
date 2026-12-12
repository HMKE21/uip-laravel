<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountLockoutService;
use App\Services\Identity\LoginHistoryService;
use App\Services\QrLoginAlertService;
use App\Services\QrLoginService;
use App\Services\QrLoginSettingsService;
use App\Services\RoleService;
use App\Support\OtpGuard;
use App\Support\PlatformPolicy;
use App\Support\SecurityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * الدخول بـ QR (زي واتساب ويب) — شوف QrLoginService.
 *
 *  جهاز جديد (بدون تسجيل دخول):
 *    POST /auth/qr/start                      -> { qr_id, payload, poll_secret, expires_in }
 *    POST /auth/qr/status  { qr_id, secret }  -> { status, account?, otp_length?, attempts_left? }
 *    POST /auth/qr/verify  { qr_id, secret, otp } -> نفس رد /auth/login (توكنز) عن طريق LoginController::finishLogin
 *    POST /auth/qr/cancel  { qr_id, secret }
 *  جهاز أساسي (uip.auth):
 *    POST /auth/qr/scan    { payload }        -> بيانات الجهاز الطالب (لسه مفيش كود)
 *    POST /auth/qr/approve { qr_id, password } -> { otp, expires_in }  (بعد الموافقة الصريحة + باسورد الحساب؛ حساب من غير باسورد (Google) الجلسة نفسها كفاية)
 *    POST /auth/qr/deny    { qr_id }
 *
 *
 *  الاتجاه العكسي (الجهاز المسجّل دخول بيعرض QR، والجديد بيفتح الكاميرا ويمسحه):
 *    POST /auth/qr/offer        (uip.auth)           -> { qr_id, payload, expires_in }
 *    POST /auth/qr/offer-status { qr_id } (uip.auth) -> { status: offered|scanned|approved|..., requester? }
 *    POST /auth/qr/claim        { payload } (جهاز جديد) -> { qr_id, poll_secret, account, expires_in }  وبعدها status/verify زي الاتجاه الأصلي
 *    والموافقة (approve) / الرفض (deny) من الجهاز الأساسي نفسها.
 *
 *  إعدادات (uip.auth): GET/POST /auth/qr/settings -> { enabled, close_linked, platform_enabled, close_linked_forced, ... }
 *  الجهاز اللي دخل بالـ QR مينفعش يربط أجهزة تانية (offer/scan/approve بترفض بـ linked_device).
 *  الضوابط: إعداد المستخدم + سياسة الأدمن (QrLoginSettingsService)، حد طلبات لكل مستخدم (offer/scan/approve)،
 *  و2FA لو الأدمن فعّل qr_require_2fa أو الدور ملزم بـ 2FA بسياسة الأمان (مبيتخطّاش).
 *
 * حسابات الستاف (admin / security...) مبتدخلش بـ QR، وفي المنصات المعزولة (tenant) الدخول بيعدّي على نفس سياسات finishLogin.
 */
class QrLoginController extends Controller
{
    private const STAFF_ROLES = ['admin', 'data_analyst', 'security_admin', 'security_officer'];

    public function __construct(
        private QrLoginService $qr,
        private LoginController $login,
        private RoleService $roles,
        private AccountLockoutService $lockout,
        private LoginHistoryService $history,
        private QrLoginAlertService $alerts,
        private QrLoginSettingsService $settings
    ) {
    }

    private function ar(Request $r): bool
    {
        return $r->header('X-Locale', 'en') === 'ar';
    }

    private function fail(Request $r, string $code, int $status = 422)
    {
        $ar = $this->ar($r);
        $msg = match ($code) {
            'expired'      => $ar ? 'انتهت صلاحية الرمز. اطلب رمز QR جديد.' : 'This code has expired. Request a new QR code.',
            'used'         => $ar ? 'تم استخدام هذا الرمز بالفعل.' : 'This code has already been used.',
            'denied'       => $ar ? 'تم رفض طلب الدخول من الجهاز الأساسي.' : 'The sign-in request was declined on your other device.',
            'burned'       => $ar ? 'محاولات خاطئة كثيرة. تم إلغاء الطلب، اطلب رمز QR جديد.' : 'Too many wrong attempts. The request was cancelled; request a new QR code.',
            'not_approved' => $ar ? 'لم تتم الموافقة على الطلب بعد.' : 'The request has not been approved yet.',
            'country'      => $ar ? 'المنصة لا تسمح بربط جهاز في دولة مختلفة عن دولتك.' : 'The platform does not allow linking a device in a different country than yours.',
            'primary_gone' => $ar ? 'الجهاز الأساسي سجّل خروجه قبل إتمام الربط. ابدأ من جديد من جهاز مسجّل دخوله.' : 'Your main device signed out before linking finished. Start again from a signed-in device.',
            'device_limit_reached' => $ar ? 'وصلت للحد الأقصى للأجهزة. سجّل خروج جهاز من جهازك الأساسي أولًا (الربط بالـ QR مبيطردش أجهزتك).' : 'You reached the device limit. Sign a device out from your main device first (QR linking never signs your devices out).',
            'linked_device' => $ar ? 'ده جهاز مربوط بالـ QR، ومينفعش يربط أجهزة تانية. استخدم الجهاز الأساسي.' : 'This device was signed in with a QR code, so it cannot link other devices. Use your main device.',
            'staff'        => $ar ? 'هذا النوع من الحسابات لا يدخل بالـ QR.' : 'This account type cannot sign in with a QR code.',
            'qr_disabled_platform' => $ar ? 'الدخول بالـ QR متوقف حاليًا من إدارة المنصة.' : 'QR sign-in is currently turned off by the platform administrators.',
            'qr_disabled_user'     => $ar ? 'الدخول بالـ QR متوقف لهذا الحساب. فعّله من الإعدادات ▸ الأمان والأجهزة.' : 'QR sign-in is turned off for this account. Turn it on in Settings > Security & devices.',
            'busy'         => $ar ? 'الخدمة مشغولة، حاول مرة أخرى.' : 'Busy, please try again.',
            default        => $ar ? 'طلب غير صالح.' : 'Invalid request.',
        };
        return $this->apiError($msg, ['code' => $code], $status);
    }

    /** الدخول بالـ QR مقفول (سياسة المنصة أو اختيار صاحب الحساب)؟ يرجّع رد 403 أو null. */
    private function disabled(Request $request, int $uid)
    {
        $why = $this->settings->denialFor($uid);
        if ($why === null) {
            return null;
        }
        SecurityLog::write('QR request refused - QR sign-in disabled', ['user_id' => $uid, 'by' => $why, 'ip' => $request->ip()]);

        return $this->fail($request, 'qr_disabled_' . $why, 403);
    }

    /** الجهاز المربوط بـ QR مينفعش يربط أجهزة تانية (offer / scan / approve): مفيش سلسلة أجهزة. */
    private function linkedDeviceBlock(Request $request, int $uid)
    {
        if (!app(\App\Services\UserSessionService::class)->isQrLinked((int) $request->attributes->get('uip_session_id'))) {
            return null;
        }
        SecurityLog::write('QR request refused - device itself was linked by QR', ['user_id' => $uid, 'ip' => $request->ip()]);

        return $this->fail($request, 'linked_device', 403);
    }

    /** حد طلبات لكل مستخدم في الدقيقة (offer / scan / approve / claim) — فوق حد الـ IP في الـ routes، عشان حد مايغرقش جهازك بطلبات. */
    private function rateLimited(Request $request, int $uid)
    {
        try {
            $key = 'qr_user:' . $uid;
            if (RateLimiter::tooManyAttempts($key, $this->settings->ratePerMinute())) {
                $wait = RateLimiter::availableIn($key);
                SecurityLog::write('QR request refused - per-user rate limit', ['user_id' => $uid, 'ip' => $request->ip()]);
                $ar = $this->ar($request);

                return $this->apiError(
                    $ar ? 'طلبات QR كثيرة على هذا الحساب. حاول بعد ' . max(1, $wait) . ' ثانية.' : 'Too many QR requests for this account. Try again in ' . max(1, $wait) . ' second(s).',
                    ['code' => 'rate_limited', 'retry_after' => $wait],
                    429
                );
            }
            RateLimiter::hit($key, 60);
        } catch (\Throwable) {
            // الكاش وقع: حد الـ IP لسه شغال، ومينفعش نقفل الناس بسبب عطل
        }

        return null;
    }

    /** لازم كود 2FA مع الدخول بالـ QR؟ سياسة الأمان للدور (إجباري، مبيتخطّاش) أو إعداد الأدمن qr_require_2fa. */
    private function needsTwoFactor(int $uid, string $role): bool
    {
        try {
            if (app(\App\Services\MfaPolicyService::class)->status($uid, $role)['required']) {
                return true;
            }
        } catch (\Throwable $e) {
            // مش عارفين نتأكد: الأحوط نطلب الـ 2FA (finishLogin بيعدّي اللي مفعّلهوش أصلًا)
            \Illuminate\Support\Facades\Log::warning('QR MFA policy check failed: ' . $e->getMessage());

            return true;
        }

        return PlatformPolicy::flag('qr_require_2fa');
    }

    private function staff(string $role): bool
    {
        return !\App\Services\Tenancy\TenantContext::active() && in_array($role, self::STAFF_ROLES, true);
    }

    /**
     * إعادة تحقق قبل الموافقة: جهاز أساسي مفتوح ومتساب مينفعش يربط جهاز غريب بضغطة واحدة.
     * الغلط بيتعدّ (OtpGuard) وبعد الحد بيتحظر مؤقتًا؛ ومبيحرقش طلب الـ QR نفسه.
     * حساب من غير باسورد (دخول Google...) الجلسة نفسها كفاية — نفس قاعدة قفل سطح المكتب (DesktopSettingsApiController::accountOk).
     */
    private function confirmPassword(Request $request, int $uid)
    {
        $user = User::find($uid);
        if (!$user || empty($user->password_hash)) {
            return null;
        }
        $ar = $this->ar($request);
        $scope = 'qr_approve:' . $uid;
        $secs = OtpGuard::blockedSeconds($scope);
        if ($secs > 0) {
            return $this->apiError(OtpGuard::message($ar, $secs), ['code' => 'blocked', 'retry_after' => $secs], 429);
        }
        $given = $request->input('password');
        if (!is_string($given) || $given === '') {
            return $this->apiError($ar ? 'اكتب كلمة سر حسابك لتأكيد الموافقة.' : 'Enter your account password to confirm.', ['code' => 'password_required'], 422);
        }
        if (!password_verify($given, (string) $user->password_hash)) {
            SecurityLog::write('QR approve refused - wrong password', ['user_id' => $uid, 'ip' => $request->ip()]);
            $secs = OtpGuard::recordFailure($scope);
            if ($secs > 0) {
                return $this->apiError(OtpGuard::message($ar, $secs), ['code' => 'blocked', 'retry_after' => $secs], 429);
            }
            return $this->apiError($ar ? 'كلمة السر غير صحيحة.' : 'Wrong password.', ['code' => 'wrong_password'], 422);
        }
        OtpGuard::recordSuccess($scope);

        return null;
    }

    // ───────────── الجهاز الجديد ─────────────

    public function start(Request $request)
    {
        if (\App\Services\Tenancy\TenantSecurity::ipBlocked($request->ip(), null, true)) {
            return $this->fail($request, 'invalid', 403);
        }
        if (!$this->settings->platformEnabled()) {
            return $this->fail($request, 'qr_disabled_platform', 403);
        }
        return $this->apiSuccess($this->qr->start($request));
    }

    public function status(Request $request)
    {
        $r = $this->qr->status($request, (string) $request->input('qr_id'), (string) $request->input('secret'));
        if (!$r['ok']) {
            return $this->fail($request, $r['code']);
        }
        unset($r['ok']);
        return $this->apiSuccess($r);
    }

    public function cancel(Request $request)
    {
        $this->qr->cancel($request, (string) $request->input('qr_id'), (string) $request->input('secret'));
        return $this->apiSuccess(null);
    }

    public function verify(Request $request)
    {
        $locale = $this->ar($request) ? 'ar' : 'en';
        $r = $this->qr->verify($request, (string) $request->input('qr_id'), (string) $request->input('secret'), preg_replace('/\D/', '', (string) $request->input('otp')));

        if (!$r['ok']) {
            $code = $r['code'];
            if ($code === 'burned') {
                SecurityLog::write('QR login burned - too many wrong codes', ['user_id' => $r['user_id'] ?? null, 'ip' => $request->ip()]);
                if (!empty($r['user_id'])) {
                    $this->alerts->burned((int) $r['user_id'], $r['requester'] ?? []);
                }
                $this->history->record($request, $r['user_id'] ?? null, false, 'qr', 'qr_burned');
                return $this->fail($request, 'burned', 429);
            }
            if ($code === 'wrong') {
                $ar = $locale === 'ar';
                return $this->apiError(
                    $ar ? 'الكود غير صحيح.' : 'Wrong code.',
                    ['code' => 'wrong', 'attempts_left' => $r['attempts_left']],
                    422
                );
            }
            return $this->fail($request, $code);
        }

        $user = User::find($r['user_id']);
        if (!$user) {
            return $this->fail($request, 'invalid');
        }
        $role = $r['role'];
        // الدور اتحدد من جلسة الجهاز الأساسي؛ بنتأكد إن الحساب لسه يملكه (ممكن اتغيّر أثناء الدقايق دي).
        $held = $this->roles->allRolesFor((int) $user->id);
        if (!in_array($role, $held, true)) {
            $role = $this->roles->primaryRoleFor((int) $user->id);
        }
        if ($off = $this->disabled($request, (int) $user->id)) {
            $this->history->record($request, (int) $user->id, false, 'qr', 'qr_disabled');
            return $off;
        }
        if ($this->staff($role)) {
            SecurityLog::write('QR login refused - staff account', ['user_id' => $user->id, 'ip' => $request->ip()]);
            $this->history->record($request, (int) $user->id, false, 'qr', 'staff_refused');
            return $this->fail($request, 'staff', 403);
        }
        $lock = $this->lockout->checkStatus($user, $locale);
        if ($lock['locked']) {
            $this->history->record($request, (int) $user->id, false, 'qr', 'locked');
            return $this->apiError($lock['message'], null, 422);
        }
        if (in_array($user->status, ['suspended', 'banned'], true)) {
            $this->history->record($request, (int) $user->id, false, 'qr', 'suspended');
            return $this->apiError('This account has been ' . $user->status . '. Contact support.', null, 422);
        }

        // الجهاز الأساسي لازم يكون لسه مسجّل دخول وبتاع نفس الحساب لحظة إتمام الربط (مش اتقفل في الدقايق دي).
        $primarySid = (int) ($r['primary_sid'] ?? 0);
        $svc = app(\App\Services\UserSessionService::class);
        if ($primarySid > 0) {
            $own = \Illuminate\Support\Facades\DB::table('user_sessions')->where('id', $primarySid)->where('user_id', $user->id)->exists();
            if (!$own || !$svc->isActive($primarySid)) {
                SecurityLog::write('QR link refused - primary session is gone', ['user_id' => $user->id, 'ip' => $request->ip()]);

                return $this->fail($request, 'primary_gone', 409);
            }
        }
        // الربط بالـ QR مبيطردش أي جهاز عادي/أساسي: لو الحد ممتلي بأجهزة عادية بيترفض بدل ما يطرد حد.
        if (!$svc->qrSlotAvailable((int) $user->id, $role)) {
            SecurityLog::write('QR link refused - device limit reached', ['user_id' => $user->id, 'ip' => $request->ip()]);

            return $this->fail($request, 'device_limit_reached', 409);
        }

        SecurityLog::write('QR login approved and code verified', ['user_id' => $user->id, 'ip' => $request->ip()]);
        // الاسم اللي صاحب الحساب سمّى بيه الجهاز (من الجهاز الأساسي): UserSessionService::start بيقراه من هنا ويحطه على الجلسة.
        if (!empty($r['device_name'])) {
            $request->attributes->set('uip_qr_device_name', $r['device_name']);
        }
        // الجلسة اللي هتتفتح دلوقتي بتتعلّم بـ login_method=qr (UserSessionService::start) عشان تظهر في "الأجهزة المربوطة بـ QR".
        $request->attributes->set('uip_login_method', 'qr');
        // الجهاز الأساسي اللي وافق: بيتسجّل على الجلسة الجديدة عشان "اقفل الأجهزة المربوطة لما الأساسي يخرج".
        $primary = (int) ($r['primary_sid'] ?? 0);
        if ($primary > 0) {
            $request->attributes->set('uip_qr_primary_session', $primary);
        }
        // الجهاز الأساسي المسجّل دخول + موافقة صريحة + OTP = عاملين، فبنعدّي 2FA — إلا لو الدور ملزم بـ 2FA بسياسة المنصة
        // أو الأدمن فعّل qr_require_2fa: ساعتها finishLogin بيطلب الكود. التعليم (qr + الجهاز الأساسي + الاسم) بيتشال جوّه
        // الـ challenge_token ويتكمّل في TwoFactorChallengeController.
        $needs2fa = $this->needsTwoFactor((int) $user->id, $role);
        $request->attributes->set('uip_qr_ctx', [
            'ps' => $primary,
            'dn' => $r['device_name'] ?? null,
            'rq' => $r['requester'] ?? [],
            'rk' => $r['risk'] ?? [],
        ]);
        $response = $this->login->finishLogin($request, $user, $role, $locale, !$needs2fa);
        // إشعار الأمان بس لو الدخول فعلًا اتم (توكنز اتصدرت) — مش لو اتمنع بسبب حد الأجهزة أو غيره.
        if ($response->getStatusCode() === 200 && !empty(($response->getData(true)['data'] ?? [])['access_token'])) {
            $this->alerts->signedIn((int) $user->id, $r['requester'] ?? [], $r['device_name'] ?? null, $r['risk'] ?? [], $locale);
        }
        return $response;
    }

    /** الاتجاه العكسي — الجهاز الجديد مسح QR معروض على جهاز أساسي. */
    public function claim(Request $request)
    {
        if (\App\Services\Tenancy\TenantSecurity::ipBlocked($request->ip(), null, true)) {
            return $this->fail($request, 'invalid', 403);
        }
        $r = $this->qr->claim($request, (string) $request->input('payload'));
        if (!$r['ok']) {
            SecurityLog::write('QR claim rejected', ['reason' => $r['code'], 'ip' => $request->ip()]);
            return $this->fail($request, $r['code']);
        }
        $uid = (int) $r['user_id'];
        if ($off = $this->disabled($request, $uid)) {
            $this->qr->deny($uid, $r['qr_id']);
            return $off;
        }
        // نفس سياسة الدولة بتاعة الاتجاه الأصلي: الطلب بيتحرق قبل ما يوصل لموافقة / كود.
        if (!empty($r['requester']['country_mismatch']) && PlatformPolicy::flag('qr_block_foreign_country')) {
            $this->qr->deny($uid, $r['qr_id']);
            SecurityLog::write('QR claim blocked - different country', ['user_id' => $uid, 'ip' => $request->ip()]);
            $this->alerts->blockedForeign($uid, $r['requester']);
            return $this->fail($request, 'country', 403);
        }
        $st = [];
        try {
            $st = $this->qr->status($request, $r['qr_id'], $r['poll_secret']); // بس عشان اسم الحساب المخفي للعرض؛ فشله مينفعش يوقّف الـ claim
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('QR claim account hint failed: ' . $e->getMessage());
        }

        return $this->apiSuccess([
            'qr_id'       => $r['qr_id'],
            'poll_secret' => $r['poll_secret'],
            'status'      => 'scanned',
            'account'     => $st['account'] ?? null,
            'expires_in'  => $r['expires_in'],
        ]);
    }

    // ───────────── الجهاز الأساسي (uip.auth) ─────────────

    /** الاتجاه العكسي — الجهاز الأساسي بيعرض QR. */
    public function offer(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $role = (string) $request->attributes->get('uip_role');
        if ($this->staff($role)) {
            return $this->fail($request, 'staff', 403);
        }
        if ($off = $this->disabled($request, $uid)) {
            return $off;
        }
        if ($chain = $this->linkedDeviceBlock($request, $uid)) {
            return $chain;
        }
        if ($limited = $this->rateLimited($request, $uid)) {
            return $limited;
        }
        SecurityLog::write('QR offered on primary device', ['user_id' => $uid, 'ip' => $request->ip()]);
        return $this->apiSuccess($this->qr->offer($uid, $role, (string) $request->ip(), (int) $request->attributes->get('uip_session_id')));
    }

    public function offerStatus(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $r = $this->qr->offerStatus($uid, (string) $request->input('qr_id'));
        if (!$r['ok']) {
            return $this->fail($request, $r['code']);
        }
        unset($r['ok']);
        return $this->apiSuccess($r);
    }

    public function scan(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $role = (string) $request->attributes->get('uip_role');
        if ($this->staff($role)) {
            return $this->fail($request, 'staff', 403);
        }
        if ($off = $this->disabled($request, $uid)) {
            return $off;
        }
        if ($chain = $this->linkedDeviceBlock($request, $uid)) {
            return $chain;
        }
        if ($limited = $this->rateLimited($request, $uid)) {
            return $limited;
        }
        $r = $this->qr->scan($uid, $role, (string) $request->input('payload'), (string) $request->ip(), (int) $request->attributes->get('uip_session_id'));
        if (!$r['ok']) {
            SecurityLog::write('QR scan rejected', ['user_id' => $uid, 'reason' => $r['code'], 'ip' => $request->ip()]);
            return $this->fail($request, $r['code']);
        }
        // سياسة المنصة: دولة الجهاز الجديد غير دولة الجهاز اللي مسح => الطلب بيتحرق قبل ما يوصل لموافقة / كود.
        // (لو أي من الدولتين مش معروفة مفيش "اختلاف" فمبيتمنعش.)
        if (!empty($r['requester']['country_mismatch']) && PlatformPolicy::flag('qr_block_foreign_country')) {
            $parsed = QrLoginService::parsePayload((string) $request->input('payload'));
            if ($parsed) {
                $this->qr->deny($uid, $parsed['id']);
            }
            SecurityLog::write('QR scan blocked - different country', ['user_id' => $uid, 'ip' => $request->ip()]);
            $this->alerts->blockedForeign($uid, $r['requester']);
            return $this->fail($request, 'country', 403);
        }
        unset($r['ok']);
        return $this->apiSuccess($r);
    }

    public function approve(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        if ($off = $this->disabled($request, $uid)) {
            return $off;
        }
        if ($chain = $this->linkedDeviceBlock($request, $uid)) {
            return $chain;
        }
        if ($limited = $this->rateLimited($request, $uid)) {
            return $limited;
        }
        if ($blocked = $this->confirmPassword($request, $uid)) {
            return $blocked;
        }
        $r = $this->qr->approve($uid, (string) $request->input('qr_id'), is_string($request->input('device_name')) ? $request->input('device_name') : null);
        if (!$r['ok']) {
            return $this->fail($request, $r['code']);
        }
        SecurityLog::write('QR login approved on primary device', ['user_id' => $uid, 'ip' => $request->ip()]);
        if (empty($r['resent'])) {
            $this->alerts->approved($uid, $r['requester'] ?? [], $r['device_name'] ?? null); // مرة واحدة بس، مش مع كل إعادة عرض للكود
        }
        return $this->apiSuccess(['otp' => $r['otp'], 'expires_in' => $r['expires_in'], 'device_name' => $r['device_name']]);
    }

    public function deny(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $r = $this->qr->deny($uid, (string) $request->input('qr_id'));
        if (!$r['ok']) {
            return $this->fail($request, $r['code']);
        }
        SecurityLog::write('QR login declined on primary device', ['user_id' => $uid, 'ip' => $request->ip()]);
        if (!empty($r['was_approved'])) {
            $this->alerts->declined($uid, $r['requester'] ?? []); // الكود كان طلع وبعدين اتسحبت الموافقة
        }
        return $this->apiSuccess(null);
    }

    // ───────────── إعدادات صاحب الحساب (الإعدادات ▸ الأمان والأجهزة) ─────────────

    /** GET /auth/qr/settings */
    public function settings(Request $request)
    {
        return $this->apiSuccess($this->settings->forUser((int) $request->attributes->get('uip_user_id')) + [
            'linked_device' => app(\App\Services\UserSessionService::class)->isQrLinked((int) $request->attributes->get('uip_session_id')),
        ]);
    }

    /** POST /auth/qr/settings { enabled?, close_linked? } — اللي مش مبعوت مبيتغيّرش. */
    public function saveSettings(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $input = [];
        foreach (['enabled', 'close_linked'] as $k) {
            if ($request->has($k)) {
                $v = $request->input($k);
                if (!is_bool($v) && !in_array($v, [0, 1, '0', '1', 'true', 'false'], true)) {
                    return $this->fail($request, 'invalid');
                }
                $input[$k] = $v;
            }
        }
        $before = $this->settings->forUser($uid);
        $after = $this->settings->save($uid, $input);
        SecurityLog::write('QR login settings changed', [
            'user_id' => $uid, 'ip' => $request->ip(),
            'enabled' => [$before['enabled'], $after['enabled']], 'close_linked' => [$before['close_linked'], $after['close_linked']],
        ]);

        return $this->apiSuccess($after);
    }
}
