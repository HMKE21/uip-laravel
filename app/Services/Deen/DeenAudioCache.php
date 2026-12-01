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

        return is_file($p) && filesize($p) > 0 ? $p : null;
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
     * يمسح الأقدم استخدامًا (آخر تعديل/استخدام) لحد ما الحجم الكلي ينزل تحت $maxMb. بيرجّع عدد الملفات اللي اتمسحت.
     */
    public function prune(int $maxMb): int
    {
        if ($maxMb <= 0) {
            return 0;
        }
        $limit = $maxMb * 1024 * 1024;
        $list = [];
        $total = 0;
        foreach (glob($this->store->root() . '/audio-cache/*/*.mp3') ?: [] as $f) {
            $size = (int) @filesize($f);
            $list[] = [$f, (int) @filemtime($f), $size];
            $total += $size;
        }
        if ($total <= $limit) {
            return 0;
        }
        usort($list, fn ($a, $b) => $a[1] <=> $b[1]);
        $deleted = 0;
        foreach ($list as [$f, , $size]) {
            if ($total <= $limit) {
                break;
            }
            if (@unlink($f)) {
                $total -= $size;
                $deleted++;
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
