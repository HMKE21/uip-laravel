<?php

namespace App\Console\Commands;

use App\Services\UIPullBinary;
use App\Services\UIPullService;
use App\Support\UIPullException;
use App\Support\UIPullUrl;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * UIPull — اختبار على روابط حقيقية من السيرفر نفسه، عشان نعرف بدري لو المواقع (يوتيوب خصوصًا) بتحظر IP السيرفر.
 *
 *   php artisan uipull:probe
 *   php artisan uipull:probe --url="https://www.amazon.com/..." --url="https://www.tiktok.com/@x/video/1"
 *   php artisan uipull:probe --only-extra --url=...     يجرّب روابطك بس (من غير الافتراضية)
 *   php artisan uipull:probe --json                     مخرجات JSON (للسكريبتات)
 *   php artisan uipull:probe --proxy=socks5://127.0.0.1:40000   جرّب proxy من غير ما تلمس .env (مثلًا WARP)
 *   php artisan uipull:probe --cookies=/path/cookies.txt        جرّب ملف cookies من غير ما تحفظه
 * تحت كل رابط فشل بيطلع سطر "raw": رسالة yt-dlp الأصلية، وده اللي بيفرّق بين حظر IP وأي سبب تاني.
 *
 * بيشغّل نفس التحليل اللي بيشتغل لما الطالب يلصق لينك (UIPullService::analyze) من غير الكاش، فالنتيجة هي اللي الطالب هيشوفها.
 * مفيش تحميل فعلي ولا أي كتابة في الداتابيز ولا في جهازي.
 *
 * التصنيف:
 *   OK            اتحلّل وفيه ميديا قابلة للتحميل
 *   BLOCKED       الموقع طلب تسجيل دخول أو بيحدّ الطلبات = غالبًا IP السيرفر محظور (الحل: UIPULL_COOKIES_FILE أو UIPULL_PROXY)
 *   TIMEOUT       الموقع اتأخر (شبكة أو حظر صامت)
 *   CONTENT       مشكلة في المحتوى نفسه (خاص / اتحذف / مقيّد بالسن / محجوب جغرافيًا / DRM / بث مباشر)
 *   UNSUPPORTED   الرابط مش مدعوم أو مفيهوش ميديا
 *   ERROR         أي حاجة تانية
 * كود الخروج 1 لو أي رابط افتراضي طلع BLOCKED/TIMEOUT/ERROR، أو لو الأداة مش متركّبة.
 */
class UIPullProbe extends Command
{
    protected $signature = 'uipull:probe {--url=* : رابط إضافي للتجربة (يمكن تكراره)} {--only-extra : جرّب الروابط التي أضفتها فقط} {--json : مخرجات JSON} {--proxy= : proxy مؤقت للتجربة} {--cookies= : ملف cookies مؤقت للتجربة}';
    protected $description = 'Probe real links from this server to detect IP blocking by video sites before students hit it';

    /** روابط عامة ومستقرة (أول فيديو على يوتيوب، فيديو تجريبي على Vimeo، وصورة مباشرة). */
    private const DEFAULTS = [
        'YouTube'     => 'https://www.youtube.com/watch?v=jNQXAC9IVRw',
        'Vimeo'       => 'https://vimeo.com/56015672',
        'Direct image' => 'https://upload.wikimedia.org/wikipedia/commons/4/47/PNG_transparency_demonstration_1.png',
    ];

    private const BLOCK_CODES = ['login_required', 'rate_limited'];
    private const CONTENT_CODES = ['private', 'age_restricted', 'geo_blocked', 'drm', 'live', 'unavailable'];

