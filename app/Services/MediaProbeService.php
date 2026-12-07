<?php

namespace App\Services;

use App\Support\Cmd;
use Illuminate\Support\Facades\Log;

/**
 * نسخة طبق الأصل من app/Services/MediaProbeService.php القديمة — نفس
 * الـ fail-open pattern بتاع FileUploadService::scanForMalware(): لو
 * ffmpeg/ffprobe مش متثبتين على السيرفر، الفيديو لسه بيترفع عادي، بس
 * thumbnail/duration بيفضلوا null (بالظبط سلوك القديم) — أداة CLI
 * اختيارية ناقصة عمرها ما توقف رفع ملف. الفرق الوحيد عن القديمة:
 * base_path('public/'...) بقت public_path(...) (زي FileUploadService).
 */
class MediaProbeService
{
    /** true بس لو ffprobe و ffmpeg الاتنين موجودين على السيرفر ده. */
    public function available(): bool
    {
        return $this->commandExists($this->ffprobeBinary()) && $this->commandExists($this->ffmpegBinary());
    }

    /** المدة بالثانية الكاملة لفيديو مرفوع، أو null لو ffprobe مش متاح أو الملف مش وسائط مقروءة. عمرها ما بترمي — المدة metadata، مش بوابة رفع. */
    public function duration(string $absolutePath): ?int
    {
        if (!is_file($absolutePath) || !$this->commandExists($this->ffprobeBinary())) {
            return null;
        }

        $res = Cmd::run(
            [$this->ffprobeBinary(), '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $absolutePath],
            max(1, $this->timeout()),
            true
        );
        $output = $res['lines'];
        $exitCode = $res['code'];
        $raw = trim(implode('', $output));

        if ($exitCode !== 0 || $raw === '' || !is_numeric($raw)) {
            Log::warning('ffprobe could not read duration for attachment', [
                'file' => basename($absolutePath), 'exit_code' => $exitCode, 'output' => implode(' | ', $output),
            ]);
            return null;
        }

        $seconds = (float) $raw;
        return $seconds > 0 ? (int) round($seconds) : null;
    }

    /**
     * تسجيلات الصوت من MediaRecorder (webm/ogg) بتتخزن من غير مدة ولا فهرس seek: ffprobe بيرجّع N/A والمتصفح عند المستلم
     * بيضطر ينزّل الملف كله ويعمل seek وهمي عشان يعرف طوله، فالتشغيل بيتقطع/بيتنطط. هنا بنعيد تغليف الصوت بدون أي
     * إعادة ترميز (-c:a copy، ثواني وبدون فقد جودة) فيطلع الملف بمدة وفهرس صحيحين، وبنرجّع المدة بالثواني.
     * Fail-open: لو ffmpeg مش موجود أو فشل، الملف الأصلي بيفضل زي ما هو وبنرجّع null.
     */
    public function normalizeAudio(string $absolutePath): ?int
    {
        if (!is_file($absolutePath) || !$this->available()) {
            return null;
        }
        $ext = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
        $format = ['webm' => 'webm', 'weba' => 'webm', 'ogg' => 'ogg', 'opus' => 'ogg'][$ext] ?? null;
        if ($format === null) {
            return $this->duration($absolutePath);
        }

        $tmp = $absolutePath . '.fix.' . $ext;
        $res = Cmd::run(
            [$this->ffmpegBinary(), '-v', 'error', '-y', '-i', $absolutePath, '-vn', '-c:a', 'copy', '-f', $format, $tmp],
            max(1, $this->timeout()),
            true
        );
        $output = $res['lines'];
        $exitCode = $res['code'];

        if ($exitCode === 0 && is_file($tmp) && filesize($tmp) > 0 && $this->duration($tmp) !== null) {
            @rename($tmp, $absolutePath);
            clearstatcache(true, $absolutePath);
        } else {
            \App\Support\SafePath::delete($tmp);
            Log::warning('ffmpeg audio remux failed for attachment', ['file' => basename($absolutePath), 'output' => implode(' | ', $output)]);
        }

        return $this->duration($absolutePath);
    }

    /**
     * بيسحب فريم JPEG واحد من فيديو عشان يستخدم كصورة مصغّرة له في
     * المعرض. بيرجع مسار الصورة نسبي لـ public/ (نفس اتفاق
     * FileUploadService::store()'s stored_path)، أو null على أي فشل.
     */
    public function videoThumbnail(string $absoluteVideoPath, string $relativeDir): ?string
    {
        if (!is_file($absoluteVideoPath) || !$this->commandExists($this->ffmpegBinary())) {
            return null;
        }

        $targetDir = FileUploadService::diskDir(trim($relativeDir, '/') . '/thumbnails');
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            Log::warning('Could not prepare video thumbnail directory', ['dir' => $targetDir]);
            return null;
        }

        $thumbName = bin2hex(random_bytes(16)) . '.jpg';
        $targetPath = $targetDir . '/' . $thumbName;

        // بيجرب ثانية 0.5 الأول (بتتخطى فريم افتتاحي أسود في أغلب المقاطع)؛
        // مقاطع قصيرة جدًا ممكن الـ seek ده يفشل معاها، فبيرجع لأول فريم
        // قبل ما يستسلم.
        foreach (['00:00:00.5', '00:00:00.0'] as $seekTo) {
            if ($this->extractFrame($absoluteVideoPath, $targetPath, $seekTo)) {
                $rel = trim($relativeDir, '/') . '/thumbnails/' . $thumbName;
                \App\Support\UploadMirror::push($rel, $targetPath); // الصورة المصغّرة تتنسخ على S3 كمان
                return $rel;
            }
        }

        Log::warning('ffmpeg could not generate a video thumbnail', ['file' => basename($absoluteVideoPath)]);
        return null;
    }

