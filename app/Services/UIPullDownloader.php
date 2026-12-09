<?php

namespace App\Services;

use App\Models\UIPullJob;
use App\Support\Cmd;
use App\Support\SafeUrl;
use App\Support\UIPullException;
use App\Support\UIPullUrl;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * UIPull — التحميل الفعلي (البند 3): بيشغّل yt-dlp (فيديو / صوت / صورة مصغّرة) أو بينزّل صورة مباشرة، جوّه مجلد مؤقت للـ job،
 * ويرجّع الملف الناتج. مبيحفظش في "جهازي" (ده شغل UIPullJobService) ومبيبعتش إشعارات.
 *
 *  - مفيش shell: Process بمصفوفة arguments، والرابط دايمًا بعد `--`.
 *  - تقدّم لحظي من yt-dlp عن طريق --progress-template (فيديو = مرحلتين: صورة ثم صوت، فالنسبة بتتوزّع عليهم).
 *  - الإلغاء: بنسأل الـ DB كل ثانية تقريبًا، ولو الحالة canceled بنقتل العملية.
 *  - حدود: الحجم (UIPULL_MAX_MB ويتقارن كمان بحد "جهازي" للمستخدم)، المدة الكلية (UIPULL_DOWNLOAD_TIMEOUT)، وعدم التقدّم (UIPULL_IDLE_TIMEOUT).
 */
class UIPullDownloader
{
    private const MIME = [
        'mp4' => 'video/mp4', 'mkv' => 'video/x-matroska', 'webm' => 'video/webm', 'mov' => 'video/quicktime',
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'opus' => 'audio/ogg', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif',
        'bmp' => 'image/bmp', 'avif' => 'image/avif',
    ];

    public function __construct(private UIPullBinary $binary, private UIPullService $svc)
    {
        UIPullAdminSettings::applyToConfig();
    }

    /** أقصى حجم مسموح بالبايت: الأصغر بين حد UIPull وحد "جهازي" للمستخدم (0 في جهازي = بلا حد). */
    public function maxBytes(int $uid): int
    {
        $max = (int) config('uipull.max_mb', 500) * 1048576;
        $drive = DriveAdminSettings::maxFileBytes($uid);

        return $drive > 0 ? min($max, $drive) : $max;
    }

    /**
     * @param  callable(int):void $progress نسبة 0..95 (الباقي لمرحلة الحفظ)
     * @return array{path:string,ext:string,mime:string,size:int}
     *
     * @throws UIPullException
     */
    public function download(UIPullJob $job, string $dir, callable $progress): array
    {
        UIPullLogins::as((int) $job->user_id); // حساب المنصة الشخصي بتاع صاحب التحميل (لو رابطه) بيتجرّب الأول
        try {
            return $this->downloadInner($job, $dir, $progress);
        } finally {
            UIPullLogins::as(null);
        }
    }

