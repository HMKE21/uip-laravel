<?php

namespace App\Support;

/**
 * فحص أمان الرابط اللي الطالب بيلصقه في UIPull (حماية SSRF).
 *
 * مختلفة عن SafeUrl: SafeUrl عندها allowlist وhttps بس (لروابط مزوّدين معروفين)، لكن UIPull لازم يقبل أي موقع،
 * فالقاعدة هنا بالعكس: أي موقع عام مسموح، وأي حاجة داخلية مرفوضة.
 *
 *  - http/https بس، بورت 80/443 بس، من غير user:pass ولا محارف تحكم، طول أقصاه 2000.
 *  - الـ host لازم اسم دومين (مش IP مباشر، ولا localhost، ولا .local/.internal/.lan).
 *  - الدومين مش في UIPULL_BLOCKED_HOSTS.
 *  - الـ DNS بيتحل، وأي IP خاص/محجوز/loopback/link-local/CGNAT في النتايج = رفض (SafeUrl::publicIp).
 *
 * تنبيه صريح: yt-dlp بيعمل الـ DNS بتاعه وبيتبع redirects، فبين الفحص ده والتحميل الفعلي فيه نافذة DNS-rebinding صغيرة.
 * بنقلّلها بإعادة الفحص قبل التحميل نفسه، ولازم السيرفر يكون معزول على مستوى الشبكة عن أي خدمات داخلية حساسة.
 */
final class UIPullUrl
{
    /**
     * @return array{ok:true,url:string,host:string}|array{ok:false,code:string}
     */
    public static function check(string $raw): array
    {
        $url = trim($raw);
        if ($url === '') {
            return self::no('empty');
        }
        // لو الطالب لصق من غير http:// (youtu.be/xxxx) نضيفها.
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'https://' . $url;
        }
        if (strlen($url) > 2000 || preg_match('/[\s\x00-\x1f\x7f\\\\]/', $url) === 1) {
            return self::no('invalid_url');
        }
        $p = parse_url($url);
        if (!$p || empty($p['host'])) {
            return self::no('invalid_url');
        }
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return self::no('scheme');
        }
        if (isset($p['user']) || isset($p['pass'])) {
            return self::no('credentials');
        }
        if (isset($p['port']) && !in_array((int) $p['port'], [80, 443], true)) {
            return self::no('port');
        }
        $host = strtolower(rtrim((string) $p['host'], '.'));
        if ($host === ''
            || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
            || preg_match('/\A[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+\z/', $host) !== 1) {
            return self::no('invalid_host');
        }
        foreach (['.local', '.localhost', '.internal', '.lan', '.intranet', '.home', '.corp'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return self::no('private_host');
            }
        }
        foreach ((array) config('uipull.blocked_hosts', []) as $blocked) {
            if ($blocked !== '' && ($host === $blocked || str_ends_with($host, '.' . $blocked))) {
                return self::no('blocked_host');
            }
        }
        // محتوى إباحي: الدومين (قوايم Lexicon Hub) + كلمات الدومين والمسار والـ query — قبل ما نعمل DNS أو نفتح الرابط أصلًا.
        if (UIPullSafety::urlHit($url) !== null) {
            return self::no(UIPullSafety::CODE);
        }
        $ips = SafeUrl::resolve($host);
        if ($ips === []) {
            return self::no('dns');
        }
        foreach ($ips as $ip) {
            if (!SafeUrl::publicIp($ip)) {
                return self::no('private_host');
            }
        }

        return ['ok' => true, 'url' => $url, 'host' => $host];
    }

    /** رسالة للطالب (بالعربي) لكل كود رفض. */
    public static function message(string $code): string
    {
        return match ($code) {
            'empty'        => 'الصق الرابط الأول.',
            'scheme'       => 'يجب أن يبدأ الرابط بـ http أو https.',
            'credentials'  => 'الرابط ما ينفعش يحتوي على اسم مستخدم أو كلمة سر.',
            'port'         => 'المنفذ (port) في الرابط غير مسموح.',
            'invalid_host' => 'عنوان الموقع في الرابط غير صالح.',
            'private_host' => 'هذا الرابط يخص شبكة داخلية ولا يُسمح بتحميله.',
            'blocked_host' => 'يُمنع تحميل المحتوى من هذا الموقع على المنصة.',
            'adult_content' => UIPullSafety::message(),
            'dns'          => 'تعذّر الوصول إلى هذا الموقع. تحقّق من الرابط.',
            default        => 'الرابط غير صالح. تحقّق منه وحاول مرة أخرى.',
        };
    }

    /** @return array{ok:false,code:string} */
    private static function no(string $code): array
    {
        return ['ok' => false, 'code' => $code];
    }
}