    /**
     * كل صيغ الفيديو المقبولة للرفع — قديمة وحديثة (بتتحوّل لـ mp4/H.264 على السيرفر بعد الرفع).
     * مقصود إن "ts" مش هنا: امتداد TypeScript عندنا كود؛ فيديو MPEG-TS بييجي بـ mts / m2ts / m2t / trp.
     */
    public const VIDEO_EXTENSIONS = [
        // حديثة / شائعة
        'mp4', 'm4v', 'mov', 'qt', 'webm', 'mkv', 'mk3d', 'ivf',
        // موبايل / كاميرات
        '3gp', '3gpp', '3g2', 'mts', 'm2ts', 'm2t', 'mod', 'tod', 'mxf', 'dv', 'dif',
        // ويندوز / فلاش / ريل
        'avi', 'divx', 'xvid', 'wmv', 'asf', 'wm', 'wtv', 'flv', 'f4v', 'rm', 'rmvb', 'amv',
        // MPEG / DVD / أوجّ
        'mpg', 'mpeg', 'mpe', 'm1v', 'm2v', 'mp2v', 'vob', 'ogv', 'ogm', 'nsv', 'trp',
    ];

    public static function isVideoExtension(?string $ext): bool
    {
        return in_array(strtolower(trim((string) $ext)), self::VIDEO_EXTENSIONS, true);
    }

    /** بروفايلات H.264 اللي كل المتصفحات (Chrome / Safari / Firefox / Edge + أندرويد و iOS) بتشغّلها من mp4. */
    private const SAFE_PROFILES = ['baseline', 'constrained baseline', 'main', 'high', 'extended', ''];

