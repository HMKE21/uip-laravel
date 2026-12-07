<?php

namespace App\Services;

use App\Repositories\BlockedIpRepository;

/**
 * قرار الوصول للشبكة في مكان واحد (Security > Policies > Network access):
 *
 *   1) قائمة الموثوقين (Security > Network control)        => تعدّي من كل حاجة تحت.
 *   2) سياسة IP (disabled | allowlist | denylist + CIDR)    => 403 ip_blocked
 *   3) blocked_ips (حظر يدوي/تلقائي بانتهاء)                => 403 ip_blocked
 *   4) سياسة الدول (دولة Vercel الموقّعة ثم GeoIP)          => 403 country_blocked
 *
 * بيستخدمه UipNetworkRestrictionMiddleware (/api/*) و UipGlobalNetworkGuardMiddleware (كل اللي برّه /api/*)
 * عشان نفس القواعد تتطبّق على أي مسار — فمفيش مسار "سايب" بيعدّي منه اللي المفروض يتحظر.
 */
class NetworkAccessService
{
    public function __construct(
        private IpRestrictionPolicyService $ipPolicy,
        private CountryRestrictionPolicyService $countryPolicy,
        private BlockedIpRepository $blockedIps,
        private NetworkControlService $network
    ) {
    }

    /**
     * @param string|null $edgeCountry دولة Vercel الموقّعة (لو متاحة)
     * @return array{code:string,data:array<string,mixed>,message_en:string,message_ar:string}|null  null = مسموح
     */
    public function denial(string $ip, ?string $edgeCountry = null): ?array
    {
        $ip = trim($ip);
        $norm = IpRestrictionPolicyService::normalizeIp($ip); // ::ffff:1.2.3.4 => 1.2.3.4 ، null لو مش IP صالح
        $effective = $norm ?? $ip;

        // قائمة الموثوقين: بتتخطّى سياسة IP والحظر وحظر الدولة بالكامل (قرار صريح من الأدمن).
        try {
            if ($norm !== null && $this->network->isTrusted($norm)) {
                return null;
            }
        } catch (\Throwable $e) {
            // نكمّل بالفحص العادي
        }

        // سياسة IP. IP فاضي/مش مفهوم تحت سياسة شغّالة => مرفوض (isAllowed بتتعامل مع ده).
        if (!$this->ipPolicy->isAllowed($effective)) {
            return [
                'code'       => 'ip_blocked',
                'data'       => ['ip_blocked' => true],
                'message_en' => 'Access to the platform from this IP address is not allowed.',
                'message_ar' => 'الدخول للمنصة من عنوان الـ IP ده غير مسموح.',
            ];
        }

        // blocked_ips (حظر يدوي من الأدمن + الحظر التلقائي من قواعد الكشف، بانتهاء).
        if ($norm !== null) {
            try {
                if ($this->blockedIps->isBlockedCached($norm)) {
                    return [
                        'code'       => 'ip_blocked',
                        'data'       => ['ip_blocked' => true],
                        'message_en' => 'This IP address is blocked because of suspicious activity.',
                        'message_ar' => 'تم حظر عنوان الـ IP ده مؤقتًا بسبب نشاط مشبوه.',
                    ];
                }
            } catch (\Throwable $e) {
                // جدول مش موجود/DB واقعة: مبنوقفش الطلب على الحظر اليدوي (السياسات فوق اتفحصت).
            }
        }

        $country = $this->countryPolicy->evaluate($effective, $edgeCountry);
        if (!$country['allowed']) {
            return [
                'code'       => 'country_blocked',
                'data'       => ['country_blocked' => true, 'country_code' => $country['country_code'], 'reason' => $country['reason']],
                'message_en' => 'Access to the platform from your country is not allowed.',
                'message_ar' => 'الدخول للمنصة من بلدك غير مسموح حاليًا.',
            ];
        }

        return null;
    }
}
