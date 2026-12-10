<?php

namespace App\Console\Commands;

use App\Services\UIPullService;
use Illuminate\Console\Command;

/**
 * UIPull — إدارة ملف cookies بتاع يوتيوب (الحل الأكتر ثباتًا لما IP السيرفر داتا سنتر).
 *
 *   php artisan uipull:cookies import /path/to/cookies.txt   يتحقق من الملف ويحفظه (storage/app/uipull/cookies.txt, صلاحيات 600)
 *   php artisan uipull:cookies status                        فيه cookies شغالة؟ وتخص أنهي دومينات؟
 *   php artisan uipull:cookies clear                         يمسح الملف المحفوظ
 *
 * طريقة التصدير الصح (مهم عشان ما تبوظش بسرعة):
 *   1) اعمل حساب Google مخصص للمنصة (مش حسابك الشخصي).
 *   2) افتح نافذة Private/Incognito، سجّل دخول، وافتح https://www.youtube.com/robots.txt في نفس التاب.
 *   3) صدّر cookies بصيغة Netscape (إضافة "Get cookies.txt LOCALLY") لدومين youtube.com بس، وبعدها اقفل النافذة فورًا.
 *   (لو سبت المتصفح مفتوح، يوتيوب بيغيّر التوكنز وملف السيرفر بيبطل.)
 *
 * الملف بيتخزن خارج public ومبيتعرضش لأي حد، ومحتواه عمره ما بيتطبع هنا.
 */
class UIPullCookies extends Command
{
    protected $signature = 'uipull:cookies {action : import | status | clear} {path? : مسار ملف cookies.txt (لـ import)}';
    protected $description = 'Import / inspect / clear the cookies file UIPull uses for YouTube';

    public function handle(UIPullService $svc): int
    {
        $stored = (string) config('uipull.cookies_stored');

        switch ((string) $this->argument('action')) {
            case 'import':
                return $this->import($stored);
            case 'status':
                return $this->status($svc, $stored);
            case 'clear':
                if (is_file($stored)) {
                    @unlink($stored);
                }
                $this->info('تم مسح ملف الـ cookies المحفوظ.');
                if ((string) config('uipull.cookies_file', '') !== '') {
                    $this->warn('ما زال UIPULL_COOKIES_FILE مضبوطًا في .env ويُستخدم.');
                }

                return self::SUCCESS;
        }
        $this->error('يجب أن تكون قيمة action هي import أو status أو clear.');

        return self::FAILURE;
    }

    private function import(string $stored): int
    {
        $path = (string) $this->argument('path');
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            $this->error('اكتب مسار ملف موجود: php artisan uipull:cookies import /path/to/cookies.txt');

            return self::FAILURE;
        }
        $raw = (string) file_get_contents($path, false, null, 0, 2 * 1048576);
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        if ($raw === '' || str_contains($raw, "\0")) {
            $this->error('الملف فارغ أو غير نصي.');

            return self::FAILURE;
        }

        // Netscape: 7 حقول مفصولة بـ TAB. سطر "#HttpOnly_" بيمثّل cookie HttpOnly وبيتحافظ عليه.
        $keep = ["# Netscape HTTP Cookie File"];
        $domains = [];
        $names = [];
        $expired = 0;
        $now = time();
        foreach (explode("\n", $raw) as $line) {
            $line = rtrim($line);
            if ($line === '') {
                continue;
            }
            $probe = str_starts_with($line, '#HttpOnly_') ? substr($line, 1) : $line;
            if (str_starts_with($probe, '#')) {
                continue;
            }
            $f = explode("\t", $probe);
            if (count($f) !== 7) {
                continue;
            }
            $dom = ltrim(strtolower(preg_replace('/^HttpOnly_/', '', $f[0]) ?? ''), '.');
            if (!preg_match('/(^|\.)(youtube\.com|google\.com|youtu\.be|googlevideo\.com|ytimg\.com|vimeo\.com|facebook\.com|instagram\.com|tiktok\.com|twitter\.com|x\.com)$/', $dom)) {
                continue; // مبنحفظش cookies لدومينات ملهاش علاقة بالتحميل (أقل خصوصية مكشوفة).
            }
            $exp = (int) $f[4];
            if ($exp > 0 && $exp < $now) {
                $expired++;

                continue;
            }
            $keep[] = $line;
            $domains[$dom] = true;
            $names[$f[5]] = true;
        }

        if (count($keep) <= 1) {
            $this->error('لا توجد cookies صالحة في الملف (يجب أن تكون بصيغة Netscape ولنطاق youtube.com وغير منتهية).');
            if ($expired > 0) {
                $this->line("تم تجاهل {$expired} cookie منتهية.");
            }

            return self::FAILURE;
        }
        $yt = array_filter(array_keys($domains), fn ($d) => str_ends_with($d, 'youtube.com'));
        $hasSession = isset($names['SAPISID']) || isset($names['__Secure-3PSID']) || isset($names['LOGIN_INFO']);
        if ($yt && !$hasSession) {
            $this->warn('الملف مفيهوش جلسة تسجيل دخول (SAPISID / __Secure-3PSID). غالبًا اتصدّر من غير ما تكون مسجّل دخول.');
        }

        $dir = dirname($stored);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            $this->error('معرفتش أعمل المجلد: ' . $dir);

            return self::FAILURE;
        }
        $tmp = $stored . '.tmp';
        if (@file_put_contents($tmp, implode("\n", $keep) . "\n", LOCK_EX) === false || !@rename($tmp, $stored)) {
            @unlink($tmp);
            $this->error('تعذّرت كتابة الملف. تحقّق من صلاحيات storage/app.');

            return self::FAILURE;
        }
        @chmod($stored, 0600);

        $this->info('تم الحفظ: ' . (count($keep) - 1) . ' cookie (' . implode(', ', array_keys($domains)) . ')' . ($expired ? " · تم تجاهل {$expired} منتهية" : ''));
        $this->line('جرّب الآن: php artisan uipull:probe');
        $this->line('امسح الملف الأصلي من السيرفر: shred -u ' . escapeshellarg($path) . ' (أو rm)');

        return self::SUCCESS;
    }

    private function status(UIPullService $svc, string $stored): int
    {
        $active = $svc->cookiesPath();
        if ($active === null) {
            $this->line('cookies: لا يوجد');

            return self::SUCCESS;
        }
        $src = $active === $stored ? 'المحفوظ بـ uipull:cookies' : 'UIPULL_COOKIES_FILE';
        $count = 0;
        $domains = [];
        $soonest = null;
        foreach (explode("\n", (string) file_get_contents($active)) as $line) {
            $probe = str_starts_with($line, '#HttpOnly_') ? substr($line, 1) : $line;
            if ($probe === '' || str_starts_with($probe, '#')) {
                continue;
            }
            $f = explode("\t", rtrim($probe));
            if (count($f) !== 7) {
                continue;
            }
            $count++;
            $domains[ltrim(strtolower(preg_replace('/^HttpOnly_/', '', $f[0]) ?? ''), '.')] = true;
            $exp = (int) $f[4];
            if ($exp > 0 && ($soonest === null || $exp < $soonest)) {
                $soonest = $exp;
            }
        }
        $this->line("cookies: {$count} ({$src}) · " . implode(', ', array_keys($domains)));
        $this->line('آخر تعديل: ' . date('Y-m-d H:i', (int) @filemtime($active)) . ($soonest ? ' · أقرب انتهاء: ' . date('Y-m-d', $soonest) : ''));

        return self::SUCCESS;
    }
}
