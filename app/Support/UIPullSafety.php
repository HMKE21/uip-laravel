<?php

namespace App\Support;

use App\Services\ContentBlockedException;
use App\Services\ContentSafetyService;

/**
 * منع المحتوى الإباحي في UIPull (UIPE Pull) — منع كامل بدون مفتاح إيقاف.
 *
 * الطبقات (كل واحدة بتشتغل لوحدها، وأي واحدة تكتشف = رفض + تسجيل مخالفة في Admin → Content Safety):
 *   1) الرابط:  الدومين (قوايم Lexicon Hub ~959 ألف دومين) + كلمات الدومين والمسار والـ query (القاموس المدمج + Lexicon Hub).
 *               بيتفحص جوه UIPullUrl::check، فبيغطي التحليل والتحميل المباشر والتحميل الجماعي وروابط المشاركة.
 *   2) البيانات: عنوان / قناة / وصف / وسوم / تصنيفات الفيديو، وعلامة age_limit >= 18 اللي بيرجّعها yt-dlp.
 *   3) الملف نفسه بعد التحميل وقبل ما يتحفظ في "جهازي": اسم الملف + فحص الصور وإطارات الفيديو بالفاحص (OpenAI / Sightengine)
 *      اللي في ContentSafetyService. لو الفاحص مش متاح والإعداد uipull.adult_require_scanner = true (الافتراضي) → الفيديو/الصورة بتترفض
 *      (fail-closed) بدل ما تعدّي من غير فحص. الملف المحجوب بيتحوّل للحجر (quarantine) عشان الأدمن يراجعه.
 *
 * ملاحظة: مفيش حاجة بتتبعت لأي خدمة خارجية غير فحص الصور/الإطارات اللي ContentSafetyService بيعمله أصلًا لباقي المنصة.
 */
final class UIPullSafety
{
    public const CODE = 'adult_content';
    public const CODE_SCAN = 'adult_scan_unavailable';

    public static function message(): string
    {
        return 'هذا المحتوى غير مسموح به على المنصة (محتوى للبالغين / غير لائق). تم رفض الطلب وتسجيل المحاولة.';
    }

    public static function scanMessage(): string
    {
        return 'تعذّر فحص هذا الملف للتأكد من أنه لائق، لذلك أُلغي التحميل حفاظًا على المنصة. حاول لاحقًا أو أبلغ الإدارة.';
    }

