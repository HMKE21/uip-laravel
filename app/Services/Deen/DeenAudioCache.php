<?php

namespace App\Services\Deen;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * قسم الدين — بند 2: كاش ملفات التلاوة على الديسك (storage/app/deen/audio-cache/<reciter>/<SSS><AAA>.mp3).
 * الملف بيتجاب مرة من المصدر الأصلي (config/deen_audio.php → upstream) ويتخزّن، وبعدها بيتقدّم لكل المستخدمين من عندنا.
 * المضيف ثابت من الإعدادات ورقم السورة/الآية والمجلد متحقق منهم، فمفيش مدخل من المستخدم بيدخل في الرابط (لا SSRF).
 */
class DeenAudioCache
{
    /** عدد آيات كل سورة (رواية حفص) — ثابت معروف؛ بيتحقق منه رقم الآية قبل أي طلب خارجي. */
    public const AYAH_COUNTS = [
        7, 286, 200, 176, 120, 165, 206, 75, 129, 109, 123, 111, 43, 52, 99, 128, 111, 110, 98, 135, 112, 78, 118, 64, 77, 227, 93, 88, 69, 60,
        34, 30, 73, 54, 45, 83, 182, 88, 75, 85, 54, 53, 89, 59, 37, 35, 38, 29, 18, 45, 60, 49, 62, 55, 78, 96, 29, 22, 24, 13, 14, 11,
        11, 18, 12, 12, 30, 52, 52, 44, 28, 28, 20, 56, 40, 31, 50, 40, 46, 42, 29, 19, 36, 25, 22, 17, 19, 26, 30, 20, 15, 21, 11, 8,
        8, 19, 5, 8, 8, 11, 11, 8, 3, 9, 5, 4, 7, 3, 6, 3, 5, 4, 5, 6,
    ];

    public function __construct(private DeenStore $store)
    {
    }

    public static function ayahCount(int $surah): ?int
    {
        return self::AYAH_COUNTS[$surah - 1] ?? null;
    }

    public static function fileName(int $surah, int $ayah): string
    {
        return sprintf('%03d%03d.mp3', $surah, $ayah);
    }

    public function dir(string $reciterId): string
    {
        return $this->store->root() . '/audio-cache/' . $reciterId;
    }

    /** مسار الملف المخزّن لو موجود، وإلا null. */
    public function cached(string $reciterId, int $surah, int $ayah): ?string
    {
        $p = $this->dir($reciterId) . '/' . self::fileName($surah, $ayah);
        if (!is_file($p) || filesize($p) <= 0) {
            return null;
        }
        // "آخر استخدام" = آخر تعديل للملف: بنحدّثه لو عدّى عليه أكتر من نص يوم، فالتنضيف بيمسح اللي محدّش سمعه من فترة مش اللي اتحمّل بدري.
        // نص يوم بالظبط عشان كاش مدة السورة (مفتاحه فيه mtime) مايتحسبش تاني إلا مرة في اليوم.
        $mt = (int) @filemtime($p);
        if ($mt > 0 && time() - $mt > self::TOUCH_AFTER) {
            @touch($p);
        }

        return $p;
    }

    private const TOUCH_AFTER = 12 * 3600;
    private const AUTO_PRUNE_EVERY = 600;   // ثواني بين فحوصات التنضيف التلقائي