    public function handle(UIPullService $svc, UIPullBinary $binary): int
    {
        $json = (bool) $this->option('json');
        if (($px = trim((string) $this->option('proxy'))) !== '') {
            config(['uipull.proxy' => $px, 'uipull.proxy_hosts' => []]);
        }
        if (($ck = trim((string) $this->option('cookies'))) !== '') {
            if (!is_file($ck)) {
                $this->error('ملف cookies غير موجود: ' . $ck);

                return self::FAILURE;
            }
            config(['uipull.cookies_file' => $ck]);
        }
        $say = function (string $line) use ($json) {
            if (!$json) {
                $this->line($line);
            }
        };

        $ready = $binary->available();
        $say('yt-dlp: ' . ($ready ? ($binary->version() ?? 'installed') : 'NOT installed (شغّل: php artisan uipull:update --force)'));
        $say('proxy: ' . (trim((string) config('uipull.proxy', '')) !== '' ? 'set' : 'none')
            . ' · cookies: ' . ($svc->cookiesPath() !== null ? 'set' : 'none')
            . ' · js runtime: ' . ($svc->jsRuntime() !== '' ? $svc->jsRuntime() : 'none (يتطلب يوتيوب deno أو node)'));
        try {
            $names = \App\Models\UIPullSiteLogin::query()->where('enabled', true)->orderBy('id')->pluck('name')->all();
        } catch (\Throwable $e) {
            $names = null; // الجدول لسه مش موجود (شغّل php artisan migrate)
        }
        $say('site logins: ' . ($names === null ? 'table missing (php artisan migrate)' : ($names ? implode(', ', $names) : 'none (Admin → UIPull Control → Site logins)')));
        $ip = $this->egressIp();
        $say('server egress IP: ' . ($ip ?? 'unknown'));
        $say(str_repeat('-', 72));

        $targets = [];
        if (!$this->option('only-extra')) {
            $targets = self::DEFAULTS;
        }
        foreach ((array) $this->option('url') as $i => $u) {
            $u = trim((string) $u);
            if ($u !== '') {
                $targets['Extra #' . ($i + 1) . ' (' . (parse_url($u, PHP_URL_HOST) ?: 'link') . ')'] = $u;
            }
        }
        if (!$targets) {
            $this->error('لا توجد روابط للتجربة. استخدم --url=...');

            return self::FAILURE;
        }

        $rows = [];
        $badDefault = !$ready;
        foreach ($targets as $label => $url) {
            $isDefault = in_array($url, self::DEFAULTS, true);
            $t0 = microtime(true);
            $res = ['label' => $label, 'url' => $url, 'verdict' => 'ERROR', 'code' => null, 'detail' => '', 'raw' => '', 'seconds' => 0.0];
            try {
                // من غير كاش: لازم نجرّب فعليًا.
                $chk = UIPullUrl::check($url);
                if ($chk['ok']) {
                    Cache::forget('uipull:analyze:' . sha1($chk['url']));
                }
                $info = $svc->analyze($url);
                $kinds = array_keys(array_filter((array) ($info['types'] ?? []), fn ($t) => !empty($t['available'])));
                $res['verdict'] = $kinds ? 'OK' : 'UNSUPPORTED';
                $res['detail'] = mb_substr((string) ($info['title'] ?? ''), 0, 60) . ($kinds ? ' [' . implode(',', $kinds) . ']' : '');
            } catch (UIPullException $e) {
                $code = $e->errorCode();
                $res['code'] = $code;
                $res['detail'] = $e->getMessage();
                $res['raw'] = $e->raw();
                $res['verdict'] = in_array($code, self::BLOCK_CODES, true) ? 'BLOCKED'
                    : ($code === 'timeout' ? 'TIMEOUT'
                    : (in_array($code, self::CONTENT_CODES, true) ? 'CONTENT'
                    : ($code === 'unsupported' ? 'UNSUPPORTED' : 'ERROR')));
            } catch (\Throwable $e) {
                $res['detail'] = $e->getMessage();
            }
            $res['seconds'] = round(microtime(true) - $t0, 1);
            if ($isDefault && !in_array($res['verdict'], ['OK', 'CONTENT'], true)) {
                $badDefault = true;
            }
            $rows[] = $res;
            $say(sprintf('%-34s %-12s %5.1fs  %s', mb_substr($label, 0, 34), $res['verdict'], $res['seconds'], $res['code'] ? '(' . $res['code'] . ') ' . $res['detail'] : $res['detail']));
            if ($res['raw'] !== '') {
                $say('    raw: ' . $res['raw']);
            }
        }

        $blocked = array_filter($rows, fn ($r) => $r['verdict'] === 'BLOCKED');
        $say(str_repeat('-', 72));
        if ($blocked) {
            $say('الخلاصة: ' . count($blocked) . ' رابط اتحظر. غالبًا IP السيرفر (' . ($ip ?? '?') . ') محظور من هذا الموقع.');
            $say('الحلول بالترتيب: 1) cookies من حساب مخصص: php artisan uipull:cookies import <ملف>  2) proxy: UIPULL_PROXY (WARP مجاني: scripts/uipull-warp-setup.sh، أو residential مدفوع)  3) php artisan uipull:update --force');
            $say('تحقّق من سطر raw أعلاه: إذا ظهر فيه "not a bot" أو 403 فهو حظر IP؛ وإذا ظهر غير ذلك فالمشكلة مختلفة.');
        } elseif (!$badDefault) {
            $say('الخلاصة: عملت كل الروابط من هذا الخادم.');
        }

        if ($json) {
            $this->line(json_encode(['tool_ready' => $ready, 'ip' => $ip, 'results' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return $badDefault ? self::FAILURE : self::SUCCESS;
    }

    private function egressIp(): ?string
    {
        try {
            $r = Http::timeout(6)->get('https://api.ipify.org');
            $ip = trim((string) $r->body());

            return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
