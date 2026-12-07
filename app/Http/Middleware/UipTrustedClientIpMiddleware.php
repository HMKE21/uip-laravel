<?php

namespace App\Http\Middleware;

use App\Support\SecurityLog;
use Closure;
use Illuminate\Http\Request;

/**
 * الـ IP الحقيقي للمستخدم خلف Vercel.
 *
 * المتصفح -> Vercel (rewrite /api/*) -> Railway (Laravel). من غير ده
 * $request->ip() بيرجّع IP سيرفر Vercel (AWS Frankfurt) لكل المستخدمين،
 * فصفحة Sessions والـ GeoIP وعدّادات الدخول الفاشلة وسياسات IP/Country
 * كلها بتشتغل على IP غلط.
 *
 * middleware.js في الفرونت (Vercel Routing Middleware) بيبعت:
 *   X-Uip-Client-Ip  / X-Uip-Proxy-Ts / X-Uip-Proxy-Sig = HMAC_SHA256(secret, "ip|ts")
 * وهنا بنتحقق من التوقيع (بالسر المشترك UIP_PROXY_SECRET)، ومن إن الطابع
 * الزمني في حدود 5 دقايق، ومن إن القيمة IP صالح — وبعدها بس بنخلّي
 * $request->ip() يرجّع الـ IP ده. رابط Railway عام، فأي حد يقدر يبعت الـ
 * headers دي مباشرة؛ من غير السر الصح بتتجاهل ومابتغيّرش أي حاجة.
 *
 * الدولة (سياسة الدول): نفس الـ middleware.js بيبعت كمان
 *   X-Uip-Client-Country / X-Uip-Proxy-Csig = HMAC_SHA256(secret, "ip|country|ts")
 * (الدولة اللي Vercel شافها على الـ edge). لو التوقيعين صحاح بنحط الدولة في request attribute `uip_edge_country`
 * وCountryRestrictionPolicyService بيستخدمها بدل ما يعتمد على GeoIP خارجي ممكن يفشل (COUNTRY_TRUST_EDGE).
 * الـ attribute مابيتحطش من أي header عادي — بس من هنا وبعد التحقق من التوقيع.
 *
 * لازم يكون أول middleware في مجموعة api (قبل UipRateLimitMiddleware وغيره
 * اللي بيقرا ip()). لو UIP_PROXY_SECRET مش مضبوط، بيفضل السلوك القديم.
 */
class UipTrustedClientIpMiddleware
{
    private const MAX_SKEW_SECONDS = 300;

    private const HEADERS = ['X-Uip-Client-Ip', 'X-Uip-Proxy-Ts', 'X-Uip-Proxy-Sig', 'X-Uip-Client-Country', 'X-Uip-Proxy-Csig'];

    public function handle(Request $request, Closure $next)
    {
        $secret = (string) config('security.proxy_secret', '');
        $ip = (string) $request->headers->get('X-Uip-Client-Ip', '');
        $ts = (string) $request->headers->get('X-Uip-Proxy-Ts', '');
        $sig = strtolower((string) $request->headers->get('X-Uip-Proxy-Sig', ''));
        $country = strtoupper(trim((string) $request->headers->get('X-Uip-Client-Country', '')));
        $csig = strtolower((string) $request->headers->get('X-Uip-Proxy-Csig', ''));

        // محدّش يقدر يحط الـ attribute ده من برّه، بنمسحه قبل أي حاجة.
        $request->attributes->remove('uip_edge_country');

        if ($secret !== '' && ($ip !== '' || $ts !== '' || $sig !== '')) {
            $valid = ctype_digit($ts)
                && abs(time() - (int) $ts) <= self::MAX_SKEW_SECONDS
                && filter_var($ip, FILTER_VALIDATE_IP) !== false
                && $sig !== ''
                && hash_equals(hash_hmac('sha256', $ip . '|' . $ts, $secret), $sig);

            if ($valid) {
                // XFF بنستبدله بالـ IP الموقّع بس؛ باقي سلسلة الثقة (Railway edge) زي ما هي،
                // فـ Symfony بيرجّع الـ IP ده كـ client IP.
                $request->headers->set('X-Forwarded-For', $ip);

                // الدولة الموقّعة (اختيارية): لازم توقيع منفصل يغطي IP + الدولة + الوقت.
                if ($country !== '' && $csig !== ''
                    && preg_match('/^[A-Z]{2}$/', $country) === 1
                    && hash_equals(hash_hmac('sha256', $ip . '|' . $country . '|' . $ts, $secret), $csig)) {
                    $request->attributes->set('uip_edge_country', $country);
                }
            } else {
                SecurityLog::write('Rejected unsigned/invalid client-IP headers', ['peer' => $request->ip()]);
            }
        }

        // ثغرة IP spoofing: TRUSTED_PROXIES='*' معناها إن Symfony بياخد أول (أقصى شمال) قيمة في X-Forwarded-For،
        // وده المهاجم هو اللي بيكتبه. فأي حد يقدر يبعت X-Forwarded-For: <أي IP عشوائي> ويتخطى rate limit الدخول
        // وعدّاد المحاولات الفاشلة وسياسات IP/Country. لو الطلب ماجاش بتوقيع صالح من Vercel، بنسيب بس آخر قيمة
        // (اللي أضافها الـ edge بتاع Railway بنفسه) ونمسح اللي قبلها اللي جاي من العميل.
        $signedOk = isset($valid) && $valid === true;
        if (!$signedOk && (bool) config('security.trust_only_last_xff', true)) {
            $xff = array_values(array_filter(array_map('trim', explode(',', (string) $request->headers->get('X-Forwarded-For', '')))));
            if (count($xff) > 1) {
                $request->headers->set('X-Forwarded-For', end($xff));
            }
        }

        // الـ headers الداخلية دي ماتوصلش لأي كود تاني.
        foreach (self::HEADERS as $h) {
            $request->headers->remove($h);
        }

        return $next($request);
    }
}
