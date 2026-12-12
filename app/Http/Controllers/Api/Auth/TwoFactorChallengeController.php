<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountLockoutService;
use App\Services\RoleService;
use App\Services\TrustedDeviceService;
use App\Services\TwoFactorService;
use App\Services\UipJwtService;
use App\Support\AuthCookies;
use App\Support\SecurityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

/**
 * يطابق TwoFactorChallengeController القديمة — بفرق تصميم واحد **متعمّد
 * وموثّق** (شوف "⚠️ فرق عن العقد الأصلي" في AUTH_API_CONTRACT.md):
 *
 * القديم بيعتمد على PHP session (`_2fa_pending_user_id`) عشان يعرف مين
 * اللي بيكمّل الـ 2FA. إحنا هنا API بالكامل Stateless (JWT بس، من غير
 * session cookie)، فمفيش حاجة تتخزن على السيرفر بين خطوة اللوجن وخطوة
 * التحقق. البديل: اللوجن بيرجّع `challenge_token` (JWT قصير العمر — 5
 * دقايق، claim خاص `typ=2fa_challenge` عشان محدش يستخدمه كـ access token
 * عادي)، والفرونت لازم يبعته تاني هنا. ده أكتر أمانًا من إنه يبعت الـ
 * user_id نفسه في الـ body (اللي كان ممكن يتلاعب بيه).
 */
class TwoFactorChallengeController extends Controller
{
    public function __construct(
        private RoleService $roles,
        private TwoFactorService $twoFactor,
        private TrustedDeviceService $trustedDevice,
        private AccountLockoutService $lockout
    ) {
    }

    /** POST /api/v1/auth/two-factor/verify */
    public function submit(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'challenge_token' => 'required|string',
            'code'            => 'required|string',
            'remember_device' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->apiError($validator->errors()->first(), $validator->errors()->toArray(), 422);
        }

        $claims = UipJwtService::decode($request->input('challenge_token'));

        if (!$claims || ($claims['typ'] ?? null) !== '2fa_challenge' || empty($claims['sub'])) {
            return $this->apiError('No two-factor challenge is pending. Please log in again.', null, 409);
        }

        $user = User::find($claims['sub']);
        if (!$user) {
            return $this->apiError('Session expired. Please log in again.', null, 401);
        }

        $locale = $request->header('X-Locale', 'en') === 'ar' ? 'ar' : 'en';
        if ($block = app(\App\Services\UserSessionService::class)->loginBlock((int) $user->id, $locale, (string) ($claims['role'] ?? $this->roles->primaryRoleFor($user->id)))) {
            return response()->json(['success' => false, 'message' => $block[0], 'data' => $block[1], 'errors' => null, 'meta' => (object) []], 409);
        }

        // A 6-digit code can be brute-forced, so wrong codes are counted per ACCOUNT (not per IP, so
        // rotating IPs doesn't help): 5 wrong codes lock 2FA for this account for 15 minutes.
        $limiterKey = '2fa_fail:' . (int) $user->id;
        if (RateLimiter::tooManyAttempts($limiterKey, 5)) {
            $wait = RateLimiter::availableIn($limiterKey);
            SecurityLog::write('2FA blocked - too many wrong codes', ['user_id' => $user->id, 'ip' => $request->ip()]);

            return $this->apiError(
                $locale === 'ar'
                    ? 'محاولات خاطئة كثيرة. حاول مرة أخرى بعد ' . (int) ceil($wait / 60) . ' دقيقة.'
                    : 'Too many wrong codes. Try again in ' . (int) ceil($wait / 60) . ' minute(s).',
                ['code' => ['two_factor_locked'], 'retry_after' => $wait],
                429
            );
        }

        if (!$this->twoFactor->verifyLoginCode($user, (string) $request->input('code'))) {
            RateLimiter::hit($limiterKey, 15 * 60);
            SecurityLog::write('2FA wrong code', ['user_id' => $user->id, 'ip' => $request->ip()]);
            app(\App\Services\Identity\LoginHistoryService::class)->record($request, (int) $user->id, false, '2fa', 'wrong_2fa_code', $user->email);

            return $this->apiError('Invalid or expired code. Please try again.', ['code' => ['Invalid or expired code.']], 422);
        }
        RateLimiter::clear($limiterKey);

        $role = (string) ($claims['role'] ?? $this->roles->primaryRoleFor($user->id));

        $trustCookie = null;
        if ($request->boolean('remember_device')) {
            $trustCookie = $this->trustedDevice->trustCurrentDevice($user->id, $request->ip(), $request->userAgent());
        }

        $this->lockout->registerSuccessfulLogin($user);
        DB::table('users')->where('id', $user->id)->update([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ]);

        // الـ challenge طالع من دخول بـ QR: نعلّم الجلسة الجديدة (login_method=qr + الجهاز الأساسي + اسم الجهاز) زي الدخول من غير 2FA.
        $qr = is_array($claims['qr'] ?? null) ? $claims['qr'] : null;
        if ($qr) {
            $request->attributes->set('uip_login_method', 'qr');
            if (!empty($qr['dn']) && is_string($qr['dn'])) {
                $request->attributes->set('uip_qr_device_name', $qr['dn']);
            }
            if ((int) ($qr['ps'] ?? 0) > 0) {
                $request->attributes->set('uip_qr_primary_session', (int) $qr['ps']);
            }
        }

        $tokens = UipJwtService::issueTokenPair($user->id, $role);

        if ($qr) {
            try {
                app(\App\Services\QrLoginAlertService::class)->signedIn(
                    (int) $user->id,
                    (array) ($qr['rq'] ?? []),
                    is_string($qr['dn'] ?? null) ? $qr['dn'] : null,
                    (array) ($qr['rk'] ?? []),
                    $locale
                );
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('QR sign-in alert failed (2FA path): ' . $e->getMessage());
            }
        }

        SecurityLog::write('Successful login (2FA)', ['user_id' => $user->id, 'ip' => $request->ip()]);
        app(\App\Services\Identity\LoginHistoryService::class)->record($request, (int) $user->id, true, '2fa', null, $user->email);

        $response = AuthCookies::attach($this->apiSuccess(
            array_merge(['redirect' => $this->roles->homeRouteFor($role)], $tokens),
            'Two-factor verification successful.'
        ), $request);

        // كوكي "الجهاز الموثوق" لازم تتحط على الرد صراحةً (الـ api group مفيهوش queued cookies).
        if ($trustCookie) {
            $response->headers->setCookie($trustCookie);
        }

        return $response;
    }

    /** POST /api/v1/auth/two-factor/cancel */
    public function cancel(Request $request)
    {
        // Stateless: مفيش حاجة متخزنة على السيرفر تتلغى (القديم كان بيمسح
        // مفاتيح الـ session بس) — الـ challenge_token نفسه هيخلص لوحده
        // بعد 5 دقايق. الرد دايمًا نجاح، زي القديم بالظبط.
        return $this->apiSuccess(null, 'Two-factor challenge cancelled.');
    }
}
