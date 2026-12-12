<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountLockoutService;
use App\Services\Identity\LoginHistoryService;
use App\Services\QrLoginService;
use App\Services\RoleService;
use App\Support\SecurityLog;
use Illuminate\Http\Request;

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
 *    POST /auth/qr/approve { qr_id }          -> { otp, expires_in }  (بعد الموافقة الصريحة بس)
 *    POST /auth/qr/deny    { qr_id }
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
        private LoginHistoryService $history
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
            'staff'        => $ar ? 'هذا النوع من الحسابات لا يدخل بالـ QR.' : 'This account type cannot sign in with a QR code.',
            'busy'         => $ar ? 'الخدمة مشغولة، حاول مرة أخرى.' : 'Busy, please try again.',
            default        => $ar ? 'طلب غير صالح.' : 'Invalid request.',
        };
        return $this->apiError($msg, ['code' => $code], $status);
    }

    private function staff(string $role): bool
    {
        return !\App\Services\Tenancy\TenantContext::active() && in_array($role, self::STAFF_ROLES, true);
    }

    // ───────────── الجهاز الجديد ─────────────

    public function start(Request $request)
    {
        if (\App\Services\Tenancy\TenantSecurity::ipBlocked($request->ip(), null, true)) {
            return $this->fail($request, 'invalid', 403);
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

        SecurityLog::write('QR login approved and code verified', ['user_id' => $user->id, 'ip' => $request->ip()]);
        // الجهاز الأساسي المسجّل دخول + موافقة صريحة + OTP = عاملين، فمنطلبش 2FA تاني (زي الـ passkey).
        return $this->login->finishLogin($request, $user, $role, $locale, true);
    }

    // ───────────── الجهاز الأساسي (uip.auth) ─────────────

    public function scan(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $role = (string) $request->attributes->get('uip_role');
        if ($this->staff($role)) {
            return $this->fail($request, 'staff', 403);
        }
        $r = $this->qr->scan($uid, $role, (string) $request->input('payload'));
        if (!$r['ok']) {
            SecurityLog::write('QR scan rejected', ['user_id' => $uid, 'reason' => $r['code'], 'ip' => $request->ip()]);
            return $this->fail($request, $r['code']);
        }
        unset($r['ok']);
        return $this->apiSuccess($r);
    }

    public function approve(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $r = $this->qr->approve($uid, (string) $request->input('qr_id'));
        if (!$r['ok']) {
            return $this->fail($request, $r['code']);
        }
        SecurityLog::write('QR login approved on primary device', ['user_id' => $uid, 'ip' => $request->ip()]);
        unset($r['ok']);
        return $this->apiSuccess($r);
    }

    public function deny(Request $request)
    {
        $uid = (int) $request->attributes->get('uip_user_id');
        $r = $this->qr->deny($uid, (string) $request->input('qr_id'));
        if (!$r['ok']) {
            return $this->fail($request, $r['code']);
        }
        SecurityLog::write('QR login declined on primary device', ['user_id' => $uid, 'ip' => $request->ip()]);
        return $this->apiSuccess(null);
    }
}