    /**
     * يخلّي أي فيديو مرفوع قابل للتشغيل في كل المتصفحات: mp4 (H.264 + AAC) و yuv420p و faststart.
     *  - لو الترميز أصلاً مناسب (H.264 8-bit 4:2:0 بروفايل عادي، صوت AAC-LC ستيريو أو MP3): remux بدون إعادة ترميز
     *    (سريع، من غير فقد جودة) عشان الحاوية/الـ moov تبقى سليمة والملف يبدأ فورًا.
     *  - غير كده بيحوّل: HEVC / VP8 / VP9 / AV1 / MPEG-1/2/4 / DivX / Xvid / WMV / RealVideo / MJPEG / ProRes / DV / H.264 10-bit أو 4:2:2،
     *    HDR (tone-mapping لـ SDR لو zscale متاح)، interlaced (deinterlace)، صوت AC3 / EAC3 / DTS / Opus / Vorbis / FLAC / PCM / WMA / 5.1 ...
     *  - أبعاد فردية بتتظبط (H.264 محتاج زوجي)، وأكبر من 4K بينزل لـ 3840 عرض، وتوقيتات الملفات القديمة (avi/flv/mpg) بتتظبط.
     * Fail-open: لو ffmpeg مش موجود أو فشل أي شيء، الملف الأصلي بيفضل زي ما هو والدالة بترجع null.
     *
     * @param  string $storedPath مسار نسبي (نفس stored_path)
     * @return array{stored_path:string,extension:string,mime_type:string,size_bytes:int}|null  null = ماتغيّرش حاجة
     */
    public function makeWebPlayable(string $storedPath): ?array
    {
        if (!config('messaging.media_probe.transcode_enabled', true)) {
            return null;
        }
        $abs = FileUploadService::absolutePath($storedPath);
        if (!is_file($abs) || !$this->available()) {
            return null;
        }

        $info = $this->probeStreams($abs);
        if ($info === null || $info['video'] === null) {
            return null; // مش فيديو (أو ffprobe مش قادر يقراه)
        }
        $plan = $this->plan($info);

        $dir = dirname($storedPath);
        $targetRel = ($dir === '.' ? '' : $dir . '/') . bin2hex(random_bytes(16)) . '.mp4';
        $target = FileUploadService::diskDir($dir) . '/' . basename($targetRel); // diskDir: من غير ما نحاول نستعيد ملف لسه مش موجود من S3

        @set_time_limit(0);
        $timeout = max(60, (int) config('messaging.media_probe.transcode_timeout', 1800));

        // المحاولات بالترتيب: (1) ننسخ اللي مناسب ونحوّل الباقي فقط  (2) تحويل كامل بتسامح مع أخطاء الملف
        // (3) آخر حل: فيديو من غير صوت لو الصوت نفسه تالف (أحسن من "الفيديو مش بيشتغل").
        $attempts = [
            ['copyV' => $plan['copy_video'], 'copyA' => $plan['copy_audio'], 'tonemap' => $plan['hdr'], 'tolerant' => false, 'audio' => true],
            ['copyV' => false, 'copyA' => false, 'tonemap' => false, 'tolerant' => true, 'audio' => true],
            ['copyV' => false, 'copyA' => false, 'tonemap' => false, 'tolerant' => true, 'audio' => false],
        ];

        $done = false;
        foreach ($attempts as $i => $a) {
            if ($i === 2 && $info['audio'] === null) {
                break; // مفيش صوت أصلاً — المحاولة الأخيرة نفس اللي قبلها
            }
            \App\Support\SafePath::delete($target);
            $res = Cmd::run($this->buildArgv($abs, $target, $info, $plan, $a), $timeout, true);
            if ($res['code'] === 0 && is_file($target) && filesize($target) > 0) {
                $check = $this->probeStreams($target);
                if ($check !== null && $check['video'] !== null && $check['video']['codec'] === 'h264') {
                    $done = true;
                    break;
                }
            }
            Log::warning('ffmpeg video normalize attempt failed', [
                'file' => basename($abs), 'attempt' => $i + 1, 'copy_video' => $a['copyV'], 'copy_audio' => $a['copyA'],
                'src_video' => $info['video']['codec'] ?? null, 'src_audio' => $info['audio']['codec'] ?? null,
                'timeout' => $res['timeout'], 'output' => mb_substr(implode(' | ', $res['lines']), -600),
            ]);
            if ($res['timeout']) {
                break; // مش هنعيد محاولة هتاخد نفس الوقت تاني
            }
        }

        if (!$done) {
            \App\Support\SafePath::delete($target);
            return null;
        }

        clearstatcache(true, $target);
        $size = (int) (@filesize($target) ?: 0);

        // النسخة الجديدة تتحفظ على S3 والأصلية تتشال (محلي + S3).
        \App\Support\UploadMirror::push($targetRel, $target);
        \App\Support\SafePath::delete($abs);
        \App\Support\UploadMirror::forget($storedPath);

        return [
            'stored_path' => $targetRel,
            'extension'   => 'mp4',
            'mime_type'   => 'video/mp4',
            'size_bytes'  => $size,
        ];
    }

