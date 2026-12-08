<?php

namespace App\Services;

use App\Models\UIPullJob;
use App\Support\Cmd;
use App\Support\SafeUrl;
use App\Support\UIPullException;
use App\Support\UIPullUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * UIPull — تحليل الرابط (البند 2): الطالب يلصق أي لينك، والمنصة تقوله فيه إيه (فيديو؟ صوت؟ صورة؟) وبأي جودات.
 *
 * الشغل الفعلي بيتعمل بـ yt-dlp (آلاف المواقع: يوتيوب، فيسبوك، إنستجرام، تيك توك، تويتر...) بدون تحميل أي حاجة.
 * لو الرابط صورة مباشرة (jpg/png/webp...) أو yt-dlp مش بيدعمه بس السيرفر بيرجّع image/*، بنعرضه كصورة.
 *
 * مفيش shell: كل الأوامر بتعدّي من App\Support\Cmd كمصفوفة arguments، والرابط دايمًا بعد `--` فمستحيل يتفسّر كـ option.
 */
class UIPullService
{
    private const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'avif'];

    public function __construct(private UIPullBinary $binary)
    {
        UIPullAdminSettings::applyToConfig(); // قيم الأدمن (Admin → UIPull Control) فوق .env
    }

    /**
     * @return array<string,mixed>
     *
     * @throws UIPullException
     */
    public function analyze(string $rawUrl): array
    {
        if (!config('uipull.enabled')) {
            throw new UIPullException('UIPull مقفول حاليًا من الإدارة.', 'disabled', 503);
        }
        $chk = UIPullUrl::check($rawUrl);
        if (!$chk['ok']) {
            throw new UIPullException(UIPullUrl::message($chk['code']), $chk['code'], 422);
        }
        $url  = $chk['url'];
        $host = $chk['host'];

        $key = 'uipull:analyze:' . sha1($url);
        $hit = Cache::get($key);
        if (is_array($hit)) {
            return $hit;
        }

        $result = null;
        $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        if (in_array($ext, self::IMAGE_EXT, true)) {
            $result = $this->imageResult($url, $host);
        }
        if ($result === null) {
            try {
                $result = $this->analyzeWithYtDlp($url, $host);
            } catch (UIPullException $e) {
                if ($e->errorCode() === 'unsupported') {
                    $result = $this->imageResult($url, $host);
                }
                if ($result === null) {
                    throw $e;
                }
            }
        }

        Cache::put($key, $result, now()->addMinutes(10));

        return $result;
    }

    /** الخيارات المشتركة لكل أوامر yt-dlp (التحليل والتحميل). */
    public function commonArgs(): array
    {
        $cache = rtrim((string) config('uipull.tmp_dir'), '/') . '/.cache';
        if (!is_dir($cache)) {
            @mkdir($cache, 0775, true);
        }
        $args = [
            '--ignore-config', '--no-playlist', '--no-warnings', '--no-exec',
            '--socket-timeout', '15', '--retries', '2',
            '--cache-dir', $cache,
        ];
        $cookies = (string) config('uipull.cookies_file', '');
        if ($cookies !== '' && is_file($cookies)) {
            array_push($args, '--cookies', $cookies);
        }
        $proxy = (string) config('uipull.proxy', '');
        if ($proxy !== '') {
            array_push($args, '--proxy', $proxy);
        }
        $js = (string) config('uipull.js_runtime', '');
        if ($js !== '' && preg_match('/\A[a-z0-9_:\/.\-]{1,120}\z/i', $js) === 1) {
            array_push($args, '--js-runtimes', $js);
        }

        return $args;
    }

    /** رسالة + كود لخطأ yt-dlp (من stderr). */
    public function mapError(string $stderr, bool $timeout = false): UIPullException
    {
        $e = strtolower($stderr);
        if ($timeout) {
            return new UIPullException('الموقع اتأخر في الرد. جرّب تاني بعد شوية.', 'timeout', 504);
        }
        if (str_contains($e, 'unsupported url')) {
            return new UIPullException('الرابط ده مش مدعوم أو مفيهوش ميديا قابلة للتحميل.', 'unsupported', 422);
        }
        if (str_contains($e, 'sign in to confirm') || str_contains($e, 'confirm you') || str_contains($e, 'login required') || str_contains($e, 'cookies')) {
            return new UIPullException('الموقع طلب تسجيل دخول أو اشتبه في السيرفر. المحتوى ده مش متاح للتحميل من المنصة حاليًا.', 'login_required', 422);
        }
        if (str_contains($e, 'private video') || str_contains($e, 'is private')) {
            return new UIPullException('الفيديو ده خاص ومش متاح للتحميل.', 'private', 422);
        }
        if (str_contains($e, 'age') && (str_contains($e, 'restrict') || str_contains($e, 'verify'))) {
            return new UIPullException('المحتوى ده مقيّد بالسن ومش متاح للتحميل.', 'age_restricted', 422);
        }
        if (str_contains($e, 'not available in your country') || str_contains($e, 'geo')) {
            return new UIPullException('المحتوى ده محجوب في بلد السيرفر.', 'geo_blocked', 422);
        }
        if (str_contains($e, 'drm')) {
            return new UIPullException('المحتوى ده محمي (DRM) ومش ممكن تحميله.', 'drm', 422);
        }
        if (str_contains($e, '429') || str_contains($e, 'too many requests')) {
            return new UIPullException('الموقع بيحدّ من الطلبات دلوقتي. جرّب تاني بعد شوية.', 'rate_limited', 429);
        }
        if (str_contains($e, 'video unavailable') || str_contains($e, 'been removed') || str_contains($e, 'does not exist') || str_contains($e, '404')) {
            return new UIPullException('المحتوى ده مش موجود أو اتحذف.', 'unavailable', 404);
        }
        if (str_contains($e, 'live event') || str_contains($e, 'is live')) {
            return new UIPullException('البث المباشر مش ممكن تحميله.', 'live', 422);
        }

        return new UIPullException('معرفتش أحلّل الرابط ده. اتأكد منه أو جرّب رابط تاني.', 'analyze_failed', 422);
    }

    /** عدد تحميلات المستخدم النهارده (للحصة). */
    public function usedToday(int $uid): int
    {
        return UIPullJob::where('user_id', $uid)->where('created_at', '>=', now()->startOfDay())->count();
    }

    public function activeCount(int $uid): int
    {
        return UIPullJob::where('user_id', $uid)->whereIn('status', UIPullJob::ACTIVE)->count();
    }

    /** @return array{daily_limit:int,used_today:int,remaining:?int,max_active:int,active:int,max_mb:int,max_minutes:int} */
    public function quota(int $uid): array
    {
        $limit = UIPullAdminSettings::dailyLimitFor($uid); // تخصيص المستخدم > حد الدور > الحد العام
        $used  = $this->usedToday($uid);

        return [
            'daily_limit' => $limit,
            'used_today'  => $used,
            'remaining'   => $limit > 0 ? max(0, $limit - $used) : null,
            'max_active'  => (int) config('uipull.max_active', 2),
            'active'      => $this->activeCount($uid),
            'max_mb'      => (int) config('uipull.max_mb', 500),
            'max_minutes' => (int) config('uipull.max_minutes', 180),
        ];
    }

    // ───────────────────────── yt-dlp ─────────────────────────

    /** @return array<string,mixed> */
    private function analyzeWithYtDlp(string $url, string $host): array
    {
        $bin = $this->binary->path();
        if ($bin === null) {
            throw new UIPullException('أداة التحميل مش جاهزة على السيرفر حاليًا. بلّغ الإدارة.', 'tool_missing', 503);
        }
        $argv = array_merge(
            [$bin, '--dump-single-json', '--skip-download'],
            $this->commonArgs(),
            ['--', $url]
        );
        $r = Cmd::run($argv, (int) config('uipull.analyze_timeout', 60));
        if ($r['timeout']) {
            throw $this->mapError('', true);
        }
        if ($r['code'] !== 0 || trim($r['out']) === '') {
            throw $this->mapError($r['err']);
        }
        $info = json_decode($r['out'], true);
        if (!is_array($info)) {
            throw new UIPullException('معرفتش أقرا بيانات الرابط ده.', 'analyze_failed', 422);
        }
        // لو الرابط قايمة تشغيل، --no-playlist بياخد أول عنصر؛ لو لسه _type=playlist ناخد أول مدخل.
        if (($info['_type'] ?? '') === 'playlist' && !empty($info['entries'][0]) && is_array($info['entries'][0])) {
            $info = $info['entries'][0];
        }
        if (!empty($info['is_live']) || ($info['live_status'] ?? '') === 'is_live') {
            throw new UIPullException('البث المباشر مش ممكن تحميله.', 'live', 422);
        }

        $maxMin   = (int) config('uipull.max_minutes', 180);
        $duration = isset($info['duration']) ? (int) round((float) $info['duration']) : null;
        $tooLong  = $duration !== null && $duration > $maxMin * 60;

        [$videoOpts, $hasAudio] = $this->buildOptions((array) ($info['formats'] ?? []), $info);
        $thumb = isset($info['thumbnail']) && is_string($info['thumbnail']) ? $info['thumbnail'] : null;

        $audioOpts = [];
        if ($hasAudio) {
            foreach ((array) config('uipull.audio_formats', ['mp3', 'm4a']) as $fmt) {
                $audioOpts[] = ['format' => $fmt, 'bitrates' => array_values((array) config('uipull.audio_bitrates', [320, 192, 128, 64]))];
            }
        }

        return [
            'url'          => $url,
            'host'         => $host,
            'source'       => (string) ($info['extractor_key'] ?? $info['extractor'] ?? $host),
            'title'        => $this->clean($info['title'] ?? $host, 300),
            'uploader'     => $this->clean($info['uploader'] ?? $info['channel'] ?? '', 150),
            'thumbnail'    => $thumb,
            'duration_sec' => $duration,
            'allowed'      => !$tooLong,
            'blocked_reason' => $tooLong ? 'too_long' : null,
            'blocked_message' => $tooLong ? 'الفيديو أطول من الحد المسموح (' . $maxMin . ' دقيقة).' : null,
            'types'        => [
                'video' => ['available' => $videoOpts !== [], 'options' => $videoOpts],
                'audio' => ['available' => $hasAudio, 'options' => $audioOpts],
                'image' => ['available' => $thumb !== null, 'kind' => $thumb !== null ? 'thumbnail' : null],
            ],
            'limits'       => ['max_mb' => (int) config('uipull.max_mb', 500), 'max_minutes' => $maxMin],
        ];
    }

    /**
     * @param  array<int,mixed> $formats
     * @param  array<string,mixed> $info
     * @return array{0:list<array<string,mixed>>,1:bool}  [خيارات الفيديو, فيه صوت؟]
     */
    private function buildOptions(array $formats, array $info): array
    {
        $bestAudio = null;
        $byRes = [];
        $hasAudio = false;
        foreach ($formats as $f) {
            if (!is_array($f)) {
                continue;
            }
            $v = ($f['vcodec'] ?? 'none') !== 'none' && !empty($f['vcodec']);
            $a = ($f['acodec'] ?? 'none') !== 'none' && !empty($f['acodec']);
            if ($a) {
                $hasAudio = true;
            }
            $size = $this->size($f);
            if ($a && !$v) {
                if ($bestAudio === null || (($f['abr'] ?? 0) > ($bestAudio['abr'] ?? 0))) {
                    $bestAudio = $f;
                }
            }
            if ($v) {
                $h = (int) ($f['height'] ?? 0);
                $w = (int) ($f['width'] ?? 0);
                $res = $h > 0 && $w > 0 ? min($h, $w) : $h; // الضلع الأقصر: بيظبط الفيديوهات الرأسية
                if ($res < 100) {
                    continue;
                }
                if (!isset($byRes[$res]) || ($size !== null && ($byRes[$res]['size'] ?? 0) < $size)) {
                    $byRes[$res] = ['size' => $size, 'has_audio' => $a, 'ext' => (string) ($f['ext'] ?? 'mp4')];
                }
            }
        }
        // مواقع بتدي ملف واحد فيه فيديو+صوت من غير metadata للـ codec (acodec فاضي) — نعتبر فيه صوت.
        if (!$hasAudio && $byRes !== []) {
            $hasAudio = true;
        }
        $audioSize = $bestAudio ? $this->size($bestAudio) : null;

        $opts = [];
        krsort($byRes);
        foreach ($byRes as $res => $d) {
            $approx = $d['size'];
            if ($approx !== null && !$d['has_audio'] && $audioSize !== null) {
                $approx += $audioSize;
            }
            $opts[] = ['height' => (int) $res, 'label' => $res . 'p', 'approx_bytes' => $approx];
        }

        return [$opts, $hasAudio];
    }

    /** @param array<string,mixed> $f */
    private function size(array $f): ?int
    {
        $s = $f['filesize'] ?? $f['filesize_approx'] ?? null;

        return is_numeric($s) && $s > 0 ? (int) $s : null;
    }

    // ───────────────────────── صورة مباشرة ─────────────────────────

    /** @return array<string,mixed>|null null = مش صورة */
    private function imageResult(string $url, string $host): ?array
    {
        $probe = $this->probeImage($url);
        if ($probe === null) {
            return null;
        }
        $maxBytes = (int) config('uipull.max_mb', 500) * 1048576;
        $tooBig = $probe['bytes'] !== null && $probe['bytes'] > $maxBytes;
        $name = pathinfo((string) parse_url($probe['url'], PHP_URL_PATH), PATHINFO_BASENAME);

        return [
            'url'          => $probe['url'],
            'host'         => $host,
            'source'       => 'DirectImage',
            'title'        => $this->clean($name !== '' ? $name : $host, 300),
            'uploader'     => '',
            'thumbnail'    => null,
            'duration_sec' => null,
            'allowed'      => !$tooBig,
            'blocked_reason' => $tooBig ? 'too_large' : null,
            'blocked_message' => $tooBig ? 'الصورة أكبر من الحد المسموح (' . (int) config('uipull.max_mb', 500) . ' ميجا).' : null,
            'types'        => [
                'video' => ['available' => false, 'options' => []],
                'audio' => ['available' => false, 'options' => []],
                'image' => ['available' => true, 'kind' => 'direct', 'format' => $probe['ext'], 'approx_bytes' => $probe['bytes']],
            ],
            'limits'       => ['max_mb' => (int) config('uipull.max_mb', 500), 'max_minutes' => (int) config('uipull.max_minutes', 180)],
        ];
    }

    /**
     * HEAD على الرابط (بحد أقصى 3 redirects، وكل hop بيتفحص تاني بـ UIPullUrl) والتأكد إنه image/*.
     * الـ IP اللي اتفحص بيتثبّت في cURL (CURLOPT_RESOLVE) فمفيش DNS rebinding بين الفحص والطلب.
     *
     * @return array{url:string,ext:string,bytes:?int}|null
     */
    private function probeImage(string $url): ?array
    {
        $map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/bmp' => 'bmp', 'image/avif' => 'avif'];
        try {
            for ($hop = 0; $hop < 4; $hop++) {
                $chk = UIPullUrl::check($url);
                if (!$chk['ok']) {
                    return null;
                }
                $p = parse_url($chk['url']);
                $port = (int) ($p['port'] ?? (($p['scheme'] ?? 'https') === 'http' ? 80 : 443));
                $ips = SafeUrl::resolve($chk['host']);
                $opts = ['allow_redirects' => false, 'connect_timeout' => 8, 'http_errors' => false];
                if ($ips !== [] && defined('CURLOPT_RESOLVE')) {
                    $ip = $ips[0];
                    $opts['curl'] = [CURLOPT_RESOLVE => [$chk['host'] . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)]];
                }
                $res = Http::timeout(15)->withOptions($opts)->withHeaders(['User-Agent' => 'Mozilla/5.0 (UIPull)'])->head($chk['url']);
                if (in_array($res->status(), [301, 302, 303, 307, 308], true)) {
                    $loc = (string) $res->header('Location');
                    if ($loc === '') {
                        return null;
                    }
                    $url = str_starts_with($loc, 'http') ? $loc : ($p['scheme'] . '://' . $p['host'] . '/' . ltrim($loc, '/'));
                    continue;
                }
                if (!$res->successful()) {
                    return null;
                }
                $ct = strtolower(trim(explode(';', (string) $res->header('Content-Type'))[0]));
                if (!isset($map[$ct])) {
                    return null;
                }
                $len = $res->header('Content-Length');

                return ['url' => $chk['url'], 'ext' => $map[$ct], 'bytes' => is_numeric($len) ? (int) $len : null];
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    private function clean(mixed $v, int $max): string
    {
        $s = trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', (string) $v) ?? '');

        return mb_substr($s, 0, $max);
    }
}