    /** @return string[] */
    private static function csv(string $v): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\n,;،]+/u', $v) ?: []), fn ($w) => $w !== ''));
    }

    /** فحص نص (tier 1: صريح فقط، بدون الألفاظ النابية العادية) بالقاموس المدمج + Lexicon Hub. @return array{tier:int,category:string,term:string}|null */
    public static function textHit(string $text): ?array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) < 2) {
            return null;
        }
        if (mb_strlen($text) > 20000) {
            $text = mb_substr($text, 0, 20000);
        }
        try {
            return ContentLexicon::check(
                $text,
                false,
                self::csv((string) config('content_safety.extra_block', '')),
                self::csv((string) config('content_safety.allow', ''))
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * فحص رابط: الدومين (وأي parent) + الروابط المتداخلة (?url=https://...) + كلمات المسار والـ query.
     *
     * @return array{tier:int,category:string,term:string}|null
     */
    public static function urlHit(string $url): ?array
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        $dec = $url;
        for ($i = 0; $i < 2; $i++) { // رابط متشفّر مرتين (%2570...) برضه يتفحص
            $next = rawurldecode($dec);
            if ($next === $dec) {
                break;
            }
            $dec = $next;
        }
        $dec = mb_substr($dec, 0, 2000);
        if ($hit = self::textHit($dec)) {      // الدومين + أي دومين متداخل
            return $hit;
        }
        $p = parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $dec) ? $dec : 'https://' . $dec) ?: [];
        $words = str_replace(['-', '_', '/', '.', '+', '=', '&', '?', '#', ':', '%', '~', ',', ';'], ' ', ($p['host'] ?? '') . ' ' . ($p['path'] ?? '') . ' ' . ($p['query'] ?? ''));

        return self::textHit($words);
    }

    /** يسجّل مخالفة في Content Safety (بتظهر للأدمن وبتحسب في الـ strikes). مبيرميش أي استثناء. */
    public static function flag(?int $uid, string $kind, string $detail, string $category = 'sexual'): void
    {
        try {
            $req = request();
            $prev = $req->attributes->get('uip_user_id');
            if ($uid) {
                $req->attributes->set('uip_user_id', $uid); // في الـ queue worker مفيش مستخدم في الطلب
            }
            try {
                app(ContentSafetyService::class)->record(mb_substr($kind, 0, 30), $category, mb_substr($detail, 0, 190), true);
            } finally {
                if ($uid) {
                    $prev === null ? $req->attributes->remove('uip_user_id') : $req->attributes->set('uip_user_id', $prev);
                }
            }
        } catch (\Throwable) {
            // التسجيل مبيعطّلش المنع
        }
    }

    /** لما UIPullUrl::check يرفض بكود adult_content: نسجّل المحاولة (بنسجّل هنا مش جوه check لأن check بتتنادى كمان على صور ومعاينات داخلية). */
    public static function onRefused(string $code, string $url, ?int $uid = null): void
    {
        if ($code !== self::CODE) {
            return;
        }
        $host = (string) (parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) ? $url : 'https://' . $url, PHP_URL_HOST) ?? '');
        $hit = self::urlHit($url);
        self::flag($uid, 'uipull_url', $host . ($hit ? ' | ' . $hit['term'] : ''), (string) ($hit['category'] ?? 'sexual'));
    }

    /** @throws UIPullException */
    public static function assertUrl(string $url, ?int $uid = null): void
    {
        if ($hit = self::urlHit($url)) {
            self::flag($uid, 'uipull_url', (string) parse_url($url, PHP_URL_HOST) . ' | ' . $hit['term'], (string) $hit['category']);
            throw new UIPullException(self::message(), self::CODE, 422);
        }
    }

    /** عنوان / اسم قناة / أي نص ظاهر للطالب. @throws UIPullException */
    public static function assertText(?string $text, ?int $uid = null, string $kind = 'uipull_title'): void
    {
        if ($text !== null && ($hit = self::textHit($text))) {
            self::flag($uid, $kind, (string) $hit['term'], (string) $hit['category']);
            throw new UIPullException(self::message(), self::CODE, 422);
        }
    }

    /**
     * البيانات الخام اللي yt-dlp بيرجّعها للفيديو: age_limit + عنوان + قناة + وصف + وسوم + تصنيفات.
     *
     * @param array<string,mixed> $info
     * @throws UIPullException
     */
    public static function assertInfo(array $info, ?int $uid = null): void
    {
        if ((int) ($info['age_limit'] ?? 0) >= 18) {
            self::flag($uid, 'uipull_age', 'age_limit=' . (int) $info['age_limit'] . ' host=' . (string) parse_url((string) ($info['webpage_url'] ?? ''), PHP_URL_HOST));
            throw new UIPullException(self::message(), self::CODE, 422);
        }
        $parts = [];
        foreach (['title', 'fulltitle', 'uploader', 'channel', 'creator', 'series', 'album'] as $k) {
            if (isset($info[$k]) && is_string($info[$k])) {
                $parts[] = $info[$k];
            }
        }
        if (isset($info['description']) && is_string($info['description'])) {
            $parts[] = mb_substr($info['description'], 0, 1500);
        }
        foreach (['tags', 'categories'] as $k) {
            if (isset($info[$k]) && is_array($info[$k])) {
                foreach (array_slice($info[$k], 0, 60) as $t) {
                    if (is_string($t)) {
                        $parts[] = $t;
                    }
                }
            }
        }
        foreach (['webpage_url', 'original_url'] as $k) {
            if (isset($info[$k]) && is_string($info[$k]) && $info[$k] !== '') {
                self::assertUrl($info[$k], $uid); // yt-dlp ممكن يوصل لرابط تاني بعد redirect
            }
        }
        foreach ($parts as $p) {
            self::assertText($p, $uid, 'uipull_meta');
        }
    }

    /**
     * نتيجة التحليل الجاهزة (أي نوع: فيديو / صفحة / ملفات / قايمة): العنوان والقناة وأسماء الملفات.
     *
     * @param array<string,mixed> $result
     * @throws UIPullException
     */
    public static function assertResult(array $result, ?int $uid = null): void
    {
        self::assertText((string) ($result['title'] ?? ''), $uid);
        self::assertText((string) ($result['uploader'] ?? ''), $uid);
        foreach ((array) ($result['types']['file']['items'] ?? []) as $it) {
            if (is_array($it)) {
                self::assertText((string) ($it['label'] ?? $it['name'] ?? ''), $uid, 'uipull_filename');
                if (!empty($it['url'])) {
                    self::assertUrl((string) $it['url'], $uid);
                }
            }
        }
    }

    /**
     * عناصر قايمة التشغيل: بنشيل العنصر المحجوب (عنوانه أو رابطه) ونكمّل الباقي.
     *
     * @param  list<array<string,mixed>> $entries
     * @return array{0:list<array<string,mixed>>,1:int} [العناصر السليمة, عدد المحجوب]
     */
    public static function filterEntries(array $entries): array
    {
        $ok = [];
        $removed = 0;
        foreach ($entries as $e) {
            if (self::textHit((string) ($e['title'] ?? '')) || self::urlHit((string) ($e['url'] ?? ''))) {
                $removed++;
                continue;
            }
            $ok[] = $e;
        }

        return [$ok, $removed];
    }

    /** نوع الوسائط اللي هتتفحص بالمحتوى (صورة / فيديو) ولا لأ. */
    private static function scannerReady(ContentSafetyService $svc): bool
    {
        try {
            return $svc->enabled() && $svc->provider() !== 'none' && !SafetyPauses::paused('media');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * الملف بعد التحميل وقبل الحفظ في "جهازي". بيرمي UIPullException (والملف بيتمسح مع مجلد التحميل المؤقت).
     *
     * @throws UIPullException
     */
    public static function assertFile(int $uid, string $path, string $displayName): void
    {
        // 1) اسم الملف
        $base = str_replace(['_', '-', '.', '+'], ' ', pathinfo($displayName, PATHINFO_FILENAME));
        if ($hit = self::textHit($base)) {
            self::flag($uid, 'uipull_filename', (string) $hit['term'], (string) $hit['category']);
            throw new UIPullException(self::message(), self::CODE, 422);
        }

        $svc = app(ContentSafetyService::class);
        $kind = $svc->mediaKind($path, $displayName);
        if ($kind === null) {
            return; // مش صورة ولا فيديو فيه مسار صورة (صوت / مستند / مضغوط): اتفحص اسمه بس
        }

        // 2) الفاحص لازم يكون شغّال (fail-closed) — وإلا فيديو من موقع مش معروف يعدّي من غير فحص.
        if ((bool) config('uipull.adult_require_scanner', true) && !self::scannerReady($svc)) {
            throw new UIPullException(self::scanMessage(), self::CODE_SCAN, 503);
        }

        // 3) فحص المحتوى (إطارات الفيديو / الصورة). المخالفة بتتسجّل باسم صاحب التحميل وبتروح الحجر.
        $req = request();
        $prev = $req->attributes->get('uip_user_id');
        $req->attributes->set('uip_user_id', $uid);
        try {
            $svc->assertFileSafe($path, $displayName, true);
        } catch (ContentBlockedException $e) {
            if ($e->category === 'scanner_unavailable') {
                throw new UIPullException(self::scanMessage(), self::CODE_SCAN, 503);
            }
            throw new UIPullException(self::message(), self::CODE, 422);
        } finally {
            $prev === null ? $req->attributes->remove('uip_user_id') : $req->attributes->set('uip_user_id', $prev);
        }
    }
}