    /**
     * قرار النسخ/التحويل لكل ستريم.
     *
     * @return array{copy_video:bool,copy_audio:bool,hdr:bool,interlaced:bool}
     */
    private function plan(array $info): array
    {
        $v = $info['video'];
        $a = $info['audio'];

        $hdr = in_array($v['color_transfer'], ['smpte2084', 'arib-std-b67'], true);
        $interlaced = in_array($v['field_order'], ['tt', 'bb', 'tb', 'bt'], true);
        $evenSize = $v['width'] > 0 && $v['height'] > 0 && $v['width'] % 2 === 0 && $v['height'] % 2 === 0;

        $copyVideo = $v['codec'] === 'h264'
            && in_array($v['pix_fmt'], ['yuv420p', 'yuvj420p', ''], true)
            && in_array($v['profile'], self::SAFE_PROFILES, true)
            && ($v['level'] <= 0 || $v['level'] <= 52)
            && !$interlaced && !$hdr && $evenSize
            && $v['width'] <= 4096 && $v['height'] <= 4096;

        $copyAudio = $a === null
            || ($a['codec'] === 'aac' && $a['channels'] <= 2 && in_array($a['profile'], ['lc', ''], true))
            || ($a['codec'] === 'mp3' && $a['channels'] <= 2);

        return ['copy_video' => $copyVideo, 'copy_audio' => $copyAudio, 'hdr' => $hdr, 'interlaced' => $interlaced];
    }

    /** @return list<string> */
    private function buildArgv(string $abs, string $target, array $info, array $plan, array $a): array
    {
        $argv = [$this->ffmpegBinary(), '-nostdin', '-v', 'error', '-y'];
        // ملفات avi / mpg / flv / rm القديمة غالبًا توقيتاتها ناقصة أو مكسورة
        array_push($argv, '-fflags', '+genpts+discardcorrupt');
        if ($a['tolerant']) {
            array_push($argv, '-err_detect', 'ignore_err');
        }
        $withAudio = $a['audio'] && $info['audio'] !== null;
        array_push($argv, '-i', $abs, '-map', '0:v:0', '-sn', '-dn', '-map_chapters', '-1', '-map_metadata', '0');
        if ($withAudio) {
            array_push($argv, '-map', '0:a:0?');
        } else {
            $argv[] = '-an';
        }

        if ($a['copyV']) {
            array_push($argv, '-c:v', 'copy');
        } else {
            $filters = [];
            if ($plan['interlaced']) {
                $filters[] = 'yadif=mode=0:parity=-1:deint=0';
            }
            if ($a['tonemap']) {
                // HDR (PQ / HLG) → SDR BT.709 عشان الألوان ماتبقاش باهتة (لو zscale مش متاح المحاولة بتفشل وبتكمل اللي بعدها)
                $filters[] = 'zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=bt709,tonemap=tonemap=hable:desat=0,zscale=t=bt709:m=bt709:r=tv';
            }
            // أبعاد زوجية (إجباري لـ H.264 yuv420p) + سقف 3840 عرض
            $filters[] = "scale='trunc(min(3840,iw)/2)*2':-2";
            $filters[] = 'format=yuv420p';
            array_push(
                $argv,
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23', '-profile:v', 'high',
                '-pix_fmt', 'yuv420p', '-vf', implode(',', $filters)
            );
            if ($a['tonemap']) {
                array_push($argv, '-colorspace', 'bt709', '-color_primaries', 'bt709', '-color_trc', 'bt709');
            }
        }

        if ($withAudio) {
            if ($a['copyA']) {
                array_push($argv, '-c:a', 'copy');
            } else {
                array_push($argv, '-c:a', 'aac', '-b:a', '160k', '-ac', '2', '-ar', '48000', '-af', 'aresample=async=1:first_pts=0');
            }
        }
        array_push($argv, '-movflags', '+faststart', '-max_muxing_queue_size', '4096', '-f', 'mp4', $target);

        return $argv;
    }

    /** يطبّق نتيجة makeWebPlayable على مصفوفة store() (المسار/الامتداد/النوع/الحجم/اسم الملف الأصلي). */
    public static function applyConversion(array $stored, array $conv): array
    {
        $stored['stored_path'] = $conv['stored_path'];
        $stored['extension'] = $conv['extension'];
        $stored['mime_type'] = $conv['mime_type'];
        $stored['size_bytes'] = $conv['size_bytes'];
        if (!empty($stored['original_name'])) {
            $base = preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', (string) $stored['original_name']);
            $stored['original_name'] = ($base !== '' ? $base : 'video') . '.mp4';
        }

        return $stored;
    }

    /**
     * اختصار: لو $stored فيديو بصيغة معروفة بيحوّله ويرجّع المصفوفة المحدّثة، غير كده بيرجّعها زي ما هي. عمره ما بيرمي.
     *
     * @param  array $stored ناتج FileUploadService::store()
     */
    public function normalizeStored(array $stored): array
    {
        try {
            if (!self::isVideoExtension($stored['extension'] ?? '')) {
                return $stored;
            }
            $conv = $this->makeWebPlayable((string) $stored['stored_path']);

            return $conv ? self::applyConversion($stored, $conv) : $stored;
        } catch (\Throwable $e) {
            Log::warning('Video normalize failed', ['error' => $e->getMessage()]);

            return $stored;
        }
    }