    /**
     * تنضيف تلقائي مخنوق (مرة كل ١٠ دقايق على الأكتر لكل السيرفرات اللي بتشارك الكاش): بيتنده بعد أي كتابة جديدة في الكاش.
     * السقف من deen_audio.cache_max_mb ومدة الصلاحية من deen_audio.cache_ttl_days. أي فشل هنا مبيكسرش التشغيل.
     */
    public function autoPrune(): int
    {
        if (!(bool) config('deen_audio.auto_prune', true)) {
            return 0;
        }
        try {
            if (!Cache::add('deen_audio_autoprune', 1, self::AUTO_PRUNE_EVERY)) {
                return 0;
            }

            return $this->prune((int) config('deen_audio.cache_max_mb', 0));
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public function upstreamUrl(string $folder, int $surah, int $ayah): string
    {
        return str_replace(['{folder}', '{s}', '{a}'], [$folder, sprintf('%03d', $surah), sprintf('%03d', $ayah)], (string) config('deen_audio.upstream'));
    }

    /**
     * يرجّع مسار الملف (من الكاش أو بعد تحميله). null = فشل؛ $status بيتملّا بسبب الفشل (404 لو المصدر مالوش الملف، 502 غير كده).
     */
    public function ensure(string $reciterId, string $folder, int $surah, int $ayah, ?int &$status = null): ?string
    {
        $hit = $this->cached($reciterId, $surah, $ayah);
        if ($hit !== null) {
            return $hit;
        }
        if (self::ayahCount($surah) === null || $ayah < 1 || $ayah > self::ayahCount($surah)
            || !DeenDomains::validCode($reciterId) || !preg_match('/^[A-Za-z0-9._-]{3,80}$/', $folder) || str_contains($folder, '..')) {
            $status = 404;

            return null;
        }
        $dest = $this->dir($reciterId) . '/' . self::fileName($surah, $ayah);
        File::ensureDirectoryExists(dirname($dest));
        $lock = @fopen($dest . '.lock', 'c');
        if ($lock) {
            @flock($lock, LOCK_EX);
        }
        try {
            if (is_file($dest) && filesize($dest) > 0) {
                return $dest; // شغّال تاني جابه وإحنا مستنيين القفل
            }
            $res = Http::timeout(max(5, (int) config('deen_audio.http_timeout', 25)))
                ->withHeaders(['User-Agent' => 'UIPE-Deen'])
                ->get($this->upstreamUrl($folder, $surah, $ayah));
            if (!$res->successful()) {
                $status = $res->status() === 404 ? 404 : 502;

                return null;
            }
            $body = (string) $res->body();
            $max = (int) config('deen_audio.max_bytes', 8 * 1024 * 1024);
            if (strlen($body) < 1024 || strlen($body) > $max || !self::looksLikeMp3($body)) {
                $status = 502;

                return null;
            }
            $tmp = $dest . '.tmp' . getmypid();
            File::put($tmp, $body);
            rename($tmp, $dest);
            $this->autoPrune();

            return $dest;
        } catch (\Throwable $e) {
            $status = 502;

            return null;
        } finally {
            if ($lock) {
                @flock($lock, LOCK_UN);
                fclose($lock);
                @unlink($dest . '.lock');
            }
        }
    }

    /**
     * حجم ملف كل آية في السورة بالبايت (عشان شريط التقديم يعرف مدة السورة كلها من غير ما يحمّل الملفات).
     * الحجم من الكاش على الديسك لو الملف موجود، وإلا من HEAD على المصدر (بالتوازي) ويتحفظ في كاش لارافل.
     * ميزانية وقت قصيرة: اللي ما لحقش يرجع null ويتكمّل في الطلب الجاي.
     *
     * @return array<int,int|null> [رقم الآية => الحجم]
     */
    public function sizes(string $reciterId, string $folder, int $surah, float $budgetSeconds = 18.0): array
    {
        $n = (int) self::ayahCount($surah);
        $out = [];
        $missing = [];
        for ($a = 1; $a <= $n; $a++) {
            $hit = $this->cached($reciterId, $surah, $a);
            if ($hit !== null) {
                $out[$a] = (int) filesize($hit);
                continue;
            }
            $known = Cache::get($this->sizeKey($reciterId, $surah, $a));
            if (is_int($known) && $known > 0) {
                $out[$a] = $known;
                continue;
            }
            $out[$a] = null;
            $missing[] = $a;
        }
        if (!$missing || !preg_match('/^[A-Za-z0-9._-]{3,80}$/', $folder) || str_contains($folder, '..') || !DeenDomains::validCode($reciterId)) {
            return $out;
        }
        $started = microtime(true);
        foreach (array_chunk($missing, 20) as $chunk) {
            if (microtime(true) - $started > $budgetSeconds) {
                break;
            }
            try {
                $responses = Http::pool(function ($pool) use ($chunk, $folder, $surah) {
                    $reqs = [];
                    foreach ($chunk as $a) {
                        $reqs[] = $pool->as((string) $a)->timeout(8)->withHeaders(['User-Agent' => 'UIPE-Deen'])->head($this->upstreamUrl($folder, $surah, $a));
                    }

                    return $reqs;
                });
            } catch (\Throwable $e) {
                break;
            }
            foreach ($chunk as $a) {
                $r = $responses[(string) $a] ?? null;
                if (!is_object($r) || !method_exists($r, 'successful') || !$r->successful()) {
                    continue;
                }
                $len = (int) $r->header('Content-Length');
                if ($len >= 1024 && $len <= (int) config('deen_audio.max_bytes', 8 * 1024 * 1024)) {
                    $out[$a] = $len;
                    Cache::put($this->sizeKey($reciterId, $surah, $a), $len, now()->addDays(90));
                }
            }
        }

        return $out;
    }

    private function sizeKey(string $reciterId, int $surah, int $ayah): string
    {
        return 'deen_audio_size:' . $reciterId . ':' . $surah . ':' . $ayah;
    }

    // ------------------------------------------------------------------------------------------------------------
    // السورة كملف واحد متصل: ملفات الآيات بتتجمّع عند التقديم (من غير نسخة تانية على الديسك) فالمتصفح يشغّل السورة كلها
    // كأنها ملف واحد — من غير وقفة بين الآيات، وتقديم/تأخير سلس لأي نقطة (Range).
    // ------------------------------------------------------------------------------------------------------------

    private const MP3_BITRATES_V1 = [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320];
    private const MP3_BITRATES_V2 = [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];

    /** هيدر إطار MPEG Layer III → [طول الإطار بالبايت، المعدل بالبت/ث] أو null. */
    private static function mp3Frame(string $h): ?array
    {
        if (strlen($h) < 4) {
            return null;
        }
        $b1 = ord($h[1]);
        $b2 = ord($h[2]);
        if (ord($h[0]) !== 0xFF || ($b1 & 0xE0) !== 0xE0) {
            return null;
        }
        $ver = ($b1 >> 3) & 3;      // 3 = MPEG1، 2 = MPEG2، 0 = MPEG2.5
        $layer = ($b1 >> 1) & 3;    // 1 = Layer III
        $bi = ($b2 >> 4) & 15;
        $si = ($b2 >> 2) & 3;
        if ($ver === 1 || $layer !== 1 || $bi === 0 || $bi === 15 || $si === 3) {
            return null;
        }
        $v1 = $ver === 3;
        $kbps = ($v1 ? self::MP3_BITRATES_V1 : self::MP3_BITRATES_V2)[$bi];
        $rates = $v1 ? [44100, 48000, 32000] : ($ver === 2 ? [22050, 24000, 16000] : [11025, 12000, 8000]);
        $sr = $rates[$si];
        $pad = ($b2 >> 1) & 1;
        $len = (int) floor(($v1 ? 144 : 72) * $kbps * 1000 / $sr) + $pad;

        return $len > 4 ? [$len, $kbps * 1000] : null;
    }

    /**
     * الجزء الصوتي الصافي من ملف mp3: [بداية، طول، معدل البت]. بيشيل وسم ID3 من الأول وإطار Xing/Info (لو فيه) ووسم ID3v1 من الآخر،
     * عشان لما الملفات تتلصق ورا بعض المتصفح يشوفها ملف واحد ثابت المعدل ويحسب المدة والتقديم صح. null لو مش mp3 مفهوم.
     */
    public function mp3Span(string $path): ?array
    {
        $size = @filesize($path);
        if (!$size || $size < 1024) {
            return null;
        }
        $key = 'deen_audio_span:' . md5($path) . ':' . $size . ':' . (int) @filemtime($path);
        $hit = Cache::get($key);
        if (is_array($hit) && count($hit) === 3) {
            return $hit;
        }
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return null;
        }
        try {
            $head = (string) fread($fh, 10);
            $start = 0;
            if (strlen($head) === 10 && str_starts_with($head, 'ID3')) {
                $sz = ((ord($head[6]) & 0x7F) << 21) | ((ord($head[7]) & 0x7F) << 14) | ((ord($head[8]) & 0x7F) << 7) | (ord($head[9]) & 0x7F);
                $start = 10 + $sz + ((ord($head[5]) & 0x10) ? 10 : 0);
            }
            if ($start >= $size) {
                return null;
            }
            fseek($fh, $start);
            $buf = (string) fread($fh, 16384);
            $frame = null;
            $at = 0;
            for ($i = 0, $n = strlen($buf) - 4; $i < $n; $i++) {
                if ($buf[$i] !== "\xFF") {
                    continue;
                }
                $f = self::mp3Frame(substr($buf, $i, 4));
                if (!$f) {
                    continue;
                }
                $nx = $i + $f[0];
                // إطار حقيقي = بعده إطار تاني سليم (أو آخر الملف)
                if ($nx + 4 <= strlen($buf) && !self::mp3Frame(substr($buf, $nx, 4))) {
                    continue;
                }
                $frame = $f;
                $at = $i;
                break;
            }
            if (!$frame) {
                return null;
            }
            $start += $at;
            $bitrate = $frame[1];
            // إطار معلومات (Xing / Info / VBRI): مش صوت
            $first = substr($buf, $at, min($frame[0], 200));
            if (str_contains(substr($first, 4, 60), 'Xing') || str_contains(substr($first, 4, 60), 'Info') || substr($first, 36, 4) === 'VBRI') {
                $start += $frame[0];
            }
            $end = $size;
            fseek($fh, $size - 128);
            if ((string) fread($fh, 3) === 'TAG') {
                $end = $size - 128;
            }
            $len = $end - $start;
            if ($len < 512) {
                return null;
            }
            $out = [$start, $len, $bitrate];
            Cache::put($key, $out, now()->addDays(60));

            return $out;
        } catch (\Throwable $e) {
            return null;
        } finally {
            fclose($fh);
        }
    }

    /**
     * ترتيب ملفات السورة كلها كملف واحد. null لو أي آية مش متخزّنة لسه.
     *
     * @return array{segments: array<int,array{0:string,1:int,2:int,3:int}>, total:int, starts: array<int,float>, durations: array<int,float>, seconds: float}|null
     */
    public function surahLayout(string $reciterId, int $surah): ?array
    {
        $n = self::ayahCount($surah);
        if ($n === null) {
            return null;
        }
        $segments = [];
        $starts = [];
        $durs = [];
        $offset = 0;
        $t = 0.0;
        for ($a = 1; $a <= $n; $a++) {
            $p = $this->cached($reciterId, $surah, $a);
            $m = $p !== null ? $this->mp3Span($p) : null;
            if ($m === null) {
                return null;
            }
            [$st, $len, $bps] = $m;
            $segments[] = [$p, $st, $len, $offset];
            $offset += $len;
            $d = ($len * 8) / max(8000, $bps);
            $starts[] = round($t, 3);
            $durs[] = round($d, 3);
            $t += $d;
        }

        return ['segments' => $segments, 'total' => $offset, 'starts' => $starts, 'durations' => $durs, 'seconds' => round($t, 3)];
    }

    /**
     * ينزّل ملفات الآيات الناقصة في السورة بالتوازي (ويحفظها في نفس الكاش). بيتشغّل بعد إرسال الرد، وقفل واحد لكل سورة.
     * true = السورة كلها بقت متخزّنة.
     */
    public function warmSurah(string $reciterId, string $folder, int $surah, float $budgetSeconds = 150.0): bool
    {
        $n = self::ayahCount($surah);
        if ($n === null || !DeenDomains::validCode($reciterId) || !preg_match('/^[A-Za-z0-9._-]{3,80}$/', $folder) || str_contains($folder, '..')) {
            return false;
        }
        $failKey = 'deen_audio_warm_fail:' . $reciterId . ':' . $surah;
        if (Cache::get($failKey)) {
            return false;
        }
        File::ensureDirectoryExists($this->dir($reciterId));
        $lock = @fopen($this->dir($reciterId) . '/warm-' . sprintf('%03d', $surah) . '.lock', 'c');
        if (!$lock || !@flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock) {
                fclose($lock);
            }

            return false; // واحد تاني بيجهّزها
        }
        @set_time_limit((int) $budgetSeconds + 30);
        @ignore_user_abort(true);
        $started = microtime(true);
        $max = (int) config('deen_audio.max_bytes', 8 * 1024 * 1024);
        $timeout = max(5, (int) config('deen_audio.http_timeout', 25));
        try {
            $missing = [];
            for ($a = 1; $a <= $n; $a++) {
                if ($this->cached($reciterId, $surah, $a) === null) {
                    $missing[] = $a;
                }
            }
            foreach (array_chunk($missing, 12) as $chunk) {
                if (microtime(true) - $started > $budgetSeconds) {
                    break;
                }
                $responses = Http::pool(function ($pool) use ($chunk, $folder, $surah, $timeout) {
                    $reqs = [];
                    foreach ($chunk as $a) {
                        $reqs[] = $pool->as((string) $a)->timeout($timeout)->withHeaders(['User-Agent' => 'UIPE-Deen'])->get($this->upstreamUrl($folder, $surah, $a));
                    }

                    return $reqs;
                });
                foreach ($chunk as $a) {
                    $r = $responses[(string) $a] ?? null;
                    if (!is_object($r) || !method_exists($r, 'successful') || !$r->successful()) {
                        if (is_object($r) && method_exists($r, 'status') && $r->status() === 404) {
                            Cache::put($failKey, 1, now()->addMinutes(30)); // المصدر مالوش الملف ده: ما نكرّرش المحاولة كل شوية
                        }
                        continue;
                    }
                    $body = (string) $r->body();
                    if (strlen($body) < 1024 || strlen($body) > $max || !self::looksLikeMp3($body)) {
                        continue;
                    }
                    $dest = $this->dir($reciterId) . '/' . self::fileName($surah, $a);
                    $tmp = $dest . '.tmp' . getmypid();
                    File::put($tmp, $body);
                    rename($tmp, $dest);
                }
            }
            for ($a = 1; $a <= $n; $a++) {
                if ($this->cached($reciterId, $surah, $a) === null) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($this->dir($reciterId) . '/warm-' . sprintf('%03d', $surah) . '.lock');
            $this->autoPrune();
        }
    }

    /** ملف mp3 فعلًا؟ (وسم ID3 أو بداية إطار MPEG). بيمنع تخزين صفحة خطأ HTML على إنها صوت. */
    public static function looksLikeMp3(string $b): bool
    {
        if (strlen($b) < 4) {
            return false;
        }

        return str_starts_with($b, 'ID3') || (ord($b[0]) === 0xFF && (ord($b[1]) & 0xE0) === 0xE0);
    }

    /** @return array{files:int,bytes:int} */
    public function stats(?string $reciterId = null): array
    {
        $files = 0;
        $bytes = 0;
        $root = $this->store->root() . '/audio-cache';
        $dirs = $reciterId !== null ? [$root . '/' . $reciterId] : (glob($root . '/*', GLOB_ONLYDIR) ?: []);
        foreach ($dirs as $d) {
            foreach (glob($d . '/*.mp3') ?: [] as $f) {
                $files++;
                $bytes += (int) @filesize($f);
            }
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /**
     * تنضيف الكاش: (١) أي ملف محدّش استخدمه من deen_audio.cache_ttl_days يوم بيتمسح، (٢) لو لسه الحجم فوق $maxMb بيمسح الأقدم استخدامًا
     * لحد ما ينزل تحت الرقم، (٣) بيشيل ملفات .tmp/.lock اليتيمة (أقدم من ساعة). بيرجّع عدد ملفات الصوت اللي اتمسحت.
     */
    public function prune(int $maxMb): int
    {
        $ttl = max(0, (int) config('deen_audio.cache_ttl_days', 0)) * 86400;
        if ($maxMb <= 0 && $ttl <= 0) {
            return 0;
        }
        $limit = max(0, $maxMb) * 1024 * 1024;
        $now = time();
        $list = [];
        $total = 0;
        $deleted = 0;
        foreach (glob($this->store->root() . '/audio-cache/*/*.mp3') ?: [] as $f) {
            $size = (int) @filesize($f);
            $mt = (int) @filemtime($f);
            if ($ttl > 0 && $mt > 0 && $now - $mt > $ttl && @unlink($f)) {
                $deleted++;
                continue;
            }
            $list[] = [$f, $mt, $size];
            $total += $size;
        }
        if ($limit > 0 && $total > $limit) {
            // لما نعدّي السقف بننزل لحد ٨٠٪ منه (مش السقف بالظبط) عشان الكاش ما يفضلش واقف على ١٠٠٪ وكل تحميل جديد يفعّل تنضيف تاني.
            $target = (int) floor($limit * 0.8);
            usort($list, fn ($a, $b) => $a[1] <=> $b[1]);
            foreach ($list as [$f, , $size]) {
                if ($total <= $target) {
                    break;
                }
                if (@unlink($f)) {
                    $total -= $size;
                    $deleted++;
                }
            }
        }
        foreach (glob($this->store->root() . '/audio-cache/*/*.{tmp*,lock}', GLOB_BRACE) ?: [] as $f) {
            if ($now - (int) @filemtime($f) > 3600) {
                @unlink($f);
            }
        }

        return $deleted;
    }

    /** يمسح كاش قارئ كامل (مثلًا بعد إيقافه نهائيًا). */
    public function purge(string $reciterId): void
    {
        if (DeenDomains::validCode($reciterId)) {
            File::deleteDirectory($this->dir($reciterId));
        }
    }
}
