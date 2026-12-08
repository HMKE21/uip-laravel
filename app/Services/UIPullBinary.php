<?php

namespace App\Services;

use App\Support\Cmd;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * مدير برنامج yt-dlp لـ UIPull: بيلاقيه، ينزّله لو مش موجود، ويحدّثه تلقائي (المواقع بتغيّر نفسها كتير فالنسخة القديمة بتبوظ).
 *
 * ترتيب البحث عن الـ binary:
 *   1) UIPULL_YTDLP_BIN (لو مضبوط وقابل للتنفيذ)
 *   2) النسخة اللي نزّلناها في UIPULL_BIN_DIR
 *   3) yt-dlp مركّب على السيستم (PATH)
 *   4) لو UIPULL_AUTO_INSTALL=true: نزّله من GitHub Releases
 *
 * التنزيل بيتحقق من SHA2-256SUMS اللي ناشرها yt-dlp نفسه؛ لو التحقق فشل أو الملف مش موجود = مفيش تثبيت (مفيش binary يتشغّل من غير فحص).
 * التحديث (update) بيشتغل على النسخة اللي إحنا نزّلناها بس؛ المركّبة يدويًا أو من apt مسؤولية صاحبها.
 */
class UIPullBinary
{
    private const REPO = 'yt-dlp/yt-dlp';

    /** مسار الـ binary الجاهز للتشغيل، أو null لو مش متاح ومش قادرين ننزّله. */
    public function path(bool $install = true): ?string
    {
        $configured = (string) config('uipull.ytdlp_bin', '');
        if ($configured !== '') {
            $p = Cmd::find($configured);
            if ($p !== null) {
                return $p;
            }
        }
        $own = $this->ownPath();
        if (is_file($own) && is_executable($own)) {
            return $own;
        }
        $sys = Cmd::find('yt-dlp');
        if ($sys !== null) {
            return $sys;
        }
        if ($install && config('uipull.auto_install')) {
            return $this->install() ? $own : null;
        }

        return null;
    }

    public function available(): bool
    {
        return $this->path(false) !== null;
    }

    /** نسخة yt-dlp الحالية (أو null). */
    public function version(): ?string
    {
        $bin = $this->path(false);
        if ($bin === null) {
            return null;
        }
        $r = Cmd::run([$bin, '--version'], 20);
        $v = trim($r['out']);

        return $r['code'] === 0 && $v !== '' ? $v : null;
    }

    /**
     * ينزّل آخر نسخة ويتحقق منها ويستبدل القديمة بشكل atomic.
     * بيرجّع true لو فيه binary سليم جاهز بعد العملية.
     */
    public function install(): bool
    {
        $dir = (string) config('uipull.bin_dir');
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            Log::warning('uipull: cannot create bin dir', ['dir' => $dir]);

            return false;
        }
        $lock = @fopen($dir . '/.install.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            // process تاني بينزّل دلوقتي — استنى شوية وشوف لو خلّص.
            if ($lock !== false) {
                flock($lock, LOCK_EX);
                flock($lock, LOCK_UN);
                fclose($lock);
            }

            return is_file($this->ownPath()) && is_executable($this->ownPath());
        }

