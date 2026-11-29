<?php

namespace App\Http\Middleware;

use App\Services\AnonymizerDetectionService;
use App\Support\SecurityLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * يمنع أي اتصال جاي من VPN / Proxy / Tor / IP سيرفر (داتا سنتر) من الوصول لأي حاجة في /api/*.
 *
 * الفرونت (AnonymizerGate) بيسأل GET /api/v1/network-status أول ما المنصة تفتح فيعرض صفحة الحظر بدل المنصة، وكمان بيلقط
 * الرد 403 `anonymizer_blocked` من أي ريكوست لاحق (لو الـ VPN اتفتح والمنصة مفتوحة).
 *
 * مستثنى (config security.anonymizer.exempt_paths): OPTIONS، network-status نفسه، handshake التشفير، webhooks الميل،
 * و Developer API / OAuth (api/dev/*, api/oauth/*) لأنها سيرفر-لسيرفر بتوكن ومن داتا سنتر بطبيعتها.
 * الاستثناءات اليدوية: قائمة الموثوقين (Security > Network control) أو ANONYMIZER_ALLOW_IPS.
 *
 * الترتيب: بعد UipNetworkRestrictionMiddleware (حظر IP/الدولة بياخد الأولوية)، وبعد UipTrustedClientIpMiddleware (عشان $request->ip() يبقى الحقيقي).
 */
class UipAnonymizerBlockMiddleware
{
    public function __construct(private AnonymizerDetectionService $detector)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!$this->detector->enabled() || $this->detector->isExemptPath($request)) {
            return $next($request);
        }

        $ip = (string) $request->ip();
        $verdict = $this->detector->check($ip);
        if (!$verdict['blocked']) {
            return $next($request);
        }

        $this->logOnce($ip, $verdict['reasons']);

        return self::denyResponse($verdict['reasons'], $request->header('X-Locale', 'en') === 'ar');
    }

    /** نفس شكل رد الـ 403 بتاع باقي middleware الشبكة — الفرونت بيقرا errors.code. */
    public static function denyResponse(array $reasons, bool $ar): Response
    {
        $message = $ar
            ? 'الدخول للمنصة غير مسموح من خلال VPN أو Proxy أو متصفح Tor أو شبكة مُخفية.'
            : 'Access to the platform is not allowed through a VPN, proxy, Tor, or other anonymizing network.';

        return response()->json([
            'success' => false,
            'message' => $message,
            'data'    => ['anonymizer_blocked' => true, 'reasons' => array_values($reasons)],
            'errors'  => ['code' => 'anonymizer_blocked'],
            'meta'    => (object) [],
        ], 403)->header('Cache-Control', 'no-store');
    }

    /** سطر واحد في سجل الأمان لكل IP كل 10 دقايق (مش لكل ريكوست). */
    private function logOnce(string $ip, array $reasons): void
    {
        try {
            if (Cache::add('anon:logged:' . sha1($ip), 1, 600)) {
                SecurityLog::write('Anonymizer connection blocked', ['ip' => $ip, 'reasons' => implode(',', $reasons)]);
            }
        } catch (\Throwable $e) {
            // اللوج مش أهم من الرد
        }
    }
}
