<?php

namespace App\Http\Middleware;

use App\Repositories\BlockedIpRepository;
use App\Services\AnonymizerDetectionService;
use App\Services\NetworkControlService;
use App\Support\SecurityLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * الحماية الشاملة لكل اللي برّه /api/*.
 *
 * المشكلة: حظر VPN / Proxy / Tor / الداتا سنتر (UipAnonymizerBlockMiddleware) وحظر الـ IP اليدوي كانوا شغالين على مجموعة
 * الـ api بس. رابط السيرفر الأصلي (Railway) عام، فأي أداة فحص/سكانر (zgrab, nuclei, curl من سيرفر Azure/AWS…) أو حد
 * ماشي بـ VPN كان بيضرب `/` أو `/broadcasting/auth` أو أي مسار تاني من غير ما يعدّي على أي فحص.
 *
 * دلوقتي كل ريكوست مش بادئ بـ api/ بيتفحص هنا بنفس القواعد:
 *   1) قائمة الموثوقين (Security > Network control) = تعدّي.
 *   2) blocked_ips (الحظر اليدوي/التلقائي) => 403 ip_blocked.
 *   3) VPN / Proxy / Tor / داتا سنتر (نفس AnonymizerDetectionService + طبقة ASN) => 403 anonymizer_blocked.
 *
 * مسارات /api/* بتفضل متغطّية بالـ middleware بتاعتها في مجموعة api (بتحتاج UipTrustedClientIpMiddleware الأول عشان الـ IP
 * الحقيقي خلف Vercel)، فهنا بنسيبها.
 *
 * الـ IP هنا: مفيش توقيع Vercel للمسارات دي (مابتعدّيش على Vercel)، فبناخد آخر قيمة في X-Forwarded-For (اللي حطّها
 * الـ edge بتاع Railway بنفسه) مش أول قيمة (اللي المهاجم بيكتبها بإيده) — نفس منطق UipTrustedClientIpMiddleware.
 *
 * مستثنى (security.anonymizer.global_exempt_paths): /up (health) و /uploads/* (ملفات عامة). تعطيل كامل: ANONYMIZER_GUARD_NON_API=false.
 */
class UipGlobalNetworkGuardMiddleware
{
    public function __construct(
        private AnonymizerDetectionService $detector,
        private BlockedIpRepository $blockedIps,
        private NetworkControlService $network
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (!config('security.anonymizer.guard_non_api', true)
            || $request->isMethod('OPTIONS')
            || $request->is('api/*')
            || $this->isExempt($request)) {
            return $next($request);
        }

        $ip = $this->clientIp($request);
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return $next($request); // لوكال / شبكة داخلية
        }

        try {
            if ($this->network->isTrusted($ip)) {
                return $next($request);
            }
        } catch (\Throwable $e) {
            // نكمّل بالفحص
        }

        try {
            if ($this->blockedIps->isBlockedCached($ip)) {
                $this->logOnce('blocked', $ip, ['ip_blocked'], $request);

                return $this->deny('ip_blocked', ['ip_blocked' => true], 'This IP address is blocked because of suspicious activity.');
            }
        } catch (\Throwable $e) {
            // جدول مش موجود/DB واقعة: مبنوقفش الطلب
        }

        if ($this->detector->enabled()) {
            $verdict = $this->detector->check($ip);
            if ($verdict['blocked']) {
                $this->logOnce('anonymizer', $ip, $verdict['reasons'], $request);

                return $this->deny(
                    'anonymizer_blocked',
                    ['anonymizer_blocked' => true, 'reasons' => array_values($verdict['reasons'])],
                    'Access is not allowed through a VPN, proxy, Tor, or a datacenter / hosting network.'
                );
            }
        }

        return $next($request);
    }

    private function isExempt(Request $request): bool
    {
        $paths = (array) config('security.anonymizer.global_exempt_paths', []);

        return $paths !== [] && $request->is(...$paths);
    }

    /** IP العميل للمسارات اللي مابتعدّيش على Vercel: آخر قيمة في XFF (من الـ edge) مش أول قيمة (من العميل). */
    private function clientIp(Request $request): string
    {
        if (!(bool) config('security.trust_only_last_xff', true)) {
            return (string) $request->ip();
        }
        $xff = array_values(array_filter(array_map('trim', explode(',', (string) $request->headers->get('X-Forwarded-For', '')))));
        if ($xff !== []) {
            $last = (string) end($xff);
            if (filter_var($last, FILTER_VALIDATE_IP) !== false) {
                return $last;
            }
        }

        $remote = (string) $request->server->get('REMOTE_ADDR', '');

        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : (string) $request->ip();
    }

    private function deny(string $code, array $data, string $message): Response
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data'    => $data,
            'errors'  => ['code' => $code],
            'meta'    => (object) [],
        ], 403)->header('Cache-Control', 'no-store');
    }

    /** سطر واحد في سجل الأمان لكل IP كل 10 دقايق (مش لكل ريكوست). */
    private function logOnce(string $kind, string $ip, array $reasons, Request $request): void
    {
        try {
            if (Cache::add('guard:logged:' . $kind . ':' . sha1($ip), 1, 600)) {
                SecurityLog::write('Non-API request blocked by network guard', [
                    'ip' => $ip, 'kind' => $kind, 'reasons' => implode(',', $reasons),
                    'path' => mb_substr('/' . ltrim($request->path(), '/'), 0, 120),
                ]);
            }
        } catch (\Throwable $e) {
            // اللوج مش أهم من الرد
        }
    }
}
