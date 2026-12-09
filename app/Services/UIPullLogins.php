<?php

namespace App\Services;

use App\Models\UIPullSiteLogin;
use App\Models\UIPullUserLogin;
use App\Support\UIPullException;
use Illuminate\Support\Facades\Log;

/**
 * UIPull — تسجيل الدخول للمواقع اللي بتطلبه (البند: "Site logins" في Admin → UIPE Pull Control).
 *
 * الدخول الحقيقي بيتم بطريقتين، والمتاح بيعتمد على الموقع:
 *   - cookies (Netscape): الطريقة الوحيدة ليوتيوب (yt-dlp شال الدخول بيوزر/باسورد منه)، وبتشتغل مع فيسبوك وإنستجرام وتيك توك وX وفيميو.
 *   - username + password (عن طريق ملف netrc مؤقت، مش عن طريق arguments عشان الباسورد ميبانش في `ps`): للمواقع اللي yt-dlp بيدعم فيها الدخول بحساب، زي فيميو.
 *
 * الأسرار مشفّرة في الداتابيز (cast encrypted)، وبتتكتب في ملف مؤقت بصلاحيات 600 جوه مجلد 700 وقت التشغيل بس، وبتتمسح بعد ساعة كحد أقصى.
 * مفيش دالة هنا بترجّع الأسرار للـ API: summary() بترجّع معلومات وصفية بس (عدد الـ cookies، تاريخ الانتهاء...).
 *
 * حسابات المستخدمين: المستخدم يقدر يربط حسابه بنفسه من تطبيق الأندرويد (UIPullUserLogin). لما التحميل/التحليل يتشغّل لمستخدم معيّن
 * (UIPullLogins::as($uid))، حسابه هو بيتجرّب الأول، ولو مفيش بنرجع لتسجيل الدخول العام اللي الأدمن ضايفه. حساب المستخدم مبيتستخدمش أبدًا
 * لمستخدم تاني.
 */
class UIPullLogins
{
    /** cookies بتدل إن الملف فيه جلسة مسجّل دخولها فعلًا (بتتستخدم في التحذير وتاريخ الانتهاء). */
    private const AUTH_COOKIES = [
        'SAPISID', '__Secure-3PSID', '__Secure-1PSID', 'LOGIN_INFO', 'sessionid', 'c_user', 'xs', 'auth_token', 'ct0', 'sid_tt', 'vimeo',
    ];

    /** @var list<UIPullSiteLogin>|null */
    private static ?array $memo = null;
    private static int $memoAt = 0;

    /** المستخدم اللي التشغيل الحالي بتاعه (null = بدون حساب شخصي). بيتظبط من الكنترولر / الـ job وبيتصفّر بعد كده. */
    private static ?int $uid = null;

    public static function as(?int $uid): void
    {
        self::$uid = $uid !== null && $uid > 0 ? $uid : null;
    }

    /** حساب المستخدم الشخصي المناسب للـ host (لو فيه). */
    private static function userLogin(string $host): ?UIPullUserLogin
    {
        if (self::$uid === null) {
            return null;
        }
        try {
            $rows = UIPullUserLogin::query()->where('user_id', self::$uid)->where('enabled', true)->get();
        } catch (\Throwable $e) {
            return null; // الجدول لسه مش موجود (migration مشتغلتش)
        }
        foreach ($rows as $l) {
            if ($l->matchesHost($host) && trim((string) $l->cookies) !== '') {
                return $l;
            }
        }

        return null;
    }

    /**
     * بيتضاف لمفتاح كاش التحليل: لو المستخدم ده ليه حساب شخصي للـ host، نتيجة التحليل خاصة بيه (فيديو خاص / بعمر محدد) ومبتتشاركش.
     */
    public static function scopeFor(string $host): string
    {
        $u = self::userLogin(strtolower(trim($host)));

        return $u ? ':u' . $u->id : '';
    }

    // ───────────────────────── البحث ─────────────────────────

    public static function flush(): void
    {
        self::$memo = null;
        self::$memoAt = 0;
    }

