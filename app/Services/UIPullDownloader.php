<?php

namespace App\Services;

use App\Models\UIPullJob;
use App\Support\Cmd;
use App\Support\SafeUrl;
use App\Support\UIPullException;
use App\Support\UIPullHttp;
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
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'opus' => 'audio/ogg', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav', 'flac' => 'audio/flac',
        'srt' => 'application/x-subrip', 'vtt' => 'text/vtt',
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
     * @param  callable(int,?float=,?int=):void $progress نسبة 0..95 (الباقي لمرحلة الحفظ) + السرعة (بايت/ثانية) والوقت المتبقي (ثواني) لو معروفين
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

        if ($job->kind === 'video' && \App\Support\UIPullOwnReel::reelId((string) $job->url, false) !== null) {
            return $this->copyOwnReel($job, $dir, $max, $progress);
        }
        if ($job->kind === 'file') {
            return $this->downloadFile($job, $dir, $max, $progress);
        }
        if ($job->kind === 'image' && $job->format === 'direct') {
            return $this->downloadDirectImage($job, $dir, $max, $progress);
        }

        return $this->downloadWithYtDlp($job, $dir, $max, $progress);
    }

    /**
     * ريل من المنصة نفسها: بننسخ ملف الـ mp4 من التخزين الداخلي (مفيش HTTP ولا yt-dlp).
     *
     * @return array{path:string,ext:string,mime:string,size:int}
     */
    private function copyOwnReel(UIPullJob $job, string $dir, int $max, callable $progress): array
    {
        $src = \App\Support\UIPullOwnReel::locate((int) $job->user_id, (string) $job->url);
        $final = $dir . '/out.' . $src['ext'];
        $progress(10);
        if (!@copy($src['path'], $final)) {
            @unlink($final);
            throw new UIPullException('معرفتش أنسخ ملف الريل.', 'download_failed', 500);
        }
        $progress(90);
        $this->assertContent($final, 'video');

        return $this->finish($final, $max);
    }

    // ───────────────────────── yt-dlp ─────────────────────────

    /** @return array{path:string,ext:string,mime:string,size:int} */
    private function downloadWithYtDlp(UIPullJob $job, string $dir, int $max, callable $progress): array
    {
        $bin = $this->binary->path();
        if ($bin === null) {
            throw new UIPullException('أداة التحميل غير جاهزة على الخادم حاليًا. أبلغ الإدارة.', 'tool_missing', 503);
        }
        $chk = UIPullUrl::check((string) $job->url); // إعادة فحص قبل التحميل نفسه (تقليل نافذة DNS-rebinding)
        if (!$chk['ok']) {
            throw new UIPullException(UIPullUrl::message($chk['code']), $chk['code'], 422);
        }

        $argv = $this->buildArgs($job, $bin, $dir, $max, $chk['url']);
        $expectedStreams = $job->kind === 'video' ? 2 : 1;
        $mode = $job->kind === 'image' ? 'image' : ($job->kind === 'subtitle' ? 'subtitle' : 'media');

        $abort = null;          // null | 'canceled' | 'too_large'
        $phase = 1;
        $lastDownloaded = 0;
        $doneBytes = 0;         // مجموع بايتات المراحل اللي خلصت
        $lastCheck = 0.0;
        $buf = '';
        $err = '';
        $outTail = '';

        $host = strtolower((string) parse_url($chk['url'], PHP_URL_HOST));
        // yt-dlp بيشتغل ببيئة نضيفة: مفيش APP_KEY ولا DB_* ولا AWS_* ولا أي سر تاني من بيئة Laravel.
        $process = new Process($argv, $dir, self::sanitizedEnv(), null, (float) config('uipull.download_timeout', 700));
        $process->setIdleTimeout((float) config('uipull.idle_timeout', 90));

        $self = $this;
        $onLine = function (string $line) use (&$phase, &$lastDownloaded, &$doneBytes, &$abort, &$lastCheck, $max, $expectedStreams, $progress, $job, $process, $dir, $self) {
            // الإلغاء + حجم المجلد المؤقت: نسأل كل ~ثانية.
            $now = microtime(true);
            if ($now - $lastCheck >= 1.0) {
                $lastCheck = $now;
                if (UIPullJob::whereKey($job->id)->value('status') === 'canceled') {
                    $abort = 'canceled';
                    $process->stop(5);

                    return;
                }
                // الصوت والفيديو بينزلوا كملفين منفصلين وبعدين بيتدمجوا، فالمجلد ممكن يوصل لضعف الحد؛ فوق كده نوقف.
                if ($self->dirBytes($dir) > $max * 2 + 16 * 1048576) {
                    $abort = 'too_large';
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
            $speed = isset($f[4]) && is_numeric($f[4]) && (float) $f[4] > 0 ? (float) $f[4] : null;
            $eta = isset($f[5]) && ctype_digit($f[5]) ? (int) $f[5] : null;
            $progress((int) max(1, min(92, round($overall * 92))), $speed, $eta);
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
            throw new UIPullException('تأخر التحميل أو توقف دون تقدّم. حاول مرة أخرى أو اختر جودة أقل.', 'timeout', 504);
        } finally {
            // ملفات الأسرار المؤقتة (cookies / netrc) مبتفضلش بعد التشغيل مهما حصل (نجاح / مهلة / أي استثناء تاني).
            if ($process->isRunning()) {
                $process->stop(3);
            }
            UIPullLogins::wipe($argv);
        }

        if ($abort === 'canceled') {
            throw new UIPullException('أُلغي التحميل.', 'canceled', 409);
        }
        if ($abort === 'too_large') {
            throw new UIPullException('حجم الملف أكبر من الحد المسموح (' . (int) ceil($max / 1048576) . ' ميجا). اختار جودة أقل.', 'too_large', 422);
        }

        $file = $this->findOutput($dir, $mode);
        if (!$process->isSuccessful() || $file === null) {
            if (stripos($err . $outTail, 'larger than max-filesize') !== false) {
                throw new UIPullException('حجم الملف أكبر من الحد المسموح (' . (int) ceil($max / 1048576) . ' ميجا). اختار جودة أقل.', 'too_large', 422);
            }
            if (stripos($err . $outTail, 'does not pass filter') !== false) {
                throw new UIPullException('هذا الفيديو غير مسموح بتحميله: أطول من الحد المسموح (' . (int) config('uipull.max_minutes', 180) . ' دقيقة)، أو بث مباشر، أو محتوى للبالغين.', 'too_long', 422);
            }
            $ex = $this->svc->mapError($err . $outTail);
            if (in_array($ex->errorCode(), ['login_required', 'age_restricted'], true)) {
                UIPullLogins::markFail($host, $ex->raw());
            }
            throw $ex;
        }
        UIPullLogins::markOk($host);
        $this->assertContent($file, $job->kind);

        return $this->finish($file, $max);
    }

    /** @return list<string> */
    private function buildArgs(UIPullJob $job, string $bin, string $dir, int $max, string $url): array
    {
        $args = array_merge([$bin], $this->svc->commonArgs($url), [
            '--newline', '--no-colors',
            '--progress-template', 'download:UIPULL|%(progress.downloaded_bytes)s|%(progress.total_bytes)s|%(progress.total_bytes_estimate)s|%(progress.speed)s|%(progress.eta)s',
            '--max-filesize', max(1, (int) ceil($max / 1048576)) . 'M',
        ]);
        $ff = Cmd::find('ffmpeg');
        if ($ff !== null) {
            array_push($args, '--ffmpeg-location', dirname($ff));
        }

        if (in_array($job->kind, ['video', 'audio'], true)) {
            // التحميل الجماعي بيبدأ من غير تحليل، فحد المدة والبث المباشر بيتفحصوا هنا (duration مجهولة = تعدّي).
            // + age_limit<=?17: أي فيديو الموقع نفسه مصنّفه للكبار (18+) بيتخطّاه yt-dlp (مجهول التصنيف = تعدّي، وبيتفحص بعد التحميل بالفاحص).
            array_push($args, '--match-filter', '!is_live & age_limit<=?17 & duration<=?' . (max(1, (int) config('uipull.max_minutes', 180)) * 60));
        }

        if ($job->kind === 'video') {
            $q = self::normalizeHeight((int) ($job->quality ?: 720));
            // الحاوية: mp4 (الأوسع توافقًا) / mkv (بدون إعادة ترميز لأي كودك) / webm (VP9 + Opus).
            $cont = in_array((string) $job->format, (array) config('uipull.video_containers', ['mp4']), true) ? (string) $job->format : 'mp4';
            $sort = $cont === 'webm' ? 'res:' . $q . ',vcodec:vp9,acodec:opus' : ($cont === 'mkv' ? 'res:' . $q : 'res:' . $q . ',ext:mp4:m4a');
            array_push(
                $args,
                '-f', 'bv*+ba/b',
                '-S', $sort, // الضلع الأقصر <= الجودة المطلوبة، وتفضيل الصيغة المطلوبة
                '--merge-output-format', $cont,
                '--embed-metadata',
                '-o', $dir . '/out.%(ext)s'
            );
        } elseif ($job->kind === 'audio') {
            $fmt = in_array((string) $job->format, (array) config('uipull.audio_formats', ['mp3', 'm4a']), true) ? (string) $job->format : 'mp3';
            $br = self::normalizeBitrate((int) ($job->quality ?: 192));
            $lossless = in_array($fmt, (array) config('uipull.audio_lossless', ['flac', 'wav']), true);
            array_push($args, '-f', 'ba/b', '-x', '--audio-format', $fmt);
            if (!$lossless) {
                array_push($args, '--audio-quality', $br . 'K'); // FLAC / WAV بدون ضغط: مفيش bitrate
            }
            array_push($args, '--embed-metadata', '-o', $dir . '/out.%(ext)s');
        } elseif ($job->kind === 'subtitle') {
            $lang = (string) $job->format;
            if (preg_match('/\A[A-Za-z]{2,3}(-[A-Za-z0-9]{2,5})?(-orig)?\z/', $lang) !== 1) {
                throw new UIPullException('لغة الترجمة غير صالحة.', 'invalid_kind', 422);
            }
            array_push($args, '--skip-download', '--write-subs', '--write-auto-subs', '--sub-langs', $lang, '--sub-format', 'srt/vtt/best');
            if ($ff !== null) {
                array_push($args, '--convert-subs', 'srt'); // التحويل محتاج ffmpeg؛ من غيره بتتسلّم بصيغة VTT
            }
            array_push($args, '-o', 'subtitle:' . $dir . '/out.%(ext)s');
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

    /** @param string $mode media | image | subtitle */
    private function findOutput(string $dir, string $mode = 'media'): ?string
    {
        $best = null;
        $bestSize = -1;
        foreach (glob($dir . '/out.*') ?: [] as $f) {
            $ext = strtolower((string) pathinfo($f, PATHINFO_EXTENSION));
            if (!is_file($f) || str_contains($f, '.part') || str_contains($f, '.temp.')) {
                continue;
            }
            if ($mode === 'subtitle') {
                if (!in_array($ext, ['srt', 'vtt'], true)) {
                    continue;
                }
                $size = (int) filesize($f);
                if ($ext === 'srt' && $size > 0) {
                    return $f; // بعد التحويل
                }
                if ($size > $bestSize) {
                    $best = $f;
                    $bestSize = $size;
                }
                continue;
            }
            if (in_array($ext, ['part', 'ytdl', 'temp', 'json', 'vtt', 'srt', 'description', 'tmp'], true)) {
                continue;
            }
            if ($mode === 'image' && !in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                continue;
            }
            $size = (int) filesize($f);
            if ($mode === 'image' && $ext === 'jpg') {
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
            $lastCheck = 0.0;
            $opts['progress'] = function ($dlTotal, $dlNow) use ($max, $progress, $job, &$lastCheck) {
                if ($dlNow > $max || $dlTotal > $max) {
                    throw new UIPullException('الصورة أكبر من الحد المسموح.', 'too_large', 422);
                }
                // الإلغاء: نفس فحص الملفات العادية (كل ~ثانية) عشان صورة كبيرة متفضلش تنزل بعد ما الطالب يلغيها.
                $now = microtime(true);
                if ($now - $lastCheck >= 1.0) {
                    $lastCheck = $now;
                    if (UIPullJob::whereKey($job->id)->value('status') === 'canceled') {
                        throw new UIPullException('أُلغي التحميل.', 'canceled', 409);
                    }
                }
                if ($dlTotal > 0) {
                    $progress((int) max(1, min(92, round($dlNow / $dlTotal * 92))));
                }
            };

            try {
                $res = Http::timeout((int) config('uipull.download_timeout', 700))
                    ->withOptions($opts)
                    ->withHeaders(UIPullHttp::ladder($chk['url'], 'file')[0]['headers'])
                    ->get($chk['url']);
            } catch (UIPullException $e) {
                @unlink($dest);
                throw $e;
            } catch (\Throwable $e) {
                @unlink($dest);
                throw new UIPullException('تعذّر تنزيل الصورة. حاول مرة أخرى.', 'download_failed', 502);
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
                $next = UIPullPageScraper::absolutize($loc, $chk['url']); // ../x.jpg و //cdn/x.jpg و ?a=1 كلها بتتحل صح
                if ($next === null) {
                    throw new UIPullException('الرابط بيحوّل لمكان غير صالح.', 'download_failed', 502);
                }
                $url = $next;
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
            throw new UIPullException('هذا الرابط ليس صورة صالحة.', 'unsupported', 422);
        }
        if (!self::signatureOk($dest, $ext)) {
            @unlink($dest);
            throw new UIPullException('هذا الرابط ليس صورة صالحة.', 'unsupported', 422);
        }
        $final = $dir . '/out.' . $ext;
        if (!@rename($dest, $final)) {
            @unlink($dest);
            throw new UIPullException('معرفتش أجهّز الصورة بعد التحميل.', 'download_failed', 500);
        }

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
        // روابط البث (HLS / DASH): مش ملف عادي، yt-dlp + ffmpeg هما اللي بيجمّعوا القطع في فيديو واحد.
        $sext = strtolower((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        if (in_array($sext, ['m3u8', 'mpd'], true)) {
            $c = clone $job;
            $c->kind = 'video';
            $c->quality = 1080;
            $c->format = 'mp4';

            return $this->downloadWithYtDlp($c, $dir, $max, $progress);
        }
        $done = false;
        $headers = ['ct' => '', 'cd' => ''];
        $lastCheck = 0.0;
        $started = microtime(true);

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
            $opts['progress'] = function ($dlTotal, $dlNow) use ($max, $progress, $job, &$lastCheck, $started) {
                if ($dlNow > $max || $dlTotal > $max) {
                    throw new UIPullException('حجم الملف أكبر من الحد المسموح (' . (int) ceil($max / 1048576) . ' ميجا).', 'too_large', 422);
                }
                $now = microtime(true);
                if ($now - $lastCheck >= 1.0) {
                    $lastCheck = $now;
                    if (UIPullJob::whereKey($job->id)->value('status') === 'canceled') {
                        throw new UIPullException('أُلغي التحميل.', 'canceled', 409);
                    }
                }
                if ($dlTotal > 0) {
                    $el = $now - $started;
                    $speed = $dlNow > 0 && $el > 0.5 ? $dlNow / $el : null;
                    $eta = $speed !== null && $speed > 0 ? (int) max(0, round(($dlTotal - $dlNow) / $speed)) : null;
                    $progress((int) max(1, min(92, round($dlNow / $dlTotal * 92))), $speed, $eta);
                }
            };

            try {
                // سلّم الهويات: 403/406/429/503 = نجرّب هوية متصفح تانية (Referer / UA / HTTP1.1) قبل الفشل.
                $res = null;
                foreach (array_slice(UIPullHttp::ladder($chk['url'], 'file'), 0, 5) as $i => $profile) {
                    if ($i > 0) {
                        unset($res);
                        @unlink($dest);
                        usleep(max(1, (int) $profile['pause']) * 400000);
                    }
                    $try = $opts;
                    $try['curl'] = ($opts['curl'] ?? []) + UIPullHttp::curlExtra($profile);
                    $res = Http::timeout((int) config('uipull.download_timeout', 700))
                        ->withOptions($try)
                        ->withHeaders($profile['headers'])
                        ->get($chk['url']);
                    if (!UIPullHttp::retryable($res->status())) {
                        break;
                    }
                }
            } catch (UIPullException $e) {
                @unlink($dest);
                throw $e;
            } catch (\Throwable $e) {
                @unlink($dest);
                throw new UIPullException('تعذّر تنزيل الملف. حاول مرة أخرى.', 'download_failed', 502);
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
                throw new UIPullException(match (true) {
                    $status === 404 || $status === 410 => 'الملف غير موجود أو حُذف من الموقع (' . $status . ').',
                    $status === 401 => 'الملف يتطلب تسجيل الدخول (401) وغير متاح للتحميل العام.',
                    $status === 403 => 'رفض الموقع تحميل الملف (403) حتى بعد تجربة أكثر من طريقة. غالبًا هو محمي أو يتطلب تسجيل الدخول.',
                    $status === 429 => 'الموقع يقيّد الطلبات حاليًا (429). حاول بعد قليل.',
                    $status >= 500 => 'يواجه خادم الموقع مشكلة حاليًا (' . $status . '). حاول بعد قليل.',
                    default => 'الموقع رفض تحميل الملف (' . $status . ').',
                }, 'download_failed', 502);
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
            throw new UIPullException('أعاد هذا الرابط صفحة أو ملفًا تنفيذيًا وليس ملفًا عاديًا، لذا لا يمكن تحميله.', 'blocked_type', 422);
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
        if (!preg_match('/\A[a-z0-9]{1,5}\z/', $ext) || $ext === 'bin') {
            // مفيش امتداد واضح (رابط تحميل من غير اسم ملف): نعرف النوع من محتوى الملف الفعلي.
            $ext = UIPullPageScraper::extFromMime($mime) ?? (preg_match('/\A[a-z0-9]{1,5}\z/', $ext) ? $ext : 'bin');
        }
        if (in_array($ext, UIPullPageScraper::BLOCKED_EXT, true)) {
            @unlink($dest);
            throw new UIPullException('نوع هذا الملف (' . strtoupper($ext) . ') غير مسموح بتحميله على المنصة.', 'blocked_type', 422);
        }
        // الامتداد لازم يطابق التوقيع الفعلي للأنواع الحساسة (PDF / ZIP / Office / صور ...)، مش بس الاسم.
        if (!self::signatureOk($dest, $ext)) {
            @unlink($dest);
            throw new UIPullException('محتوى الملف غير مطابق لامتداده (' . strtoupper($ext) . ')، فمش هينفع يتحمّل.', 'blocked_type', 422);
        }
        $final = $dir . '/out.' . $ext;
        if (!@rename($dest, $final)) {
            @unlink($dest);
            throw new UIPullException('معرفتش أجهّز الملف بعد التحميل.', 'download_failed', 500);
        }

        return $this->finish($final, $max);
    }

    // ───────────────────────── مشترك ─────────────────────────

    /** صيغ مسموحة لكل نوع تحميل ناتج من yt-dlp (سياسة سماح، مش قايمة رفض). */
    private const ALLOWED_EXT = [
        'video'    => ['mp4', 'mkv', 'webm'],
        'audio'    => ['mp3', 'm4a', 'opus', 'flac', 'wav', 'ogg'],
        'subtitle' => ['srt', 'vtt'],
        'image'    => ['jpg', 'jpeg', 'png', 'webp'],
    ];

    /** بداية كل ملف حسّاس (الـ magic bytes). الامتداد اللي مش هنا مبيتفحصش بالتوقيع (نصوص / CSV / ...). */
    private const SIGNATURES = [
        'pdf'  => ["%PDF"],
        'zip'  => ["PK\x03\x04", "PK\x05\x06"],
        'docx' => ["PK\x03\x04"], 'xlsx' => ["PK\x03\x04"], 'pptx' => ["PK\x03\x04"],
        'odt'  => ["PK\x03\x04"], 'ods' => ["PK\x03\x04"], 'odp' => ["PK\x03\x04"], 'epub' => ["PK\x03\x04"],
        'doc'  => ["\xD0\xCF\x11\xE0"], 'xls' => ["\xD0\xCF\x11\xE0"], 'ppt' => ["\xD0\xCF\x11\xE0"],
        'png'  => ["\x89PNG"],
        'jpg'  => ["\xFF\xD8\xFF"], 'jpeg' => ["\xFF\xD8\xFF"],
        'gif'  => ["GIF87a", "GIF89a"],
        'webp' => ["RIFF"],
        'bmp'  => ["BM"],
        'gz'   => ["\x1F\x8B"],
        'rar'  => ["Rar!"],
        '7z'   => ["7z\xBC\xAF"],
        'flac' => ["fLaC"],
        'ogg'  => ["OggS"], 'opus' => ["OggS"],
        'wav'  => ["RIFF"],
    ];

    /** @return bool true لو الامتداد مالوش توقيع معروف، أو لو بداية الملف بتطابقه. */
    public static function signatureOk(string $path, string $ext): bool
    {
        $ext = strtolower($ext);
        $sigs = self::SIGNATURES[$ext] ?? null;
        if ($sigs === null && $ext !== 'mp3') {
            return true;
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return false;
        }
        $head = (string) fread($fh, 16);
        fclose($fh);
        if ($ext === 'mp3') { // ID3 أو بداية إطار MPEG (11 بت sync)
            return str_starts_with($head, 'ID3') || (strlen($head) >= 2 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0);
        }
        foreach ($sigs as $sig) {
            if (str_starts_with($head, $sig)) {
                return true;
            }
        }

        return false;
    }

    /** أقرب جودة فيديو مسموحة (≤ المطلوب، وإلا أقل واحدة). */
    public static function normalizeHeight(int $q): int
    {
        $heights = array_map('intval', (array) config('uipull.video_heights', [2160, 1440, 1080, 720, 480, 360, 240, 144]));
        rsort($heights);
        foreach ($heights as $h) {
            if ($h <= $q) {
                return $h;
            }
        }

        return $heights !== [] ? end($heights) : 720;
    }

    /** bitrate صوت من القايمة المسموحة بس (غير كده 192). */
    public static function normalizeBitrate(int $br): int
    {
        $rates = array_map('intval', (array) config('uipull.audio_bitrates', [320, 192, 128, 64]));

        return in_array($br, $rates, true) ? $br : (in_array(192, $rates, true) ? 192 : ($rates[0] ?? 192));
    }

    /**
     * بيئة نضيفة لـ yt-dlp: بنشيل كل متغيرات البيئة ما عدا القايمة اللازمة لتشغيله (PATH / HOME / اللغة / شهادات SSL ...).
     * Process بيعتبر القيمة false = "امسح المتغير" فمفيش سر من بيئة Laravel بيوصل للأداة (ولا لأي سكريبت لسه شغّال من موقع).
     *
     * @return array<string,string|false>
     */
    public static function sanitizedEnv(): array
    {
        $keep = ['PATH', 'HOME', 'USER', 'LANG', 'LANGUAGE', 'TMPDIR', 'TEMP', 'TMP', 'TZ',
            'SSL_CERT_FILE', 'SSL_CERT_DIR', 'REQUESTS_CA_BUNDLE', 'CURL_CA_BUNDLE'];
        $prefixes = ['LC_', 'XDG_', 'DENO_', 'NODE_'];
        $names = array_unique(array_merge(array_keys($_ENV), array_keys($_SERVER), array_keys((array) getenv())));
        $env = [];
        foreach ($names as $n) {
            $n = (string) $n;
            $ok = in_array($n, $keep, true);
            foreach ($prefixes as $pre) {
                $ok = $ok || str_starts_with($n, $pre);
            }
            if (!$ok) {
                $env[$n] = false;
            }
        }

        return $env;
    }

    /** مجموع أحجام ملفات المجلد (مستوى واحد + .part) — لمراقبة المجلد المؤقت أثناء التحميل. */
    public function dirBytes(string $dir): int
    {
        $sum = 0;
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (is_file($f)) {
                $sum += (int) @filesize($f);
            }
        }

        return $sum;
    }

    /** فحص المحتوى الفعلي لناتج yt-dlp: الامتداد من قايمة السماح للنوع، والتوقيع/النوع الفعلي بيطابقه. */
    private function assertContent(string $file, string $kind): void
    {
        $ext = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));
        $allowed = self::ALLOWED_EXT[$kind] ?? null;
        $bad = $allowed !== null && !in_array($ext, $allowed, true);
        if (!$bad) {
            $mime = strtolower((string) (function_exists('mime_content_type') ? @mime_content_type($file) : ''));
            if (in_array($mime, self::REJECT_MIME, true)) {
                $bad = true;
            } elseif ($kind === 'video' && $mime !== '' && !preg_match('#^(video/|audio/|application/(ogg|x-matroska|octet-stream))#', $mime)) {
                $bad = true;
            } elseif ($kind === 'audio' && $mime !== '' && !preg_match('#^(audio/|video/|application/(ogg|octet-stream))#', $mime)) {
                $bad = true; // m4a / opus ساعات بيتعرّفوا video/* أو ogg
            } elseif ($kind === 'image' && $mime !== '' && !str_starts_with($mime, 'image/')) {
                $bad = true;
            } elseif (!self::signatureOk($file, $ext)) {
                $bad = true;
            }
        }
        if ($bad) {
            @unlink($file);
            throw new UIPullException('الملف الناتج ليس من النوع المتوقع، لذا أُلغي التحميل.', 'blocked_type', 422);
        }
    }

    /** @return array{path:string,ext:string,mime:string,size:int} */
    private function finish(string $file, int $max): array
    {
        $size = (int) filesize($file);
        if ($size <= 0) {
            @unlink($file);
            throw new UIPullException('الملف الذي تم تنزيله فارغ.', 'download_failed', 502);
        }
        if ($size > $max) {
            @unlink($file);
            throw new UIPullException('حجم الملف أكبر من الحد المسموح (' . (int) ceil($max / 1048576) . ' ميجا). اختار جودة أقل.', 'too_large', 422);
        }
        $ext = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));

        return ['path' => $file, 'ext' => $ext, 'mime' => self::MIME[$ext] ?? 'application/octet-stream', 'size' => $size];
    }
}
