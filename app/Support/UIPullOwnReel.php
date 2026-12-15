<?php

namespace App\Support;

use App\Services\FileUploadService;
use App\Services\ReelService;
use Illuminate\Support\Facades\DB;

/**
 * UIPE Pull + ريلز المنصة نفسها: لينك زي https://<الموقع>/reels?reel=68 (أو /{portal}/reels?reel=68) مش صفحة تتحمّل بـ HTTP
 * (كانت بتطلع "نوع الملف HTML غير مسموح")، فبنقرا الريل من الداتابيز ونسحب فيديو الـ mp4 من التخزين الداخلي مباشرة.
 * نفس قواعد زرار التحميل في الريل: صاحب الريل دايمًا، وغيره بس لو الريل ظاهر ليه وصاحبه فعّل allow_download.
 * مفيش طلب شبكة خارجي هنا خالص (يعني مفيش SSRF).
 */
class UIPullOwnReel
{
    /** رقم الريل لو الرابط لينك ريل على موقع المنصة، وإلا null. */
    public static function reelId(string $url, bool $checkHost = true): ?int
    {
        $p = parse_url(trim($url));
        if (!is_array($p) || empty($p['host']) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true)) {
            return null;
        }
        if (!preg_match('#^/(?:[A-Za-z0-9_-]{1,30}/)?reels/?$#', (string) ($p['path'] ?? ''))) {
            return null;
        }
        parse_str((string) ($p['query'] ?? ''), $q);
        $id = $q['reel'] ?? null;
        if (!is_string($id) || !ctype_digit($id) || (int) $id <= 0) {
            return null;
        }
        // الهوست بيتفحص وقت التحليل (الطلب جاي من الفرونت)؛ الـ queue worker مفيهوش Origin فالـ job بيعدّي checkHost=false (الصلاحية بتتفحص في locate).
        if ($checkHost && !self::isOwnHost(strtolower((string) $p['host']))) {
            return null;
        }

        return (int) $id;
    }

    /** هوست المنصة: الفرونت (FRONTEND_URL) والـ API والـ Origin/Referer اللي الطلب جاي منه + UIPULL_OWN_HOSTS (مفصولة بفاصلة). */
    public static function isOwnHost(string $host): bool
    {
        $own = [];
        foreach ([config('app.frontend_url'), config('app.url'), config('tenancy.site_origin', null)] as $u) {
            $h = is_string($u) && $u !== '' ? parse_url($u, PHP_URL_HOST) : null;
            if ($h) {
                $own[] = strtolower($h);
            }
        }
        foreach (explode(',', (string) env('UIPULL_OWN_HOSTS', '')) as $h) {
            if (trim($h) !== '') {
                $own[] = strtolower(trim($h));
            }
        }
        try {
            $req = request();
            foreach ([(string) $req->headers->get('Origin'), (string) $req->headers->get('Referer')] as $u) {
                $h = $u !== '' ? parse_url($u, PHP_URL_HOST) : null;
                if ($h) {
                    $own[] = strtolower($h);
                }
            }
            $own[] = strtolower($req->getHost());
        } catch (\Throwable) {
            // مفيش طلب (queue worker): الباقي كفاية، والـ job أصلًا اتسجّل بعد تحليل ناجح.
        }

        return in_array($host, $own, true);
    }

    /**
     * نتيجة تحليل بنفس شكل UIPullService::analyze (فيديو بس).
     *
     * @return array<string,mixed>
     * @throws UIPullException
     */
    public static function analyze(int $uid, string $url): array
    {
        $reelId = (int) self::reelId($url);
        $r = self::reel($uid, $reelId);
        $m = self::media($r);
        $h = (int) ($r->height ?? 0);
        $w = (int) ($r->width ?? 0);
        $side = ($h > 0 && $w > 0) ? min($h, $w) : 720; // ريل طولي: الجودة بالضلع الأصغر (1080x1920 = 1080p)
        $caption = trim((string) preg_replace('/\s+/u', ' ', (string) ($r->caption ?? '')));
        $author = (string) (DB::table('users')->where('id', (int) $r->user_id)->value('name') ?? '');
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: 'reels');
        $bytes = (int) ($m->size_bytes ?? 0);
        $maxMb = (int) config('uipull.max_mb', 500);
        $tooBig = $bytes > $maxMb * 1048576;

        return [
            'url'            => $url,
            'host'           => $host,
            'source'         => 'UIPE Reels',
            'title'          => mb_substr($caption !== '' ? $caption : ('ريل #' . $reelId), 0, 300),
            'uploader'       => mb_substr($author, 0, 200),
            'thumbnail'      => null,
            'duration_sec'   => $r->duration_seconds !== null ? (int) $r->duration_seconds : null,
            'allowed'        => !$tooBig,
            'blocked_reason' => $tooBig ? 'too_large' : null,
            'blocked_message' => $tooBig ? 'الريل أكبر من الحد المسموح (' . $maxMb . ' ميجابايت).' : null,
            'types'          => [
                'video' => ['available' => true, 'options' => [['height' => $side, 'label' => $side . 'p', 'approx_bytes' => $bytes ?: null]]],
                'audio' => ['available' => false, 'options' => []],
                'image' => ['available' => false, 'kind' => null, 'format' => null, 'approx_bytes' => null],
                'file'  => ['available' => false, 'kind' => null, 'items' => []],
            ],
            'limits'         => ['max_mb' => $maxMb, 'max_minutes' => (int) config('uipull.max_minutes', 180)],
        ];
    }

    /**
     * مسار ملف الريل على الديسك (بعد فحص الصلاحية تاني وقت التنفيذ).
     *
     * @return array{path:string,ext:string}
     * @throws UIPullException
     */
    public static function locate(int $uid, string $url): array
    {
        $reelId = (int) self::reelId($url, false);
        $r = self::reel($uid, $reelId);
        $m = self::media($r);
        $path = FileUploadService::absolutePath((string) $m->stored_path);
        if (!is_file($path)) {
            throw new UIPullException('ملف الريل مش موجود على السيرفر.', 'download_failed', 404);
        }
        $ext = strtolower((string) ($m->extension ?: pathinfo($path, PATHINFO_EXTENSION)));

        return ['path' => $path, 'ext' => preg_match('/\A[a-z0-9]{2,5}\z/', $ext) ? $ext : 'mp4'];
    }

    private static function reel(int $uid, int $reelId): object
    {
        $r = app(ReelService::class)->find($uid, $reelId, false);
        if (!$r || empty($r->media_id)) {
            throw new UIPullException('الريل ده مش موجود أو مش متاح ليك.', 'not_found', 404);
        }
        if ((int) $r->user_id !== $uid && !(bool) $r->allow_download) {
            throw new UIPullException('صاحب الريل قفل التحميل لهذا الريل.', 'download_disabled', 403);
        }

        return $r;
    }

    private static function media(object $r): object
    {
        $m = DB::table('post_media')->where('id', (int) $r->media_id)->first();
        if (!$m || empty($m->stored_path)) {
            throw new UIPullException('ملف الريل مش موجود.', 'not_found', 404);
        }

        return $m;
    }
}
