<?php

namespace App\Http\Middleware;

use App\Services\UserSessionService;
use App\Support\SecurityLog;
use Closure;
use Illuminate\Http\Request;

/**
 * 'uip.primary' — الجهاز اللي دخل بـ QR (جهاز مربوط) جهاز ثانوي: يشتغل ويخرّج نفسه بس.
 *
 * مينفعش من جهاز مربوط:
 *   - يقفل/يقفّل شاشة/يسمّي أجهزة تانية، ولا يخرّج "باقي الأجهزة" ولا "كل الأجهزة"
 *   - يغيّر كلمة السر / الإيميل / الـ 2FA / مفاتيح المرور / الأجهزة الموثوقة / حذف الحساب
 *   - يغيّر حد الأجهزة (ده كان بيطرد الأجهزة الأقدم، يعني الجهاز الأساسي نفسه)
 * (الجهاز الأساسي هو اللي بيتحكم؛ الجهاز المربوط مالوش سلطة على اللي قبله.)
 *
 * لازم يتحط بعد uip.auth (محتاج uip_session_id). الفحص fail-closed: لو معرفناش نحدد نوع الجلسة
 * بسبب خطأ في القراءة، الطلب بيترفض بدل ما يعدّي.
 */
class UipPrimaryDeviceMiddleware
{
    /**
     * مسارات حساسة محظورة على الجهاز المربوط (أي دور: student/faculty/admin/...): بتتفحص من UipAuthMiddleware
     * مركزيًا، فمفيش route جديد بيتنسى. (الاسم الأخير في المسار بس، من غير prefix الدور.)
     */
    private const DENY = [
        '#(?:^|/)(?<!\d/)password$#'                         => ['POST', 'PUT', 'PATCH'],
        '#(^|/)2fa/(setup|confirm|disable)$#'                => ['POST'],
        '#(^|/)2fa/trusted-devices(/.*)?$#'                  => ['POST', 'PUT', 'PATCH', 'DELETE'],
        '#(^|/)mfa/(setup|confirm)$#'                        => ['POST'],
        '#(^|/)delete-account(/send-otp)?$#'                 => ['POST', 'DELETE'],
        '#(^|/)email-change$#'                               => ['POST', 'PUT', 'PATCH', 'DELETE'],
        '#(^|/)passkeys/register(/options)?$#'               => ['POST'],
        '#(^|/)passkeys/\d+$#'                               => ['PATCH', 'PUT', 'DELETE'],
        '#(^|/)sessions/revoke-(others|all)$#'               => ['POST'],
        '#(^|/)security/devices/(logout-others|logout-qr|lock-others)$#' => ['POST'],
        '#(^|/)security$#'                                   => ['PUT', 'PATCH', 'POST'],
        '#(^|/)qr/settings$#'                                => ['POST', 'PUT', 'PATCH'],
        '#(^|/)access-rules$#'                               => ['POST', 'PUT', 'PATCH'],
        '#(^|/)account-recovery/merge/(send|confirm)$#'      => ['POST'],
    ];

    /** المسار ده ممنوع على الجهاز المربوط؟ (فحص رخيص من غير DB؛ الـ DB بيتفحص بس لو فيه تطابق.) */
    public static function deniesLinked(Request $request): bool
    {
        $method = strtoupper($request->method());
        $path = trim($request->path(), '/');
        foreach (self::DENY as $re => $methods) {
            if (in_array($method, $methods, true) && preg_match($re, $path)) {
                return true;
            }
        }

        return false;
    }

    public function handle(Request $request, Closure $next)
    {
        $sid = (int) $request->attributes->get('uip_session_id');
        if ($sid > 0 && app(UserSessionService::class)->isQrLinkedStrict($sid)) {
            SecurityLog::write('Privileged action refused - device was linked by QR', [
                'user_id' => (int) $request->attributes->get('uip_user_id'),
                'sid'     => $sid,
                'route'   => $request->method() . ' ' . $request->path(),
                'ip'      => $request->ip(),
            ]);

            return self::refuse($request);
        }

        return $next($request);
    }

    /** رد الرفض (بيستخدمه الـ controllers كمان للحالات اللي لازم تتفحص جوّه، زي "اقفل جلسة معيّنة"). */
    public static function refuse(Request $request)
    {
        $ar = $request->header('X-Locale', 'ar') !== 'en';

        return response()->json([
            'success' => false,
            'message' => $ar
                ? 'هذا الجهاز دخل بالـ QR، فلا يملك صلاحية التحكم في الأجهزة الأخرى أو إعدادات الأمان. استخدم جهازك الأساسي.'
                : 'This device signed in with a QR code, so it cannot control other devices or security settings. Use your primary device.',
            'data'    => null,
            'errors'  => ['code' => 'linked_device'],
            'meta'    => (object) [],
        ], 403);
    }
}