    /** @return array{path:string,ext:string,mime:string,size:int} */
    private function downloadInner(UIPullJob $job, string $dir, callable $progress): array
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new UIPullException('معرفتش أجهّز مكان التحميل المؤقت على السيرفر.', 'tmp_failed', 500);
        }
        $max = $this->maxBytes((int) $job->user_id);

        if ($job->kind === 'file') {
            return $this->downloadFile($job, $dir, $max, $progress);
        }
        if ($job->kind === 'image' && $job->format === 'direct') {
            return $this->downloadDirectImage($job, $dir, $max, $progress);
        }

        return $this->downloadWithYtDlp($job, $dir, $max, $progress);
    }

    // ───────────────────────── yt-dlp ─────────────────────────

    /** @return array{path:string,ext:string,mime:string,size:int} */
    private function downloadWithYtDlp(UIPullJob $job, string $dir, int $max, callable $progress): array
    {
        $bin = $this->binary->path();
        if ($bin === null) {
            throw new UIPullException('أداة التحميل مش جاهزة على السيرفر حاليًا. بلّغ الإدارة.', 'tool_missing', 503);
        }
        $chk = UIPullUrl::check((string) $job->url); // إعادة فحص قبل التحميل نفسه (تقليل نافذة DNS-rebinding)
        if (!$chk['ok']) {
            throw new UIPullException(UIPullUrl::message($chk['code']), $chk['code'], 422);
        }

        $argv = $this->buildArgs($job, $bin, $dir, $max, $chk['url']);
        $expectedStreams = $job->kind === 'video' ? 2 : 1;
        $isThumb = $job->kind === 'image';

        $abort = null;          // null | 'canceled' | 'too_large'
        $phase = 1;
        $lastDownloaded = 0;
        $doneBytes = 0;         // مجموع بايتات المراحل اللي خلصت
        $lastCheck = 0.0;
        $buf = '';
        $err = '';
        $outTail = '';

        $host = strtolower((string) parse_url($chk['url'], PHP_URL_HOST));
        $process = new Process($argv, $dir, null, null, (float) config('uipull.download_timeout', 700));
        $process->setIdleTimeout((float) config('uipull.idle_timeout', 90));

        $onLine = function (string $line) use (&$phase, &$lastDownloaded, &$doneBytes, &$abort, &$lastCheck, $max, $expectedStreams, $progress, $job, $process, $isThumb) {
            // الإلغاء: نسأل الـ DB كل ~ثانية.
            $now = microtime(true);
            if ($now - $lastCheck >= 1.0) {
                $lastCheck = $now;
                if (UIPullJob::whereKey($job->id)->value('status') === 'canceled') {
                    $abort = 'canceled';
                    $process->stop(5);

                    return;
                }
            }
            if (!str_starts_with($line, 'UIPULL|')) {
                return;
            }
            $f = explode('|', trim($line));
            $downloaded = isset($f[1]) && ctype_digit($f[1]) ? (int) $f[1] : 0;
            $total = isset($f[2]) && ctype_digit($f[2]) ? (int) $f[2] : (isset($f[3]) && ctype_digit($f[3]) ? (int) $f[3] : 0);

            // بداية مرحلة جديدة (الصوت بعد الصورة): العدّاد رجع لورا.
            if ($lastDownloaded > 0 && $downloaded < $lastDownloaded * 0.5) {
                $doneBytes += $lastDownloaded;
                $phase++;
            }
            $lastDownloaded = $downloaded;

            if ($doneBytes + $downloaded > $max || ($total > 0 && $doneBytes + $total > $max)) {
                $abort = 'too_large';
                $process->stop(5);

                return;
            }
            $frac = $total > 0 ? min(1.0, $downloaded / $total) : 0.0;
            $overall = (min($phase, $expectedStreams) - 1 + $frac) / $expectedStreams;
            $progress((int) max(1, min(92, round($overall * 92))));
        };

        try {
            $process->run(function (string $type, string $data) use (&$buf, &$err, &$outTail, $onLine) {
                if ($type === Process::ERR) {
                    $err = substr($err . $data, -4000);

                    return;
                }
                $buf .= $data;
                while (($pos = strpos($buf, "\n")) !== false) {
                    $line = substr($buf, 0, $pos);
                    $buf = substr($buf, $pos + 1);
                    $outTail = substr($outTail . $line . "\n", -2000);
                    $onLine($line);
                }
            });
        } catch (ProcessTimedOutException $e) {
            UIPullLogins::wipe($argv);
            throw new UIPullException('التحميل اتأخر أو وقف من غير تقدّم. جرّب تاني أو اختار جودة أقل.', 'timeout', 504);
        }
        UIPullLogins::wipe($argv); // ملفات الأسرار المؤقتة (cookies / netrc) مبتفضلش بعد التشغيل

        if ($abort === 'canceled') {
            throw new UIPullException('اتلغى التحميل.', 'canceled', 409);
        }
        if ($abort === 'too_large') {
            throw new UIPullException('حجم الملف أكبر من الحد المسموح (' . (int) ceil($max / 1048576) . ' ميجا). اختار جودة أقل.', 'too_large', 422);
        }

        $file = $this->findOutput($dir, $isThumb);
        if (!$process->isSuccessful() || $file === null) {
            if (stripos($err . $outTail, 'larger than max-filesize') !== false) {
                throw new UIPullException('حجم الملف أكبر من الحد المسموح (' . (int) ceil($max / 1048576) . ' ميجا). اختار جودة أقل.', 'too_large', 422);
            }
            $ex = $this->svc->mapError($err . $outTail);
            if (in_array($ex->errorCode(), ['login_required', 'age_restricted'], true)) {
                UIPullLogins::markFail($host, $ex->raw());
            }
            throw $ex;
        }
        UIPullLogins::markOk($host);

        return $this->finish($file, $max);
    }

    /** @return list<string> */
    private function buildArgs(UIPullJob $job, string $bin, string $dir, int $max, string $url): array
    {
        $args = array_merge([$bin], $this->svc->commonArgs($url), [
            '--newline', '--no-colors',
            '--progress-template', 'download:UIPULL|%(progress.downloaded_bytes)s|%(progress.total_bytes)s|%(progress.total_bytes_estimate)s',
            '--max-filesize', max(1, (int) ceil($max / 1048576)) . 'M',
        ]);
        $ff = Cmd::find('ffmpeg');
        if ($ff !== null) {
            array_push($args, '--ffmpeg-location', dirname($ff));
        }

        if ($job->kind === 'video') {
            $q = max(100, (int) ($job->quality ?: 720));
            array_push(
                $args,
                '-f', 'bv*+ba/b',
                '-S', 'res:' . $q . ',ext:mp4:m4a', // الضلع الأقصر <= الجودة المطلوبة، وتفضيل mp4/m4a
                '--merge-output-format', 'mp4',
                '--embed-metadata',
                '-o', $dir . '/out.%(ext)s'
            );
        } elseif ($job->kind === 'audio') {
            $fmt = in_array((string) $job->format, (array) config('uipull.audio_formats', ['mp3', 'm4a']), true) ? (string) $job->format : 'mp3';
            $br = (int) ($job->quality ?: 192);
            array_push(
                $args,
                '-f', 'ba/b',
                '-x', '--audio-format', $fmt, '--audio-quality', $br . 'K',
                '--embed-metadata',
                '-o', $dir . '/out.%(ext)s'
            );
        } else { // صورة مصغّرة
            array_push(
                $args,
                '--skip-download', '--write-thumbnail', '--convert-thumbnails', 'jpg',
                '-o', 'thumbnail:' . $dir . '/out.%(ext)s'
            );
        }
        array_push($args, '--', $url);

        return $args;
    }

    private function findOutput(string $dir, bool $imageOnly): ?string
    {
        $best = null;
        $bestSize = -1;
        foreach (glob($dir . '/out.*') ?: [] as $f) {
            $ext = strtolower((string) pathinfo($f, PATHINFO_EXTENSION));
            if (!is_file($f) || in_array($ext, ['part', 'ytdl', 'temp', 'json', 'vtt', 'srt', 'description', 'tmp'], true)
                || str_contains($f, '.part') || str_contains($f, '.temp.')) {
                continue;
            }
            if ($imageOnly && !in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                continue;
            }
            $size = (int) filesize($f);
            if ($imageOnly && $ext === 'jpg') {
                return $f; // الصورة بعد التحويل
            }
            if ($size > $bestSize) {
                $best = $f;
                $bestSize = $size;
            }
        }

        return $bestSize > 0 ? $best : null;
    }

    // ───────────────────────── صورة مباشرة ─────────────────────────

    /** @return array{path:string,ext:string,mime:string,size:int} */
    private function downloadDirectImage(UIPullJob $job, string $dir, int $max, callable $progress): array
    {
        $dest = $dir . '/out.bin';
        $url = (string) $job->url;
        $done = false;

        for ($hop = 0; $hop < 4 && !$done; $hop++) {
            $chk = UIPullUrl::check($url);
            if (!$chk['ok']) {
                throw new UIPullException(UIPullUrl::message($chk['code']), $chk['code'], 422);
            }
            $p = parse_url($chk['url']);
            $port = (int) ($p['port'] ?? (($p['scheme'] ?? 'https') === 'http' ? 80 : 443));
            $ips = SafeUrl::resolve($chk['host']);
            $opts = ['allow_redirects' => false, 'connect_timeout' => 10, 'http_errors' => false, 'sink' => $dest];
            if ($ips !== [] && defined('CURLOPT_RESOLVE')) {
                $ip = $ips[0];
                $opts['curl'] = [CURLOPT_RESOLVE => [$chk['host'] . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)]];
            }
            $opts['progress'] = function ($dlTotal, $dlNow) use ($max, $progress) {
                if ($dlNow > $max || $dlTotal > $max) {
                    throw new UIPullException('الصورة أكبر من الحد المسموح.', 'too_large', 422);
                }
                if ($dlTotal > 0) {
                    $progress((int) max(1, min(92, round($dlNow / $dlTotal * 92))));
                }
            };

            try {
                $res = Http::timeout((int) config('uipull.download_timeout', 700))
                    ->withOptions($opts)
                    ->withHeaders(['User-Agent' => 'Mozilla/5.0 (UIPull)'])
                    ->get($chk['url']);
            } catch (UIPullException $e) {
                @unlink($dest);
                throw $e;
            } catch (\Throwable $e) {
                @unlink($dest);
                throw new UIPullException('معرفتش أنزّل الصورة. جرّب تاني.', 'download_failed', 502);
            }
            $status = $res->status();
            $loc = (string) $res->header('Location');
            unset($res);
            gc_collect_cycles();

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                @unlink($dest);
                if ($loc === '') {
                    throw new UIPullException('الرابط بيحوّل لمكان غير صالح.', 'download_failed', 502);
                }
                $url = str_starts_with($loc, 'http') ? $loc : ($p['scheme'] . '://' . $p['host'] . '/' . ltrim($loc, '/'));
                continue;
            }
            if ($status < 200 || $status >= 300) {
                @unlink($dest);
                throw new UIPullException('الموقع رفض تحميل الصورة (' . $status . ').', 'download_failed', 502);
            }
            $done = true;
        }
        if (!$done || !is_file($dest)) {
            throw new UIPullException('الرابط بيحوّل أكتر من اللازم.', 'download_failed', 502);
        }

        // نتأكد إن الملف صورة فعلًا من محتواه (مش من اسمه ولا من Content-Type بس).
        $mime = (string) (function_exists('mime_content_type') ? @mime_content_type($dest) : '');
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/bmp' => 'bmp', 'image/avif' => 'avif'][$mime] ?? null;
        if ($ext === null) {
            @unlink($dest);
            throw new UIPullException('الرابط ده مش صورة صالحة.', 'unsupported', 422);
        }
        $final = $dir . '/out.' . $ext;
        @rename($dest, $final);

        return $this->finish($final, $max);
    }

    // ───────────────────────── أي ملف (kind = file) ─────────────────────────

    /** أنواع المحتوى اللي بنرفضها حتى لو الامتداد شكله بريء (سكريبتات / تنفيذيات / صفحات). */
    private const REJECT_MIME = [
        'text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/x-php', 'application/x-httpd-php', 'text/javascript',
        'application/javascript', 'application/x-javascript', 'application/x-dosexec', 'application/x-msdownload',
        'application/x-executable', 'application/x-sharedlib', 'application/x-pie-executable', 'application/x-mach-binary',
        'application/x-sh', 'text/x-shellscript', 'application/java-archive', 'application/vnd.android.package-archive',
    ];

    /**
     * تحميل ملف مباشر (أي نوع) بالـ HTTP: كل hop بيتفحص (UIPullUrl) والـ IP بيتثبّت، والحجم بيتراقب أثناء التحميل،
     * والإلغاء بيتفحص كل ثانية. الامتداد من (اختيار التحليل > Content-Disposition > Content-Type > الرابط)،
     * والمحتوى بيتفحص فعليًا: صفحات HTML وسكريبتات وتنفيذيات مرفوضة حتى لو الاسم بريء.
     *
     * @return array{path:string,ext:string,mime:string,size:int}
     */
    private function downloadFile(UIPullJob $job, string $dir, int $max, callable $progress): array
    {
        $dest = $dir . '/out.bin';
        $url = (string) $job->url;
        $done = false;
        $headers = ['ct' => '', 'cd' => ''];
        $lastCheck = 0.0;

        for ($hop = 0; $hop < 5 && !$done; $hop++) {
            $chk = UIPullUrl::check($url);
            if (!$chk['ok']) {
                throw new UIPullException(UIPullUrl::message($chk['code']), $chk['code'], 422);
            }
            $p = parse_url($chk['url']);
            $port = (int) ($p['port'] ?? (($p['scheme'] ?? 'https') === 'http' ? 80 : 443));
            $ips = SafeUrl::resolve($chk['host']);
            $opts = ['allow_redirects' => false, 'connect_timeout' => 10, 'http_errors' => false, 'sink' => $dest];
            if ($ips !== [] && defined('CURLOPT_RESOLVE')) {
                $ip = $ips[0];
                $opts['curl'] = [CURLOPT_RESOLVE => [$chk['host'] . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)]];
            }
            $opts['progress'] = function ($dlTotal, $dlNow) use ($max, $progress, $job, &$lastCheck) {
                if ($dlNow > $max || $dlTotal > $max) {
                    throw new UIPullException('حجم الملف أكبر من الحد المسموح (' . (int) ceil($max / 1048576) . ' ميجا).', 'too_large', 422);
                }
                $now = microtime(true);
                if ($now - $lastCheck >= 1.0) {
                    $lastCheck = $now;
                    if (UIPullJob::whereKey($job->id)->value('status') === 'canceled') {
                        throw new UIPullException('اتلغى التحميل.', 'canceled', 409);
                    }
                }
                if ($dlTotal > 0) {
                    $progress((int) max(1, min(92, round($dlNow / $dlTotal * 92))));
                }
            };

            try {
                $res = Http::timeout((int) config('uipull.download_timeout', 700))
                    ->withOptions($opts)
                    ->withHeaders([
                        'User-Agent' => UIPullPageScraper::UA_BROWSER,
                        'Accept'     => '*/*',
                        'Referer'    => ($p['scheme'] ?? 'https') . '://' . $p['host'] . '/', // بعض السيرفرات بترفض الطلب من غير Referer (hotlink)
                    ])
                    ->get($chk['url']);
            } catch (UIPullException $e) {
                @unlink($dest);
                throw $e;
            } catch (\Throwable $e) {
                @unlink($dest);
                throw new UIPullException('معرفتش أنزّل الملف. جرّب تاني.', 'download_failed', 502);
            }
            $status = $res->status();
            $loc = (string) $res->header('Location');
            $headers = ['ct' => (string) $res->header('Content-Type'), 'cd' => (string) $res->header('Content-Disposition')];
            unset($res);
            gc_collect_cycles();

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                @unlink($dest);
                $next = $loc !== '' ? UIPullPageScraper::absolutize($loc, $chk['url']) : null;
                if ($next === null) {
                    throw new UIPullException('الرابط بيحوّل لمكان غير صالح.', 'download_failed', 502);
                }
                $url = $next;
                continue;
            }
            if ($status < 200 || $status >= 300) {
                @unlink($dest);
                throw new UIPullException('الموقع رفض تحميل الملف (' . $status . ').', 'download_failed', 502);
            }
            $done = true;
        }
        if (!$done || !is_file($dest)) {
            throw new UIPullException('الرابط بيحوّل أكتر من اللازم.', 'download_failed', 502);
        }

        // المحتوى الفعلي (مش الاسم ولا Content-Type بس).
        $mime = strtolower((string) (function_exists('mime_content_type') ? @mime_content_type($dest) : ''));
        if (in_array($mime, self::REJECT_MIME, true)) {
            @unlink($dest);
            throw new UIPullException('الرابط ده رجّع صفحة أو ملف تنفيذي مش ملف عادي، فمش هينفع يتحمّل.', 'blocked_type', 422);
        }

        $ext = strtolower((string) $job->format);
        if (!preg_match('/\A[a-z0-9]{1,5}\z/', $ext) || $ext === 'direct') {
            $ext = '';
        }
        if ($ext === '') {
            $dn = UIPullPageScraper::dispositionName($headers['cd']);
            $ext = $dn !== null ? strtolower((string) pathinfo($dn, PATHINFO_EXTENSION)) : '';
        }
        if (!preg_match('/\A[a-z0-9]{1,5}\z/', $ext)) {
            $ext = UIPullPageScraper::extFromMime($headers['ct']) ?? UIPullPageScraper::extFromMime($mime) ?? '';
        }
        if ($ext === '') {
            $ext = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        }
        if (!preg_match('/\A[a-z0-9]{1,5}\z/', $ext)) {
            $ext = 'bin';
        }
        if (in_array($ext, UIPullPageScraper::BLOCKED_EXT, true)) {
            @unlink($dest);
            throw new UIPullException('نوع الملف ده (' . strtoupper($ext) . ') مش مسموح بتحميله على المنصة.', 'blocked_type', 422);
        }
        $final = $dir . '/out.' . $ext;
        if (!@rename($dest, $final)) {
            @unlink($dest);
            throw new UIPullException('معرفتش أجهّز الملف بعد التحميل.', 'download_failed', 500);
        }

        return $this->finish($final, $max);
    }

    // ───────────────────────── مشترك ─────────────────────────

    /** @return array{path:string,ext:string,mime:string,size:int} */
    private function finish(string $file, int $max): array
    {
        $size = (int) filesize($file);
        if ($size <= 0) {
            @unlink($file);
            throw new UIPullException('الملف اللي نزل فاضي.', 'download_failed', 502);
        }
        if ($size > $max) {
            @unlink($file);
            throw new UIPullException('حجم الملف أكبر من الحد المسموح (' . (int) ceil($max / 1048576) . ' ميجا). اختار جودة أقل.', 'too_large', 422);
        }
        $ext = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));

        return ['path' => $file, 'ext' => $ext, 'mime' => self::MIME[$ext] ?? 'application/octet-stream', 'size' => $size];
    }
}