    /**
     * true لو الملف فيه صوت ومفيهوش ستريم فيديو حقيقي (مثلًا تسجيلات واتساب الصوتية امتدادها .mp4 / .m4a / .3gp).
     * بنستخدمه عشان الملف يتصنّف "صوت" فيتشغّل في مشغّل الصوت (بالسرعات) بدل مشغّل الفيديو. Fail-safe: أي شك → false.
     */
    public function isAudioOnly(string $absolutePath): bool
    {
        if (!is_file($absolutePath) || !$this->commandExists($this->ffprobeBinary())) {
            return false;
        }
        $info = $this->probeStreams($absolutePath);

        return $info !== null && $info['video'] === null && $info['audio'] !== null;
    }

    /**
     * @return array{video:?array{codec:string,profile:string,pix_fmt:string,level:int,width:int,height:int,field_order:string,color_transfer:string},audio:?array{codec:string,profile:string,channels:int}}|null
     */
    private function probeStreams(string $abs): ?array
    {
        $res = Cmd::run(
            [$this->ffprobeBinary(), '-v', 'error', '-print_format', 'json', '-show_streams', $abs],
            max(15, $this->timeout())
        );
        if ($res['code'] !== 0) {
            return null;
        }
        $json = json_decode($res['out'], true);
        if (!is_array($json)) {
            return null;
        }
        $video = null;
        $audio = null;
        foreach ((array) ($json['streams'] ?? []) as $st) {
            $type = (string) ($st['codec_type'] ?? '');
            if ($type === 'video' && $video === null) {
                if (!empty($st['disposition']['attached_pic'])) {
                    continue; // غلاف صوت مش فيديو حقيقي
                }
                $video = [
                    'codec'          => strtolower((string) ($st['codec_name'] ?? '')),
                    'profile'        => strtolower((string) ($st['profile'] ?? '')),
                    'pix_fmt'        => strtolower((string) ($st['pix_fmt'] ?? '')),
                    'level'          => (int) ($st['level'] ?? 0),
                    'width'          => (int) ($st['width'] ?? 0),
                    'height'         => (int) ($st['height'] ?? 0),
                    'field_order'    => strtolower((string) ($st['field_order'] ?? '')),
                    'color_transfer' => strtolower((string) ($st['color_transfer'] ?? '')),
                ];
            } elseif ($type === 'audio' && $audio === null) {
                $audio = [
                    'codec'    => strtolower((string) ($st['codec_name'] ?? '')),
                    'profile'  => strtolower((string) ($st['profile'] ?? '')),
                    'channels' => (int) ($st['channels'] ?? 2),
                ];
            }
        }

        return ['video' => $video, 'audio' => $audio];
    }

    private function extractFrame(string $absoluteVideoPath, string $targetPath, string $seekTo): bool
    {
        \App\Support\SafePath::delete($targetPath);

        $maxWidth = $this->thumbnailMaxWidth();
        $res = Cmd::run(
            [$this->ffmpegBinary(), '-y', '-ss', $seekTo, '-i', $absoluteVideoPath, '-frames:v', '1', '-vf', "scale='min({$maxWidth},iw)':-2", '-q:v', '4', $targetPath],
            max(1, $this->timeout()),
            true
        );
        $exitCode = $res['code'];

        if ($exitCode !== 0 || !is_file($targetPath) || filesize($targetPath) === 0) {
            \App\Support\SafePath::delete($targetPath);
            return false;
        }

        return true;
    }

    private function commandExists(string $binary): bool
    {
        return Cmd::exists($binary);
    }

    private function ffmpegBinary(): string
    {
        return (string) config('messaging.media_probe.ffmpeg_binary', 'ffmpeg');
    }

    private function ffprobeBinary(): string
    {
        return (string) config('messaging.media_probe.ffprobe_binary', 'ffprobe');
    }

    private function timeout(): int
    {
        return (int) config('messaging.media_probe.timeout', 15);
    }

    private function thumbnailMaxWidth(): int
    {
        return (int) config('messaging.media_probe.thumbnail_max_width', 480);
    }
}