        $tmp = $dir . '/yt-dlp.download.' . bin2hex(random_bytes(4));
        try {
            $asset = $this->assetName();
            $base  = 'https://github.com/' . self::REPO . '/releases/latest/download/';

            $sums = Http::timeout(30)->get($base . 'SHA2-256SUMS');
            if (!$sums->successful()) {
                Log::warning('uipull: SHA2-256SUMS unavailable', ['status' => $sums->status()]);

                return false;
            }
            $expected = null;
            foreach (preg_split('/\r\n|\r|\n/', (string) $sums->body()) ?: [] as $line) {
                if (preg_match('/^([a-f0-9]{64})\s+\*?(\S+)$/i', trim($line), $m) && $m[2] === $asset) {
                    $expected = strtolower($m[1]);
                    break;
                }
            }
            if ($expected === null) {
                Log::warning('uipull: no checksum for asset', ['asset' => $asset]);

                return false;
            }

            $res = Http::timeout(300)->withOptions(['sink' => $tmp])->get($base . $asset);
            $okHttp = $res->successful();
            $status = $res->status();
            // لازم نقفل الـ stream اللي كان بيكتب في الملف قبل ما نشغّله، وإلا لينكس يرفض التشغيل بـ "Text file busy" (ETXTBSY).
            unset($res);
            gc_collect_cycles();
            clearstatcache(true, $tmp);
            if (!$okHttp || !is_file($tmp) || !hash_equals($expected, (string) hash_file('sha256', $tmp))) {
                Log::warning('uipull: download or checksum failed', ['asset' => $asset, 'status' => $status]);
                @unlink($tmp);

                return false;
            }

            @chmod($tmp, 0755);
            // لو الملف لسه مفتوح للكتابة لحظيًا (Text file busy) نعيد المحاولة كذا مرة بفاصل نص ثانية.
            for ($i = 0; $i < 8; $i++) {
                $check = Cmd::run([$tmp, '--version'], 30);
                if ($check['code'] === 0 || !str_contains(strtolower($check['err']), 'text file busy')) {
                    break;
                }
                usleep(500000);
            }
            if ($check['code'] !== 0 || trim($check['out']) === '') {
                Log::warning('uipull: downloaded binary does not run', ['err' => substr($check['err'], 0, 300)]);
                @unlink($tmp);

                return false;
            }
            if (!@rename($tmp, $this->ownPath())) {
                @unlink($tmp);

                return false;
            }
            @file_put_contents($dir . '/.checked', (string) time());
            Log::info('uipull: yt-dlp installed', ['version' => trim($check['out']), 'asset' => $asset]);

            return true;
        } catch (\Throwable $e) {
            @unlink($tmp);
            Log::warning('uipull: install error', ['error' => $e->getMessage()]);

            return false;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * تحديث لو فيه نسخة أحدث (أو لو $force). بيحترم UIPULL_UPDATE_HOURS ومبيلمسش النسخ المركّبة يدويًا.
     *
     * @return array{updated:bool,version:?string,reason:string}
     */
    public function update(bool $force = false): array
    {
        $own = $this->ownPath();
        $configured = (string) config('uipull.ytdlp_bin', '');
        if ($configured !== '' && Cmd::find($configured) !== null) {
            return ['updated' => false, 'version' => $this->version(), 'reason' => 'manual_binary'];
        }
        if (!is_file($own)) {
            if (Cmd::find('yt-dlp') !== null) {
                return ['updated' => false, 'version' => $this->version(), 'reason' => 'system_binary'];
            }
            $ok = (bool) config('uipull.auto_install') && $this->install();

            return ['updated' => $ok, 'version' => $this->version(), 'reason' => $ok ? 'installed' : 'install_failed'];
        }

        $hours = (int) config('uipull.update_hours', 24);
        $stamp = (string) config('uipull.bin_dir') . '/.checked';
        $last  = is_file($stamp) ? (int) @file_get_contents($stamp) : 0;
        if (!$force && ($hours === 0 || (time() - $last) < $hours * 3600)) {
            return ['updated' => false, 'version' => $this->version(), 'reason' => 'not_due'];
        }

        $current = $this->version();
        $latest  = $this->latestTag();
        @file_put_contents($stamp, (string) time());
        if ($latest === null) {
            return ['updated' => false, 'version' => $current, 'reason' => 'latest_unknown'];
        }
        if ($current !== null && $current === $latest) {
            return ['updated' => false, 'version' => $current, 'reason' => 'up_to_date'];
        }
        $ok = $this->install();

        return ['updated' => $ok, 'version' => $this->version(), 'reason' => $ok ? 'updated' : 'install_failed'];
    }

    public function ownPath(): string
    {
        return rtrim((string) config('uipull.bin_dir'), '/') . '/yt-dlp';
    }

    /** اسم الملف المناسب لمعمارية السيرفر في GitHub Releases. */
    private function assetName(): string
    {
        $arch = strtolower(php_uname('m'));
        if (in_array($arch, ['aarch64', 'arm64'], true)) {
            return 'yt-dlp_linux_aarch64';
        }
        if (in_array($arch, ['x86_64', 'amd64'], true)) {
            return 'yt-dlp_linux';
        }

        // معماريات تانية: النسخة zipapp (محتاجة python3 وهي مضافة في railpack.json).
        return 'yt-dlp';
    }

    private function latestTag(): ?string
    {
        try {
            $r = Http::timeout(20)->acceptJson()->withHeaders(['User-Agent' => 'UIPull'])
                ->get('https://api.github.com/repos/' . self::REPO . '/releases/latest');
            $tag = $r->successful() ? trim((string) $r->json('tag_name')) : '';

            return $tag !== '' ? $tag : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
