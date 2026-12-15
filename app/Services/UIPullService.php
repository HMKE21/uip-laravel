<?php

namespace App\Services;

use App\Models\UIPullJob;
use App\Support\Cmd;
use App\Support\SafeUrl;
use App\Support\UIPullException;
use App\Support\UIPullPlatforms;
use App\Support\UIPullResolver;
use App\Support\UIPullUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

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

    /** امتدادات ملفات معروفة: الرابط بتاعها بيتحلّل كملف مباشرة من غير ما نضيّع وقت yt-dlp. */
    private const FILE_EXT = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf', 'txt', 'csv', 'epub', 'mobi', 'zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'json', 'xml', 'psd'];

    /** الأكواد اللي بعدها بنجرّب المحلّل الاحتياطي (yt-dlp مقدرش، لكن الرابط ممكن يبقى ملف أو صفحة فيها ميديا). */
    private const FALLBACK_CODES = ['unsupported', 'login_required', 'analyze_failed'];

    public function __construct(private UIPullBinary $binary, private UIPullLogins $logins, private UIPullPageScraper $scraper, private UIPullResolver $resolver)
    {
        UIPullAdminSettings::applyToConfig(); // قيم الأدمن (Admin → UIPull Control) فوق .env
    }

    /**
     * @return array<string,mixed>
     *
     * @throws UIPullException
     */
    public function analyze(string $rawUrl, ?int $uid = null): array
    {
        if (!config('uipull.enabled')) {
            throw new UIPullException('UIPE Pull متوقف حاليًا من الإدارة.', 'disabled', 503);
        }
        if (preg_match('#^\s*magnet:#i', $rawUrl) === 1) {
            throw new UIPullException('روابط التورنت (magnet) غير مدعومة على المنصة. استخدم رابط الملف نفسه.', 'unsupported_host', 422);
        }
        $chk = UIPullUrl::check($rawUrl);
        if (!$chk['ok']) {
            \App\Support\UIPullSafety::onRefused($chk['code'], $rawUrl); // محتوى إباحي: تسجيل المحاولة في Content Safety
            throw new UIPullException(UIPullUrl::message($chk['code']), $chk['code'], 422);
        }
        $url  = $chk['url'];
        $host = $chk['host'];

        // لينك ريل على المنصة نفسها: بنقراه من الداتابيز بصلاحيات المستخدم (من غير كاش، لأن النتيجة مرتبطة بيه).
        if ($uid !== null && $uid > 0 && \App\Support\UIPullOwnReel::reelId($url) !== null) {
            return \App\Support\UIPullOwnReel::analyze($uid, $url);
        }

        // v2: نتايج التحليل القديمة (قبل دعم الملفات وروابط المشاركة) كانت بتتخزّن 30 دقيقة، فرفع نسخة المفتاح بيتجاهلها فورًا.
        // مفتاح الكاش بيشيل باراميترات التتبع (si / utm_* / fbclid ...) عشان نفس الفيديو من لينكين مختلفين يتحلل مرة واحدة.
        // لو المستخدم ربط حسابه الشخصي للمنصة دي، النتيجة خاصة بيه (ممكن تكون فيديو خاص / بعمر محدد) فمبتتشاركش مع غيره ولا بتتشارك له من غيره.
        $key = 'uipull:analyze:v2:' . sha1($this->cacheUrl($url)) . UIPullLogins::scopeFor($host);
        $hit = Cache::get($key);
        if (is_array($hit)) {
            return $hit;
        }

        // قفل: لو نفس الرابط بيتحلل دلوقتي (لصق مرتين، أو تبويبين)، التاني بيستنى النتيجة بدل ما يشغّل yt-dlp تاني.
        $lock = null;
        try {
            $wait = max(10, (int) config('uipull.analyze_timeout', 60));
            $lock = Cache::lock($key . ':lock', $wait + 10);
            $lock->block($wait);
        } catch (\Throwable) {
            $lock = null; // الـ cache driver مبيدعمش locks أو الانتظار خلص: نكمّل من غير قفل.
        }

        try {
            $hit = Cache::get($key);
            if (is_array($hit)) {
                return $hit;
            }

            $t0 = microtime(true);
            $result = null;
            $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
            if ($ext === 'torrent') {
                throw new UIPullException('ملفات التورنت غير مدعومة على المنصة. استخدم رابط الملف نفسه.', 'unsupported_host', 422);
            }
            // روابط المشاركة (Drive / Docs / Dropbox / OneDrive / GitHub ...) بتتحوّل لرابط التحميل الحقيقي الأول.
            $res = $this->resolver->resolve($url, $host);
            if ($res !== null) {
                $result = $this->resolvedResult($res, $host, $url);
            }
            // قوائم التشغيل والقنوات: نعرض الفيديوهات ونسيب الطالب يختار منها (تحميل جماعي).
            if ($result === null && $this->playlistHint($url) === 'pure') {
                $result = $this->playlistResult($url, $host);
            }
            if ($result === null && in_array($ext, self::IMAGE_EXT, true)) {
                $result = $this->imageResult($url, $host);
            }
            if ($result === null && in_array($ext, self::FILE_EXT, true)) {
                // ملف معروف (PDF/ZIP/Word...): لا حاجة إلى yt-dlp. وإن تعذّر فتح الرابط من الخادم (حجب أو مهلة)
                // نعرضه كملف بحسب امتداده بدل تركه لمستخرج yt-dlp العام الذي يعرض الملف كأنه فيديو أو صوت.
                $result = $this->genericResult($url, $host) ?? $this->fileByExtension($url, $host, $ext);
            }
            if ($result === null) {
                try {
                    $result = $this->analyzeWithYtDlp($url, $host);
                } catch (UIPullException $e) {
                    if (!in_array($e->errorCode(), self::FALLBACK_CODES, true)) {
                        throw $e; // خاص / مقيّد / بث مباشر / وقت: مفيش بديل
                    }
                    if ($e->errorCode() === 'unsupported') {
                        $result = $this->imageResult($url, $host);
                    }
                    // yt-dlp مقدرش: نفتح الرابط بنفسنا (ملف مباشر؟ صفحة فيها فيديو/صورة/ملفات؟)
                    $result ??= $this->genericResult($url, $host);
                    if ($result === null) {
                        throw $e;
                    }
                    // الموقع طلب دخول والبديل ملقاش فيديو/صوت: نقول للطالب بصراحة إن اللي ظاهر هو المتاح بس (مش الفيديو نفسه).
                    if ($e->errorCode() === 'login_required' && ($result['source'] ?? '') === 'WebPage') {
                        $hasMedia = false;
                        foreach ((array) ($result['types']['file']['items'] ?? []) as $it) {
                            if (in_array($it['kind'] ?? '', ['video', 'audio'], true)) {
                                $hasMedia = true;
                            }
                        }
                        if (!$hasMedia) {
                            $result['notice'] = 'طلب الموقع تسجيل الدخول، فتعذّر جلب الفيديو نفسه. هذه المعلومات العامة المتاحة من الصفحة فقط.';
                        }
                    }
                }
            }

            // وقت التحليل في اللوج: لو بقى بطيء نعرف هل المشكلة في yt-dlp نفسه ولا في الشبكة / الـ proxy.
            Log::info('uipull analyze', ['host' => $host, 'ms' => (int) round((microtime(true) - $t0) * 1000)]);

            // منع المحتوى الإباحي: العنوان / القناة / أسماء الملفات (قبل الكاش، فالنتيجة المحجوبة مبتتخزّنش).
            \App\Support\UIPullSafety::assertResult($result);

            Cache::put($key, $result, now()->addMinutes(30));

            return $result;
        } finally {
            if ($lock !== null) {
                try {
                    $lock->release();
                } catch (\Throwable) {
                }
            }
        }
    }

    /** الرابط من غير باراميترات التتبع (للكاش بس، مش للتحميل). */
    private function cacheUrl(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['query'])) {
            return $url;
        }
        parse_str((string) $p['query'], $q);
        foreach (array_keys($q) as $k) {
            $lk = strtolower((string) $k);
            if (str_starts_with($lk, 'utm_') || in_array($lk, ['si', 'feature', 'fbclid', 'igshid', 'igsh', 'gclid', 'pp', 'ab_channel', 't', 'ref', 'ref_src', 'share'], true)) {
                unset($q[$k]);
            }
        }
        ksort($q);

        return ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? '') . ($q ? '?' . http_build_query($q) : '');
    }

    /**
     * الخيارات المشتركة لكل أوامر yt-dlp (التحليل والتحميل).
     * $url بيتبعت عشان نقرر هل الـ proxy ينطبق على الدومين ده (UIPULL_PROXY_HOSTS).
     */
    public function commonArgs(?string $url = null, bool $playlist = false): array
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
        // تسجيل دخول الموقع (Admin → UIPull Control → Site logins) ليه الأولوية؛ مفيش تسجيل = ملف cookies العام (لو موجود).
        $host = $url !== null ? strtolower((string) parse_url($url, PHP_URL_HOST)) : '';
        $auth = $host !== '' ? $this->logins->authArgs($host) : [];
        if ($auth !== []) {
            $args = array_merge($args, $auth);
        } else {
            $cookies = $this->cookiesCopy();
            if ($cookies !== null) {
                array_push($args, '--cookies', $cookies);
            }
        }
        $proxy = $this->pickProxy($url);
        if ($proxy !== null) {
            array_push($args, '--proxy', $proxy);
        }
        $js = $this->jsRuntime();
        if ($js !== '') {
            array_push($args, '--js-runtimes', $js);
        }
        if ($playlist) { // عرض القايمة: بدل --no-playlist
            $args = array_map(static fn ($a) => $a === '--no-playlist' ? '--yes-playlist' : $a, $args);
        }

        return $args;
    }

    /** ملف الـ cookies الفعّال: UIPULL_COOKIES_FILE أولًا، وبعده اللي اتحفظ بالأمر uipull:cookies. */
    public function cookiesPath(): ?string
    {
        foreach ([(string) config('uipull.cookies_file', ''), (string) config('uipull.cookies_stored', '')] as $f) {
            if ($f !== '' && is_file($f) && is_readable($f) && filesize($f) > 0) {
                return $f;
            }
        }

        return null;
    }

    /**
     * yt-dlp بيكتب على ملف الـ cookies وهو بيقفل (بيحدّث التوكنز)، وعمليتين مع بعض ممكن يبوّظوا الملف.
     * فكل تشغيل بياخد نسخة خاصة بيه، والنسخ القديمة (أقدم من ساعة) بتتمسح.
     */
    private function cookiesCopy(): ?string
    {
        $src = $this->cookiesPath();
        if ($src === null) {
            return null;
        }
        $dir = rtrim((string) config('uipull.tmp_dir'), '/') . '/.cookies';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return $src;
        }
        foreach (glob($dir . '/c-*.txt') ?: [] as $old) {
            if (@filemtime($old) < time() - 3600) {
                @unlink($old);
            }
        }
        $dst = $dir . '/c-' . bin2hex(random_bytes(6)) . '.txt';
        if (!@copy($src, $dst)) {
            return $src;
        }
        @chmod($dst, 0600);

        return $dst;
    }

    /** proxy مناسب للرابط (أو null). UIPULL_PROXY ممكن يبقى أكتر من واحد مفصولين بفاصلة. */
    private function pickProxy(?string $url): ?string
    {
        $list = array_values(array_filter(array_map('trim', explode(',', (string) config('uipull.proxy', '')))));
        if ($list === []) {
            return null;
        }
        $only = (array) config('uipull.proxy_hosts', []);
        if ($only !== []) {
            $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
            $hit = false;
            foreach ($only as $d) {
                if ($host === $d || str_ends_with($host, '.' . $d)) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                return null;
            }
        }
        $p = $list[array_rand($list)];

        return preg_match('#\A(https?|socks5h?|socks4a?)://[^\s]+\z#i', $p) === 1 ? $p : null;
    }

    /**
     * runtime جافاسكريبت لـ yt-dlp: يوتيوب في النسخ الحديثة محتاجه عشان يحلّ تحدّي التوقيع.
     * UIPULL_JS_RUNTIME لو مضبوط، وإلا بنكتشف deno ثم node ثم bun لو موجودين على السيرفر.
     */
    public function jsRuntime(): string
    {
        $js = (string) config('uipull.js_runtime', '');
        if ($js !== '') {
            return preg_match('/\A[a-z0-9_:\/.\-]{1,120}\z/i', $js) === 1 ? $js : '';
        }
        foreach (['deno', 'node', 'bun'] as $rt) {
            $p = Cmd::find($rt);
            if ($p !== null) {
                return $rt . ':' . $p;
            }
        }

        return '';
    }

    /** رسالة + كود لخطأ yt-dlp (من stderr). الـ stderr الأصلي بيتحط في raw وبيتسجّل في اللوج. */
    public function mapError(string $stderr, bool $timeout = false): UIPullException
    {
        $raw = $this->rawTail($stderr);
        $e = strtolower($stderr);
        if ($timeout) {
            return new UIPullException('تأخر الموقع في الرد. حاول مرة أخرى بعد قليل.', 'timeout', 504, $raw);
        }
        $ex = $this->classify($e, $raw);
        Log::info('uipull: yt-dlp failed', ['code' => $ex->errorCode(), 'raw' => $raw]);

        return $ex;
    }

    private function classify(string $e, string $raw): UIPullException
    {
        $x = static fn (string $m, string $c, int $s) => new UIPullException($m, $c, $s, $raw);

        if (str_contains($e, 'unsupported url')) {
            return $x('هذا الرابط غير مدعوم أو لا يحتوي على وسائط قابلة للتحميل.', 'unsupported', 422);
        }
        if (str_contains($e, 'private video') || str_contains($e, 'is private')) {
            return $x('هذا الفيديو خاص وغير متاح للتحميل.', 'private', 422);
        }
        if (str_contains($e, 'confirm your age') || str_contains($e, 'age-restricted') || str_contains($e, 'age restricted') || str_contains($e, 'inappropriate for some users')) {
            return $x('هذا المحتوى مقيّد بالسن وغير متاح للتحميل.', 'age_restricted', 422);
        }
        if (str_contains($e, 'not available in your country') || str_contains($e, 'geo restrict') || str_contains($e, 'geo-restrict') || str_contains($e, 'blocked it in your country')) {
            return $x('هذا المحتوى محجوب في بلد الخادم.', 'geo_blocked', 422);
        }
        if (str_contains($e, 'drm')) {
            return $x('هذا المحتوى محمي (DRM) ولا يمكن تحميله.', 'drm', 422);
        }
        if (str_contains($e, 'live event') || str_contains($e, 'is live') || str_contains($e, 'this live')) {
            return $x('لا يمكن تحميل البث المباشر.', 'live', 422);
        }
        // الموقع اشتبه في السيرفر (bot check / IP محظور / 403) — الحل في الإعدادات (cookies/proxy) مش عند الطالب.
        if (str_contains($e, 'not a bot') || str_contains($e, 'sign in to confirm') || str_contains($e, 'confirm you')
            || str_contains($e, 'login required') || str_contains($e, 'log in') || str_contains($e, 'sign in')
            || str_contains($e, '--cookies') || str_contains($e, 'cookies-from-browser')
            || str_contains($e, 'http error 403') || str_contains($e, 'forbidden') || str_contains($e, 'your ip')) {
            return $x('طلب الموقع تسجيل الدخول أو اشتبه في الخادم. هذا المحتوى غير متاح للتحميل من المنصة حاليًا.', 'login_required', 422);
        }
        if (str_contains($e, '429') || str_contains($e, 'too many requests')) {
            return $x('يحدّ الموقع من الطلبات حاليًا. حاول مرة أخرى بعد قليل.', 'rate_limited', 429);
        }
        if (str_contains($e, 'video unavailable') || str_contains($e, 'been removed') || str_contains($e, 'does not exist') || str_contains($e, 'http error 404') || str_contains($e, 'not found')) {
            return $x('هذا المحتوى غير موجود أو حُذف.', 'unavailable', 404);
        }

        return $x('تعذّر تحليل هذا الرابط. تأكد منه أو جرّب رابطًا آخر.', 'analyze_failed', 422);
    }

    /** آخر سطور ERROR من stderr (بدون مسارات/توكنز طويلة) — للتشخيص بس. */
    private function rawTail(string $stderr): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $stderr) ?: [])));
        $err = array_values(array_filter($lines, static fn ($l) => stripos($l, 'error') !== false));
        $pick = $err !== [] ? array_slice($err, -2) : array_slice($lines, -2);

        return mb_substr(implode(' | ', $pick), 0, 500);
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
            'max_queued'  => (int) config('uipull.max_queued', 60),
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
            throw new UIPullException('أداة التحميل غير جاهزة على الخادم حاليًا. أبلغ الإدارة.', 'tool_missing', 503);
        }
        $argv = array_merge(
            [$bin, '--dump-single-json', '--skip-download'],
            $this->commonArgs($url),
            ['--', $url]
        );
        $r = Cmd::run($argv, (int) config('uipull.analyze_timeout', 60));
        UIPullLogins::wipe($argv); // ملفات الأسرار المؤقتة مبتفضلش بعد التشغيل
        if ($r['timeout']) {
            throw $this->mapError('', true);
        }
        if ($r['code'] !== 0 || trim($r['out']) === '') {
            $ex = $this->mapError($r['err']);
            if (in_array($ex->errorCode(), ['login_required', 'age_restricted'], true)) {
                UIPullLogins::markFail($host, $ex->raw()); // لو للموقع ده تسجيل دخول: الأدمن يشوف إنه بطّل يشتغل
            }
            throw $ex;
        }
        UIPullLogins::markOk($host);
        $info = json_decode($r['out'], true);
        if (!is_array($info)) {
            throw new UIPullException('تعذّرت قراءة بيانات هذا الرابط.', 'analyze_failed', 422);
        }
        // لو الرابط قايمة تشغيل، --no-playlist بياخد أول عنصر؛ لو لسه _type=playlist ناخد أول مدخل.
        if (($info['_type'] ?? '') === 'playlist' && !empty($info['entries'][0]) && is_array($info['entries'][0])) {
            $info = $info['entries'][0];
        }
        if (!empty($info['is_live']) || ($info['live_status'] ?? '') === 'is_live') {
            throw new UIPullException('لا يمكن تحميل البث المباشر.', 'live', 422);
        }
        // منع المحتوى الإباحي: age_limit >= 18 + عنوان / قناة / وصف / وسوم / تصنيفات + الرابط النهائي بعد أي redirect.
        \App\Support\UIPullSafety::assertInfo($info);

        $maxMin   = (int) config('uipull.max_minutes', 180);
        $duration = isset($info['duration']) ? (int) round((float) $info['duration']) : null;
        $tooLong  = $duration !== null && $duration > $maxMin * 60;

        [$videoOpts, $hasAudio] = $this->buildOptions((array) ($info['formats'] ?? []), $info);
        $thumb = isset($info['thumbnail']) && is_string($info['thumbnail']) ? $info['thumbnail'] : null;

        // لا فيديو ولا صوت (رابط ملف مباشر بدون امتداد معروف مثلًا، أو صفحة عادية): yt-dlp "نجح" لكن مفيش حاجة تتحمّل.
        // نرفع unsupported عشان المحلّل الاحتياطي يفتح الرابط ويعرف هو ملف إيه (بدل ما الطالب يشوف معاينة فاضية).
        $generic = stripos((string) ($info['extractor_key'] ?? $info['extractor'] ?? ''), 'generic') !== false;
        if ($videoOpts === [] && !$hasAudio && ($generic || $thumb === null)) {
            throw new UIPullException('هذا الرابط غير مدعوم أو لا يحتوي على وسائط قابلة للتحميل.', 'unsupported', 422);
        }
        $audioOpts = $this->audioOptions($hasAudio);
        $subs = $this->subtitleOptions($info);

        return [
            'url'          => $url,
            'host'         => $host,
            'source'       => (string) ($info['extractor_key'] ?? $info['extractor'] ?? $host),
            'title'        => $this->clean($info['title'] ?? $host, 300),
            'uploader'     => $this->clean($info['uploader'] ?? $info['channel'] ?? '', 150),
            'thumbnail'    => $thumb,
            'duration_sec' => $duration,
            'playlist_url' => $this->playlistUrlFor($url), // الفيديو ده ضمن قايمة تشغيل؟ الواجهة تعرض زرار "اعرض القايمة"
            'allowed'      => !$tooLong,
            'blocked_reason' => $tooLong ? 'too_long' : null,
            'blocked_message' => $tooLong ? 'الفيديو أطول من الحد المسموح (' . $maxMin . ' دقيقة).' : null,
            'types'        => [
                'video' => ['available' => $videoOpts !== [], 'options' => $videoOpts],
                'audio' => ['available' => $hasAudio, 'options' => $audioOpts],
                'image' => ['available' => $thumb !== null, 'kind' => $thumb !== null ? 'thumbnail' : null],
                'file'  => ['available' => false, 'kind' => null, 'items' => []],
                'subtitle' => ['available' => $subs !== [], 'options' => $subs],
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

    // ───────────────────────── أي ملف / ميديا من صفحة (المحلّل الاحتياطي) ─────────────────────────

    /**
     * ملف مباشر (أي نوع) أو صفحة فيها ميديا. بيرجّع types.file.items = قايمة يختار منها الطالب.
     *
     * @return array<string,mixed>|null null = مفيش حاجة قابلة للتحميل
     *
     * @throws UIPullException
     */
    private function genericResult(string $url, string $host): ?array
    {
        $page = $this->scraper->fetch($url);
        if ($page === null) {
            return null;
        }
        $maxBytes = (int) config('uipull.max_mb', 500) * 1048576;
        $title = $host;
        $thumb = null;
        $items = [];
        $source = 'DirectFile';
        $mode = 'direct';

        if ($page['type'] === 'file') {
            $ext = UIPullPageScraper::extFromMime($page['content_type'])
                ?? strtolower((string) pathinfo((string) parse_url($page['url'], PHP_URL_PATH), PATHINFO_EXTENSION));
            $name = $page['filename'] ?? rawurldecode((string) pathinfo((string) parse_url($page['url'], PHP_URL_PATH), PATHINFO_BASENAME));
            $fext = strtolower((string) pathinfo((string) $name, PATHINFO_EXTENSION));
            if ($fext !== '' && preg_match('/\A[a-z0-9]{1,5}\z/', $fext)) {
                $ext = $fext;
            }
            if (!preg_match('/\A[a-z0-9]{1,5}\z/', (string) $ext)) {
                $ext = '';
            }
            if ($ext !== '' && in_array($ext, UIPullPageScraper::BLOCKED_EXT, true)) {
                throw new UIPullException('نوع هذا الملف (' . strtoupper($ext) . ') غير مسموح بتحميله على المنصة.', 'blocked_type', 422);
            }
            $label = $this->clean($name !== '' ? $name : $host, 120);
            $title = $label;
            $items[] = ['url' => $page['url'], 'label' => $label, 'kind' => UIPullPageScraper::kindOfExt((string) $ext), 'ext' => $ext !== '' ? $ext : null, 'bytes' => $page['bytes']];
        } elseif ($page['type'] === 'feed') {
            // RSS / Atom / بودكاست: كل حلقة/ملف مرفق بيتعرض كعنصر.
            $source = 'Feed';
            $mode = 'page';
            $ex = $this->scraper->extractFeed((string) $page['html'], $page['url']);
            if ($ex['items'] === []) {
                return null;
            }
            $items = $ex['items'];
            $title = $ex['title'] !== '' ? $ex['title'] : $host;
            $thumb = $ex['thumbnail'];
        } else {
            $source = 'WebPage';
            $mode = 'page';
            $ex = $this->scraper->extract((string) $page['html'], $page['url']);
            if ($ex['items'] === [] && config('uipull.scrape_preview_ua', true)) {
                // مواقع كتير (فيسبوك مثلًا) بتدّي بيانات المعاينة للمحتوى العام لـ crawler المعاينة حتى لو الصفحة للبشر محتاجة دخول.
                $p2 = $this->scraper->fetch($url, UIPullPageScraper::UA_PREVIEW);
                if ($p2 !== null && $p2['type'] === 'html') {
                    $ex = $this->scraper->extract((string) $p2['html'], $p2['url']);
                }
            }
            // الصفحة فيها فيديو مضمّن (iframe يوتيوب / فيميو / ...) ومفيهاش فيديو/صوت مباشر: نحلّل المضمّن بـ yt-dlp.
            $hasMedia = false;
            foreach ($ex['items'] as $it) {
                if (in_array($it['kind'], ['video', 'audio'], true)) {
                    $hasMedia = true;
                    break;
                }
            }
            if (!$hasMedia && !empty($ex['embeds'])) {
                foreach (array_slice((array) $ex['embeds'], 0, 3) as $emb) {
                    $watch = UIPullPageScraper::embedToWatch((string) $emb);
                    $ec = UIPullUrl::check($watch);
                    if (!$ec['ok']) {
                        continue;
                    }
                    try {
                        $er = $this->analyzeWithYtDlp($ec['url'], $ec['host']);
                        $er['notice'] = 'هذا الفيديو مضمّن في الصفحة، وهذا مصدره الأصلي.';

                        return $er;
                    } catch (UIPullException) {
                        continue;
                    }
                }
            }
            if ($ex['items'] === []) {
                return null;
            }
            $items = $ex['items'];
            $title = $ex['title'] !== '' ? $ex['title'] : $host;
            $thumb = $ex['thumbnail'];
            if (!empty($ex['index'])) {
                $title = $title !== '' ? $title : $host;
            }
        }

        $single = count($items) === 1 && $items[0]['bytes'] !== null;
        $tooBig = $single && $items[0]['bytes'] > $maxBytes;

        return [
            'url'          => $page['url'],
            'host'         => $host,
            'source'       => $source,
            'title'        => $this->clean($title, 300),
            'uploader'     => '',
            'thumbnail'    => $thumb ?? (($items[0]['kind'] ?? '') === 'image' ? $items[0]['url'] : null),
            'duration_sec' => null,
            'allowed'      => !$tooBig,
            'blocked_reason' => $tooBig ? 'too_large' : null,
            'blocked_message' => $tooBig ? 'الملف أكبر من الحد المسموح (' . (int) config('uipull.max_mb', 500) . ' ميجابايت).' : null,
            'types'        => [
                'video' => ['available' => false, 'options' => []],
                'audio' => ['available' => false, 'options' => []],
                'image' => ['available' => false, 'kind' => null],
                'file'  => ['available' => true, 'kind' => $mode, 'items' => $items],
            ],
            'limits'       => ['max_mb' => (int) config('uipull.max_mb', 500), 'max_minutes' => (int) config('uipull.max_minutes', 180)],
        ];
    }

    /**
     * رابط ينتهي بامتداد ملف معروف لكن الخادم لم يستطع قراءة رؤوسه: نعرضه كملف واحد (الحجم غير معروف).
     * الفحص الأمني الكامل (UIPullUrl + SafeUrl) يُطبَّق عند التحميل الفعلي في UIPullDownloader كالمعتاد.
     *
     * @return array<string,mixed>
     */
    private function fileByExtension(string $url, string $host, string $ext): array
    {
        if (in_array($ext, UIPullPageScraper::BLOCKED_EXT, true)) {
            throw new UIPullException('نوع هذا الملف (' . strtoupper($ext) . ') غير مسموح بتحميله على المنصة.', 'blocked_type', 422);
        }
        $name = $this->clean(rawurldecode((string) pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_BASENAME)), 120);
        $name = $name !== '' ? $name : $host;

        return [
            'url'          => $url,
            'host'         => $host,
            'source'       => 'DirectFile',
            'title'        => $name,
            'uploader'     => '',
            'thumbnail'    => null,
            'duration_sec' => null,
            'allowed'      => true,
            'blocked_reason' => null,
            'blocked_message' => null,
            'types'        => [
                'video' => ['available' => false, 'options' => []],
                'audio' => ['available' => false, 'options' => []],
                'image' => ['available' => false, 'kind' => null],
                'file'  => ['available' => true, 'kind' => 'direct', 'items' => [
                    ['url' => $url, 'label' => $name, 'kind' => UIPullPageScraper::kindOfExt($ext), 'ext' => $ext, 'bytes' => null],
                ]],
            ],
            'limits'       => ['max_mb' => (int) config('uipull.max_mb', 500), 'max_minutes' => (int) config('uipull.max_minutes', 180)],
        ];
    }

    // ───────────────────────── روابط المشاركة (Drive / Docs / Dropbox ...) ─────────────────────────

    /**
     * @param  array<string,mixed> $res نتيجة UIPullResolver
     * @return array<string,mixed>|null null = نكمّل التحليل العادي
     *
     * @throws UIPullException
     */
    private function resolvedResult(array $res, string $host, string $origUrl = ''): ?array
    {
        if (isset($res['error'])) {
            throw new UIPullException((string) $res['error'][0], (string) $res['error'][1], 422);
        }
        $private = ($res['hint'] ?? '') === 'private';
        if (isset($res['items'])) {
            $r = $this->itemsResult($res, $host);
            if ($origUrl !== '') {
                $r['url'] = $origUrl; // الواجهة بتبعت الرابط الأصلي مع العنصر المختار، فإعادة التحليل بتطلع بنفس العناصر بالظبط
            }
            if ($private) {
                $r['notice'] = 'لازم يكون المستند مشارَكًا ("أي شخص لديه الرابط") ليمكن تحميله.';
            }

            return $r;
        }
        if (isset($res['probe'])) {
            $r = $this->genericResult((string) $res['probe'], $host);
            if ($r === null || ($r['types']['file']['kind'] ?? '') !== 'direct' || empty($r['types']['file']['items'][0])) {
                if ($private) {
                    throw new UIPullException('تعذّر الوصول للملف. غالبًا هو غير مشارَك للعامة (خلّيه "أي شخص لديه الرابط") أو انتهت صلاحية الرابط.', 'private', 422);
                }

                return null;
            }
            // الرابط اللي بنحمّل منه هو رابط المشاركة المحوّل نفسه، مش آخر redirect (ممكن يبقى موقّع ومؤقت).
            $r['url'] = (string) $res['probe'];
            $r['types']['file']['items'][0]['url'] = (string) $res['probe'];
            $r['source'] = (string) ($res['source'] ?? $r['source']);

            return $r;
        }

        return null;
    }

    /**
     * عدة صيغ جاهزة لنفس المستند (Docs: PDF/Word/TXT ...) — الطالب يختار منها.
     *
     * @param  array<string,mixed> $res
     * @return array<string,mixed>
     */
    private function itemsResult(array $res, string $host): array
    {
        $items = [];
        foreach ((array) $res['items'] as $it) {
            if (!is_array($it) || empty($it['url']) || in_array((string) ($it['ext'] ?? ''), UIPullPageScraper::BLOCKED_EXT, true)) {
                continue;
            }
            $items[] = $it;
        }
        if ($items === []) {
            throw new UIPullException('لا توجد صيغ متاحة للتحميل لهذا الرابط.', 'unsupported', 422);
        }

        return [
            'url'          => (string) $items[0]['url'],
            'host'         => $host,
            'source'       => (string) ($res['source'] ?? 'Share'),
            'title'        => $this->clean($res['title'] ?? $host, 300),
            'uploader'     => '',
            'thumbnail'    => null,
            'duration_sec' => null,
            'allowed'      => true,
            'blocked_reason' => null,
            'blocked_message' => null,
            'types'        => [
                'video' => ['available' => false, 'options' => []],
                'audio' => ['available' => false, 'options' => []],
                'image' => ['available' => false, 'kind' => null],
                'file'  => ['available' => true, 'kind' => 'direct', 'items' => $items],
            ],
            'limits'       => ['max_mb' => (int) config('uipull.max_mb', 500), 'max_minutes' => (int) config('uipull.max_minutes', 180)],
        ];
    }

    // ───────────────────────── قوائم التشغيل والقنوات ─────────────────────────

    /** 'pure' = الرابط قايمة/قناة، 'with_video' = فيديو جوه قايمة، null = مش قايمة. */
    private function playlistHint(string $url): ?string
    {
        if (!config('uipull.playlists', true)) {
            return null;
        }
        $p = parse_url($url);
        if (!is_array($p)) {
            return null;
        }
        $host = strtolower((string) ($p['host'] ?? ''));
        $path = (string) ($p['path'] ?? '/');
        parse_str((string) ($p['query'] ?? ''), $q);
        $base = UIPullPlatforms::baseDomain($host);

        if ($base === 'youtube.com' || $host === 'youtu.be') {
            $list = isset($q['list']) && is_string($q['list']) && preg_match('/\A[A-Za-z0-9_-]{10,80}\z/', $q['list']) === 1;
            if ($path === '/playlist' && $list) {
                return 'pure';
            }
            if ($base === 'youtube.com' && preg_match('#^/(channel/[^/]+|c/[^/]+|user/[^/]+|@[^/]+)(/(videos|shorts))?/?$#', $path) === 1) {
                return 'pure';
            }
            if ($list && (isset($q['v']) || $host === 'youtu.be')) {
                return 'with_video';
            }

            return null;
        }
        if ($base === 'soundcloud.com' && preg_match('#^/[^/]+/sets/[^/]+#', $path) === 1) {
            return 'pure';
        }
        if ($base === 'vimeo.com' && preg_match('#^/(album|showcase|channels)/#', $path) === 1) {
            return 'pure';
        }
        if ($base === 'dailymotion.com' && str_starts_with($path, '/playlist/')) {
            return 'pure';
        }
        if ($base === 'tiktok.com' && preg_match('#^/@[^/]+/?$#', $path) === 1) {
            return 'pure';
        }

        return null;
    }

    /** رابط القايمة اللي الفيديو ده جزء منها (يوتيوب بس حاليًا) أو null. */
    private function playlistUrlFor(string $url): ?string
    {
        if ($this->playlistHint($url) !== 'with_video') {
            return null;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return 'https://www.youtube.com/playlist?list=' . rawurlencode((string) ($q['list'] ?? ''));
    }

    /**
     * فيديوهات قايمة/قناة (بدون تحميل أي حاجة، --flat-playlist). كل عنصر بيتحلل ويتحمّل لوحده بعد ما الطالب يختار.
     *
     * @return array<string,mixed>|null null = الرابط طلع فيديو عادي مش قايمة
     *
     * @throws UIPullException
     */
    private function playlistResult(string $url, string $host): ?array
    {
        $bin = $this->binary->path();
        if ($bin === null) {
            throw new UIPullException('أداة التحميل غير جاهزة على الخادم حاليًا. أبلغ الإدارة.', 'tool_missing', 503);
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        $target = $url;
        // صفحة قناة يوتيوب من غير تبويب بترجّع التبويبات (فيديوهات / شورتس ...) مش الفيديوهات: ندخل على تبويب الفيديوهات مباشرة.
        if (UIPullPlatforms::baseDomain($host) === 'youtube.com' && preg_match('#^/(channel/[^/]+|c/[^/]+|user/[^/]+|@[^/]+)/?$#', $path) === 1) {
            $target = 'https://www.youtube.com' . rtrim($path, '/') . '/videos';
        }
        $max = (int) config('uipull.playlist_max', 50);
        $argv = array_merge(
            [$bin, '--dump-single-json', '--flat-playlist', '--playlist-end', (string) $max],
            $this->commonArgs($target, true),
            ['--', $target]
        );
        $r = Cmd::run($argv, max(30, (int) config('uipull.analyze_timeout', 60)) * 2);
        UIPullLogins::wipe($argv);
        if ($r['timeout']) {
            throw $this->mapError('', true);
        }
        if ($r['code'] !== 0 || trim($r['out']) === '') {
            $ex = $this->mapError($r['err']);
            if (in_array($ex->errorCode(), ['login_required', 'age_restricted'], true)) {
                UIPullLogins::markFail($host, $ex->raw());
            }
            throw $ex;
        }
        UIPullLogins::markOk($host);
        $info = json_decode($r['out'], true);
        if (!is_array($info) || ($info['_type'] ?? '') !== 'playlist') {
            return null;
        }

        $entries = [];
        foreach ((array) ($info['entries'] ?? []) as $e) {
            if (!is_array($e) || stripos((string) ($e['ie_key'] ?? ''), 'Tab') !== false) { // عنصر متداخل (تبويب/قايمة جوه قايمة)
                continue;
            }
            $u = $e['webpage_url'] ?? $e['url'] ?? null;
            if ((!is_string($u) || preg_match('#^https?://#i', $u) !== 1) && !empty($e['id']) && stripos((string) ($e['ie_key'] ?? ''), 'youtube') !== false) {
                $u = 'https://www.youtube.com/watch?v=' . $e['id'];
            }
            if (!is_string($u) || preg_match('#^https?://#i', $u) !== 1 || strlen($u) > 2000) {
                continue;
            }
            $thumb = isset($e['thumbnail']) && is_string($e['thumbnail']) ? $e['thumbnail'] : null;
            if ($thumb === null && !empty($e['thumbnails']) && is_array($e['thumbnails'])) {
                $last = end($e['thumbnails']);
                $thumb = is_array($last) && isset($last['url']) && is_string($last['url']) ? $last['url'] : null;
            }
            $entries[] = [
                'url'          => $u,
                'title'        => $this->clean($e['title'] ?? $u, 200),
                'duration_sec' => isset($e['duration']) && is_numeric($e['duration']) ? (int) round((float) $e['duration']) : null,
                'thumbnail'    => $thumb !== null && strlen($thumb) <= 2000 ? $thumb : null,
            ];
            if (count($entries) >= $max) {
                break;
            }
        }
        // منع المحتوى الإباحي: بنشيل العناصر المحجوبة (عنوانها أو رابطها) ونكمّل الباقي؛ لو كلها محجوبة نرفض القايمة.
        $before = count($entries);
        [$entries, $removed] = \App\Support\UIPullSafety::filterEntries($entries);
        if ($entries === [] && $before > 0) {
            \App\Support\UIPullSafety::flag(null, 'uipull_playlist', 'all ' . $before . ' entries blocked | ' . $host);
            throw new UIPullException(\App\Support\UIPullSafety::message(), \App\Support\UIPullSafety::CODE, 422);
        }
        if ($entries === []) {
            throw new UIPullException('هذه القائمة فارغة أو لا يمكن عرض فيديوهاتها.', 'unsupported', 422);
        }
        $total = isset($info['playlist_count']) && is_numeric($info['playlist_count']) ? (int) $info['playlist_count'] : null;

        return [
            'url'          => $url,
            'host'         => $host,
            'source'       => (string) ($info['extractor_key'] ?? $info['extractor'] ?? $host),
            'title'        => $this->clean($info['title'] ?? $host, 300),
            'uploader'     => $this->clean($info['uploader'] ?? $info['channel'] ?? '', 150),
            'thumbnail'    => $entries[0]['thumbnail'],
            'duration_sec' => null,
            'allowed'      => true,
            'blocked_reason' => null,
            'blocked_message' => null,
            'types'        => [
                'video' => ['available' => false, 'options' => []],
                'audio' => ['available' => false, 'options' => []],
                'image' => ['available' => false, 'kind' => null],
                'file'  => ['available' => false, 'kind' => null, 'items' => []],
            ],
            'playlist'     => [
                'count'     => count($entries),
                'total'     => $total,
                'truncated' => ($total !== null && $total > count($entries)) || count($entries) >= $max,
                'entries'   => $entries,
            ],
            'limits'       => ['max_mb' => (int) config('uipull.max_mb', 500), 'max_minutes' => (int) config('uipull.max_minutes', 180)],
        ];
    }

    // ───────────────────────── صوت وترجمات ─────────────────────────

    /** @return list<array<string,mixed>> */
    private function audioOptions(bool $hasAudio): array
    {
        if (!$hasAudio) {
            return [];
        }
        $lossless = (array) config('uipull.audio_lossless', ['flac', 'wav']);
        $rates = array_values((array) config('uipull.audio_bitrates', [320, 192, 128, 64]));
        $out = [];
        foreach ((array) config('uipull.audio_formats', ['mp3', 'm4a']) as $fmt) {
            $ll = in_array($fmt, $lossless, true);
            $out[] = ['format' => $fmt, 'lossless' => $ll, 'bitrates' => $ll ? [] : $rates];
        }

        return $out;
    }

    /**
     * لغات الترجمة المتاحة: كل الترجمات اليدوية، والتلقائية بلغة الفيديو الأصلية بس (الترجمة الآلية لغات تانية بيحجبها يوتيوب).
     *
     * @param  array<string,mixed> $info
     * @return list<array{lang:string,name:string,auto:bool}>
     */
    private function subtitleOptions(array $info): array
    {
        if (!config('uipull.subtitles', true)) {
            return [];
        }
        $valid = static fn (string $l) => strlen($l) <= 8 && preg_match('/\A[A-Za-z]{2,3}(-[A-Za-z0-9]{2,5})?(-orig)?\z/', $l) === 1;
        $nameOf = fn ($tracks, string $fallback) => $this->clean(is_array($tracks) && isset($tracks[0]['name']) && is_string($tracks[0]['name']) ? $tracks[0]['name'] : $fallback, 60);

        $out = [];
        $seen = [];
        foreach ((array) ($info['subtitles'] ?? []) as $lang => $tracks) {
            $lang = (string) $lang;
            if ($lang === 'live_chat' || !$valid($lang) || isset($seen[$lang])) {
                continue;
            }
            $seen[$lang] = true;
            $out[] = ['lang' => $lang, 'name' => $nameOf($tracks, $lang), 'auto' => false];
            if (count($out) >= 30) {
                break;
            }
        }

        $vl = strtolower(explode('-', (string) ($info['language'] ?? ''))[0]);
        $origBases = [];
        $auto = (array) ($info['automatic_captions'] ?? []);
        foreach ($auto as $lang => $tracks) { // الأصلية (…-orig) الأول
            $lang = (string) $lang;
            if (!str_ends_with($lang, '-orig') || !$valid($lang) || isset($seen[$lang]) || count($out) >= 40) {
                continue;
            }
            $seen[$lang] = true;
            $origBases[strtolower(explode('-', $lang)[0])] = true;
            $out[] = ['lang' => $lang, 'name' => $nameOf($tracks, $lang), 'auto' => true];
        }
        foreach ($auto as $lang => $tracks) { // وبعدها اللغة نفسها لو مفيش نسخة -orig
            $lang = (string) $lang;
            $b = strtolower(explode('-', $lang)[0]);
            if (str_ends_with($lang, '-orig') || !$valid($lang) || isset($seen[$lang]) || $vl === '' || $b !== $vl || isset($origBases[$b]) || count($out) >= 40) {
                continue;
            }
            $seen[$lang] = true;
            $out[] = ['lang' => $lang, 'name' => $nameOf($tracks, $lang), 'auto' => true];
        }

        return $out;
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
            'blocked_message' => $tooBig ? 'الصورة أكبر من الحد المسموح (' . (int) config('uipull.max_mb', 500) . ' ميجابايت).' : null,
            'types'        => [
                'video' => ['available' => false, 'options' => []],
                'audio' => ['available' => false, 'options' => []],
                'image' => ['available' => true, 'kind' => 'direct', 'format' => $probe['ext'], 'approx_bytes' => $probe['bytes']],
                'file'  => ['available' => false, 'kind' => null, 'items' => []],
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
