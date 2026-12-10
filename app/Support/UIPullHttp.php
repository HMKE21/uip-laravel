<?php

namespace App\Support;

/**
 * UIPull — "سلّم الهويات": مواقع كتير (w3.org، سيرفرات جامعات، CDN ...) بترجّع 403 لو الطلب شكله مش متصفح حقيقي
 * أو من غير Referer أو بـ User-Agent معيّن. بدل ما نفشل من أول مرة، بنجرّب مجموعة هويات مختلفة بالترتيب
 * (Chrome ثم Chrome بـ Referer جوجل ثم Firefox ثم wget ثم curl ثم موبايل) ونوقف عند أول واحدة تنجح.
 *
 * ده مبيوسّعش أي صلاحية: كل الروابط لسه بتعدّي على UIPullUrl::check (SSRF) والحجم/النوع بيتفحصوا زي ما كانوا،
 * ومبنستخدمش أي cookies أو بيانات دخول هنا. هو بس بيخلّي الطلب شبه طلب المتصفح العادي.
 */
final class UIPullHttp
{
    public const UA_CHROME  = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';
    public const UA_FIREFOX = 'Mozilla/5.0 (X11; Ubuntu; Linux x86_64; rv:125.0) Gecko/20100101 Firefox/125.0';
    public const UA_MOBILE  = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.4 Mobile/15E148 Safari/604.1';
    public const UA_WGET    = 'Wget/1.21.4';
    public const UA_CURL    = 'curl/8.5.0';

    /** أكواد الرد اللي تستاهل نجرّب بعدها هوية تانية. */
    public static function retryable(int $status): bool
    {
        return in_array($status, [403, 406, 429, 451, 503, 999], true);
    }

    /**
     * @param  string $accept 'page' (تحليل صفحة) | 'file' (تحميل ملف)
     * @return list<array{headers:array<string,string>,http11:bool,pause:int}>
     */
    public static function ladder(string $url, string $accept = 'file'): array
    {
        $p = parse_url($url) ?: [];
        $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . '/';
        $acc = $accept === 'page'
            ? 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8'
            : '*/*';
        $lang = 'en-US,en;q=0.9,ar;q=0.8';

        $chrome = static fn (string $ref) => array_filter([
            'User-Agent'                => self::UA_CHROME,
            'Accept'                    => $acc,
            'Accept-Language'           => $lang,
            'Referer'                   => $ref,
            'Upgrade-Insecure-Requests' => '1',
            'Sec-Fetch-Dest'            => $accept === 'page' ? 'document' : 'empty',
            'Sec-Fetch-Mode'            => $accept === 'page' ? 'navigate' : 'cors',
            'Sec-Fetch-Site'            => $ref === $origin ? 'same-origin' : 'cross-site',
            'sec-ch-ua'                 => '"Chromium";v="124", "Google Chrome";v="124", "Not-A.Brand";v="99"',
            'sec-ch-ua-mobile'          => '?0',
            'sec-ch-ua-platform'        => '"Linux"',
        ], static fn ($v) => $v !== '');

        return [
            ['headers' => $chrome($origin), 'http11' => false, 'pause' => 0],
            ['headers' => $chrome('https://www.google.com/'), 'http11' => true, 'pause' => 1],
            ['headers' => ['User-Agent' => self::UA_FIREFOX, 'Accept' => $acc, 'Accept-Language' => $lang], 'http11' => true, 'pause' => 1],
            ['headers' => ['User-Agent' => self::UA_WGET, 'Accept' => '*/*'], 'http11' => true, 'pause' => 1],
            ['headers' => ['User-Agent' => self::UA_CURL, 'Accept' => '*/*'], 'http11' => true, 'pause' => 2],
            ['headers' => ['User-Agent' => self::UA_MOBILE, 'Accept' => $acc, 'Accept-Language' => $lang, 'Referer' => $origin], 'http11' => true, 'pause' => 2],
        ];
    }

    /** خيارات cURL إضافية لهوية معيّنة (HTTP/1.1 بس — بعض السيرفرات بترفض HTTP/2 من عملاء غريبة). */
    public static function curlExtra(array $profile): array
    {
        if (!empty($profile['http11']) && defined('CURLOPT_HTTP_VERSION') && defined('CURL_HTTP_VERSION_1_1')) {
            return [CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1];
        }

        return [];
    }
}