    /** حساب المستخدم الشخصي الأول، وبعده أول تسجيل دخول عام مفعّل ودومينه يطابق الـ host (وفيه cookies أو حساب). */
    public static function forHost(string $host): UIPullSiteLogin|UIPullUserLogin|null
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return null;
        }
        if (($u = self::userLogin($host)) !== null) {
            return $u;
        }
        if (self::$memo === null || (time() - self::$memoAt) > 5) {
            try {
                self::$memo = UIPullSiteLogin::query()->where('enabled', true)->orderBy('id')->get()->all();
            } catch (\Throwable $e) {
                self::$memo = []; // الجدول لسه مش موجود (migration مشتغلتش) -> من غير تسجيل دخول.
            }
            self::$memoAt = time();
        }
        foreach (self::$memo as $l) {
            if ($l->matchesHost($host) && (trim((string) $l->cookies) !== '' || ((string) $l->username !== '' && (string) $l->password !== ''))) {
                return $l;
            }
        }

        return null;
    }

    // ───────────────────────── التشغيل ─────────────────────────

    /**
     * arguments yt-dlp الخاصة بتسجيل الدخول للـ host ده (مصفوفة فاضية لو مفيش).
     *
     * @return list<string>
     */
    public function authArgs(string $host): array
    {
        $l = self::forHost($host);
        if ($l === null) {
            return [];
        }
        $args = [];
        $cookies = trim((string) $l->cookies);
        if ($cookies !== '') {
            $f = $this->tmpFile('c', $cookies . "\n", ($l instanceof UIPullUserLogin ? 'u' : '') . (int) $l->id . '-' . time());
            if ($f === null) {
                // قبل كده كان بيكمّل من غير cookies بصمت فيوتيوب يرد "not a bot": غالبًا الـ queue worker شغال بمستخدم غير اللي أنشأ مجلد الأسرار.
                throw new UIPullException('تعذّر تجهيز ملف تسجيل الدخول المؤقت على السيرفر (صلاحيات مجلد UIPull). شغّل الـ queue worker بنفس مستخدم الويب (www-data) وبلّغ الإدارة.', 'tool_missing', 503);
            }
            array_push($args, '--cookies', $f);
        }
        $user = (string) $l->username;
        $pass = (string) $l->password;
        $machine = strtolower(trim((string) $l->extractor));
        if ($user !== '' && $pass !== '' && preg_match('/\A[a-z0-9_]{2,40}\z/', $machine) === 1) {
            $q = static fn (string $v) => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
            $f = $this->tmpFile('n', 'machine ' . $machine . ' login ' . $q($user) . ' password ' . $q($pass) . "\n");
            if ($f !== null) {
                array_push($args, '--netrc', '--netrc-location', $f);
            }
        }

        return $args;
    }

    /**
     * يمسح ملفات الأسرار المؤقتة اللي اتبنت لتشغيل واحد (بعد ما yt-dlp يخلّص).
     * مبيلمسش أي ملف برّه مجلد الأسرار (فمستحيل يمسح ملف cookies الأصلي).
     *
     * @param list<string> $argv
     */
    public static function wipe(array $argv): void
    {
        $dirs = array_map(static fn (string $d) => $d . '/', self::secretDirs());
        foreach ($argv as $i => $a) {
            $prev = $i > 0 ? ($argv[$i - 1] ?? '') : '';
            $inSecrets = false;
            if (is_string($a)) {
                foreach ($dirs as $dir) {
                    if (str_starts_with($a, $dir)) {
                        $inSecrets = true;
                        break;
                    }
                }
            }
            if ($inSecrets && in_array($prev, ['--cookies', '--netrc-location'], true) && !str_contains($a, '..')) {
                if ($prev === '--cookies') {
                    self::persistRefreshed($a);
                }
                @unlink($a);
            }
        }
    }

    /**
     * yt-dlp بيحدّث التوكنز في ملف الـ cookies وهو بيقفل (يوتيوب بيدوّرها: SIDCC / __Secure-*PSIDCC...). لو النسخة المحدّثة اتمسحت
     * مع الملف المؤقت، النسخة المحفوظة بتبطل بعد أول استخدام ("Sign in to confirm you're not a bot"). فهنا بنرجّعها للـ DB (مشفّرة).
     * أمان: لازم تكون فيها جلسة فعلية، ومبنكتبش فوق تعديل أحدث (الأدمن أو تشغيل خلّص قبلنا)، وأي خطأ مبيكسرش التحميل.
     */
    private static function persistRefreshed(string $path): void
    {
        try {
            if (!preg_match('~/c-(u?)(\d+)-(\d+)-[0-9a-f]{16}\.txt\z~', $path, $m) || !is_file($path)) {
                return;
            }
            $raw = (string) @file_get_contents($path);
            if ($raw === '' || strlen($raw) > 2 * 1048576) {
                return;
            }
            $l = $m[1] === 'u' ? UIPullUserLogin::query()->find((int) $m[2]) : UIPullSiteLogin::query()->find((int) $m[2]);
            if (!$l) {
                return;
            }
            if ($l->updated_at !== null && $l->updated_at->getTimestamp() > (int) $m[3]) {
                return; // اتعدّل بعد ما التشغيل ده بدأ: النسخة دي أقدم
            }
            $p = self::parseCookies($raw, $l->domainList());
            if (!$p['ok'] || !$p['has_session']) {
                return; // مبنستبدلش بنسخة أسوأ
            }
            $cur = self::parseCookies((string) $l->cookies, $l->domainList());
            if ($cur['ok'] && $cur['text'] === $p['text']) {
                return;
            }
            $l->cookies = $p['text'];
            $l->save();
            self::flush();
        } catch (\Throwable $e) {
            Log::warning('uipull: cookie write-back failed', ['err' => substr($e->getMessage(), 0, 200)]);
        }
    }

    /** يكتب محتوى سري في ملف مؤقت (600) ويمسح القديم. بيرجّع المسار أو null. */
    private function tmpFile(string $prefix, string $content, string $tag = ''): ?string
    {
        // بنجرّب المجلد الأساسي الأول، ولو الـ worker مش قادر يكتب فيه (مجلد اتعمل بمستخدم تاني) بنكمّل بمجلد احتياطي بتاعه هو.
        foreach (self::secretDirs() as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
                continue;
            }
            if (!is_writable($dir)) {
                continue;
            }
            @chmod($dir, 0700);
            foreach (glob($dir . '/[cn]-*.txt') ?: [] as $old) {
                if (@filemtime($old) < time() - 3600) {
                    @unlink($old);
                }
            }
            $path = $dir . '/' . $prefix . '-' . ($tag !== '' ? $tag . '-' : '') . bin2hex(random_bytes(8)) . '.txt';
            $mask = umask(0177);
            $ok = @file_put_contents($path, $content, LOCK_EX);
            umask($mask);
            if ($ok === false) {
                continue;
            }
            @chmod($path, 0600);

            return $path;
        }
        Log::warning('uipull: cannot write secrets tmp file (no writable dir)', ['user' => function_exists('posix_geteuid') ? posix_geteuid() : get_current_user()]);

        return null;
    }

    /**
     * مجلدات الأسرار المؤقتة بالترتيب: الأساسي (UIPULL_TMP_DIR/.cookies) ثم احتياطي خاص بمستخدم العملية الحالية.
     *
     * @return list<string>
     */
    private static function secretDirs(): array
    {
        $uid = function_exists('posix_geteuid') ? (string) posix_geteuid() : substr(md5((string) get_current_user()), 0, 8);

        return [
            rtrim((string) config('uipull.tmp_dir'), '/') . '/.cookies',
            rtrim(sys_get_temp_dir(), '/') . '/uipull-cookies-' . $uid,
        ];
    }

    // ───────────────────────── فحص ملف cookies ─────────────────────────

    /**
     * Netscape cookies: بيشيل أي سطر غلط أو منتهي أو لدومين ملوش علاقة (خصوصية: مبنحفظش cookies مواقع تانية).
     *
     * @param  list<string> $loginDomains دومينات التسجيل (youtube.com,...)؛ فاضي = أي دومين.
     * @return array{ok:bool,text:string,count:int,domains:list<string>,expires_at:?int,has_session:bool,expired:int,dropped:int,error:?string}
     */
    public static function parseCookies(string $raw, array $loginDomains = []): array
    {
        $out = ['ok' => false, 'text' => '', 'count' => 0, 'domains' => [], 'expires_at' => null, 'has_session' => false, 'expired' => 0, 'dropped' => 0, 'error' => null];
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        if (trim($raw) === '' || str_contains($raw, "\0")) {
            $out['error'] = 'empty';

            return $out;
        }
        $allowed = self::allowedDomains($loginDomains);
        $keep = ['# Netscape HTTP Cookie File'];
        $domains = [];
        $authExp = null;
        $anyExp = null;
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
            $dom = ltrim(strtolower((string) preg_replace('/^HttpOnly_/', '', $f[0])), '.');
            if ($dom === '' || !preg_match('/\A[a-z0-9.\-]+\z/', $dom)) {
                continue;
            }
            if ($allowed !== [] && !self::domainAllowed($dom, $allowed)) {
                $out['dropped']++;

                continue;
            }
            $exp = (int) $f[4];
            if ($exp > 0 && $exp < $now) {
                $out['expired']++;

                continue;
            }
            $keep[] = $line;
            $domains[$dom] = true;
            if ($exp > 0) {
                $anyExp = $anyExp === null ? $exp : min($anyExp, $exp);
            }
            if (in_array($f[5], self::AUTH_COOKIES, true)) {
                $out['has_session'] = true;
                if ($exp > 0) {
                    $authExp = $authExp === null ? $exp : min($authExp, $exp);
                }
            }
        }
        if (count($keep) <= 1) {
            $out['error'] = 'no_valid';

            return $out;
        }
        $out['ok'] = true;
        $out['text'] = implode("\n", $keep);
        $out['count'] = count($keep) - 1;
        $out['domains'] = array_keys($domains);
        $out['expires_at'] = $authExp ?? $anyExp;

        return $out;
    }

    /** @param list<string> $loginDomains
     *  @return list<string> */
    private static function allowedDomains(array $loginDomains): array
    {
        $loginDomains = array_values(array_filter(array_map(static fn ($d) => strtolower(trim($d)), $loginDomains)));
        if ($loginDomains === []) {
            return [];
        }
        $extra = [];
        foreach ($loginDomains as $d) {
            if ($d === 'youtube.com' || $d === 'youtu.be' || str_ends_with($d, '.youtube.com')) {
                // دخول يوتيوب بيعتمد على cookies جوجل كمان.
                array_push($extra, 'google.com', 'youtube.com', 'googlevideo.com', 'ytimg.com');
            }
            if ($d === 'x.com' || $d === 'twitter.com') {
                array_push($extra, 'x.com', 'twitter.com');
            }
        }

        return array_values(array_unique(array_merge($loginDomains, $extra)));
    }

    /** @param list<string> $allowed */
    private static function domainAllowed(string $dom, array $allowed): bool
    {
        foreach ($allowed as $a) {
            if ($dom === $a || str_ends_with($dom, '.' . $a)) {
                return true;
            }
        }

        return false;
    }

    // ───────────────────────── وصف بدون أسرار ─────────────────────────

    /** @return array<string,mixed> معلومات وصفية بس — مفيش cookies ولا باسورد. */
    public function summary(UIPullSiteLogin $l): array
    {
        $c = trim((string) $l->cookies);
        $p = $c !== '' ? self::parseCookies($c) : null;

        return [
            'id'            => (int) $l->id,
            'name'          => (string) $l->name,
            'domains'       => $l->domainList(),
            'extractor'     => (string) ($l->extractor ?? ''),
            'enabled'       => (bool) $l->enabled,
            'has_cookies'   => $p !== null && $p['ok'],
            'cookie_count'  => $p['count'] ?? 0,
            'has_session'   => $p['has_session'] ?? false,
            'expires_at'    => isset($p['expires_at']) && $p['expires_at'] ? date('c', (int) $p['expires_at']) : null,
            'username'      => (string) ($l->username ?? ''),
            'has_password'  => trim((string) $l->password) !== '',
            'last_ok_at'    => $l->last_ok_at?->toIso8601String(),
            'last_fail_at'  => $l->last_fail_at?->toIso8601String(),
            'last_error'    => (string) ($l->last_error ?? ''),
            'updated_at'    => $l->updated_at?->toIso8601String(),
        ];
    }

    // ───────────────────────── نتيجة الاستخدام ─────────────────────────

    public static function markOk(string $host): void
    {
        $l = self::forHost($host);
        if ($l === null || ($l->last_ok_at && $l->last_ok_at->gt(now()->subMinutes(5)) && !$l->last_error)) {
            return;
        }
        try {
            $l->forceFill(['last_ok_at' => now(), 'last_error' => null])->saveQuietly();
        } catch (\Throwable $e) {
            // مش مهم.
        }
    }

    public static function markFail(string $host, string $raw): void
    {
        $l = self::forHost($host);
        if ($l === null) {
            return;
        }
        try {
            $l->forceFill(['last_fail_at' => now(), 'last_error' => mb_substr($raw, 0, 250)])->saveQuietly();
        } catch (\Throwable $e) {
            // مش مهم.
        }
    }
}
