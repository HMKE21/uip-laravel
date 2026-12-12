<?php

namespace App\Services;

use App\Models\RefreshToken;
use App\Support\AuthCookies;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * تسجيل الجلسات الحقيقية في `user_sessions` — كانت مش بتتكتب خالص، فصفحة
 * Sessions في بورتال الأمان كانت فاضية.
 *
 * الجلسة = سلسلة refresh tokens لجهاز واحد. session_token = sha256 لـ refresh
 * token الحالي (بيتبدّل مع كل rotation)، والـ access token بيشيل claim
 * `sid` = id الصف، فالـ middleware يقدر يتأكد إن الجلسة لسه شغالة وبالتالي
 * الـ Revoke بيطرد المستخدم فعلًا (مش بس يغيّر علامة في الجدول).
 */
class UserSessionService
{
    private const TOUCH_EVERY_SECONDS = 60;

    public function __construct(
        private GeoIpService $geo,
        private SecurityAlertService $alerts
    ) {
    }

    /** يفتح جلسة جديدة بعد تسجيل دخول ناجح. @return int session id */
    public function start(int $userId, string $rawRefresh, int $refreshTtlSeconds, ?string $role = null): int
    {
        $request = request();
        $ip = $request?->ip();
        $ua = (string) ($request?->userAgent() ?? '');
        $location = $this->locationLabel($ip);
        // دخول بـ QR: الجهاز الجديد مربوط (ثانوي) ومينفعش يطرد الأجهزة العادية/الأساسية عشان ياخد مكانها.
        $isQr = $request?->attributes->get('uip_login_method') === 'qr';

        // Concurrent session limit (Security > Policies > Sessions): لو مفعّل
        // بنفضّي مكان بإلغاء أقدم الجلسات قبل فتح الجديدة. أي فشل هنا ميمنعش
        // الـ login.
        try {
            app(SessionPolicyService::class)->enforceConcurrentLimit($userId, $isQr);
        } catch (\Throwable $e) {
            Log::warning('Concurrent session limit check failed: ' . $e->getMessage());
        }

        // حد الأجهزة (Admin > Platform Policy > Devices per account): نفس المتصفح بيستبدل جلسته القديمة،
        // ولو وصلنا للحد أقدم جهاز بيتسجّل منه خروج عشان الجديد ياخد مكانه. أي فشل هنا ميمنعش الـ login.
        try {
            $this->enforceDeviceLimit($userId, $role, $isQr);
        } catch (\Throwable $e) {
            Log::warning('Device limit enforcement failed: ' . $e->getMessage());
        }

        $row = [
            'user_id'          => $userId,
            'session_token'    => hash('sha256', $rawRefresh),
            'ip_address'       => $ip,
            'user_agent'       => $ua !== '' ? mb_substr($ua, 0, 255) : null,
            'device_label'     => $this->deviceLabel($ua),
            'location_label'   => $location,
            'is_active'        => 1,
            'last_activity_at' => now(),
            'created_at'       => now(),
            'expires_at'       => now()->addSeconds($refreshTtlSeconds),
        ];
        // بصمة المتصفح (لو الـ migration اتنفّذت): بتتحط في الرد كوكي uip_did عن طريق AuthCookies::attach.
        if ($request && $this->hasDeviceColumn()) {
            $row['device_hash'] = hash('sha256', AuthCookies::deviceId($request, true));
        }
        // نفس المتصفح رجع يدخل: الاسم اللي سمّاه صاحب الحساب وتفاصيل الجهاز بتفضل زي ما هي (مش بتتصفّر مع كل جلسة جديدة).
        try {
            if (!empty($row['device_hash']) && $this->hasDetailColumns()) {
                $prev = DB::table('user_sessions')->where('user_id', $userId)->where('device_hash', $row['device_hash'])
                    ->orderByDesc('id')->first(['device_name', 'device_model', 'os_label', 'browser_label']);
                if ($prev) {
                    foreach (['device_name', 'device_model', 'os_label', 'browser_label'] as $c) {
                        if (!empty($prev->{$c})) {
                            $row[$c] = $prev->{$c};
                        }
                    }
                }
            }
        } catch (\Throwable) {
            // مش مهم: الدخول لازم يكمّل
        }
        // دخول بـ QR: الاسم اللي اختاره صاحب الحساب للجهاز على الجهاز الأساسي بيغلب أي اسم قديم.
        try {
            $qrName = $request?->attributes->get('uip_qr_device_name');
            if (is_string($qrName) && $qrName !== '' && $this->hasDetailColumns()) {
                $row['device_name'] = mb_substr($qrName, 0, 60);
            }
        } catch (\Throwable) {
            // مش مهم: الدخول لازم يكمّل
        }
        // الجلسة دي اتفتحت بالدخول بـ QR؟ (بيتعلّم من QrLoginController::verify) — بيظهر في "الأجهزة المربوطة بـ QR".
        try {
            if ($request?->attributes->get('uip_login_method') === 'qr' && $this->hasLoginMethodColumn()) {
                $row['login_method'] = 'qr';
            }
        } catch (\Throwable) {
            // مش مهم: الدخول لازم يكمّل
        }
        // الجهاز الأساسي اللي وافق على الربط (من QrLoginController::verify): بيتسجّل عشان "اقفل الأجهزة المربوطة لما الأساسي يخرج".
        try {
            $primary = (int) ($request?->attributes->get('uip_qr_primary_session') ?? 0);
            if ($primary > 0 && $this->hasLinkedFromColumn()) {
                $row['linked_from_session_id'] = $primary;
            }
        } catch (\Throwable) {
            // مش مهم: الدخول لازم يكمّل
        }
        // "جهاز جديد" = بصمة المتصفح دي عمرها ما ظهرت على الحساب قبل كده (لازم يكون فيه سجل سابق، عشان أول دخول مايتحسبش).
        $newDevice = false;
        try {
            if (!empty($row['device_hash'])) {
                $hist = DB::table('user_sessions')->where('user_id', $userId);
                $newDevice = (clone $hist)->exists() && !(clone $hist)->where('device_hash', $row['device_hash'])->exists();
            }
        } catch (\Throwable $e) {
            $newDevice = false;
        }
        $id = (int) DB::table('user_sessions')->insertGetId($row);

        if ($newDevice) {
            try {
                if (!empty(app(DesktopSecurityService::class)->get($userId)['alertNewDevice'])) {
                    $what = trim(($row['device_label'] ?? 'Unknown device') . ($location ? ' — ' . $location : ''));
                    app(NotificationService::class)->notify(
                        $userId,
                        'security_new_device',
                        'New device signed in to your account / دخول من جهاز جديد',
                        $what . '. If this was not you, open Settings > Security & devices on your desktop and sign it out. / إذا لم تكن أنت، فافتح الإعدادات > الأمان والأجهزة وسجّل خروجه.',
                        null,
                        'high'
                    );
                }
            } catch (\Throwable $e) {
                Log::warning('New-device notification failed: ' . $e->getMessage());
            }
        }

        try {
            $email = (string) DB::table('users')->where('id', $userId)->value('email');
            $this->alerts->newSession($userId, $email, $ip, $location, $id, $row['device_hash'] ?? null);
        } catch (\Throwable $e) {
            Log::warning('Session alert check failed: ' . $e->getMessage());
        }

        return $id;
    }

    /** بصمة جهاز الطلب الحالي (من غير ما نطلّع واحدة جديدة)، أو null. */
    private function currentDeviceHash(): ?string
    {
        $request = request();
        if (!$request || !$this->hasDeviceColumn()) {
            return null;
        }
        $id = AuthCookies::deviceId($request, false);

        return $id !== '' ? hash('sha256', $id) : null;
    }

    /** الـ migration بتاعة device_hash ممكن تتأخر عن الكود: من غيرها الـ login لازم يفضل شغال. */
    private function hasDeviceColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = Schema::hasColumn('user_sessions', 'device_hash');
            } catch (\Throwable) {
                $has = false;
            }
        }
        return $has;
    }

    /** المدة (ثواني) اللي الجلسة بتفضل "حية" بعد آخر نبضة (للعرض بس — مبقتش بتمنع دخول). */
    public function liveSeconds(): int
    {
        return max(30, (int) \App\Support\PlatformPolicy::value('session_live_seconds'));
    }

    /**
     * حد الأجهزة الفعلي = الأشد بين سياسة المنصة (حسب الدور) واختيار صاحب الحساب في إعدادات الأمان.
     * 0 = مفيش حد. صاحب الحساب يقدر يشدّد بس، مش يفتح أكتر من اللي الأدمن سامح بيه.
     */
    public function effectiveDeviceLimit(int $userId, ?string $role = null): int
    {
        $platform = \App\Support\PlatformPolicy::deviceLimitFor($role ?? app(RoleService::class)->primaryRoleFor($userId));
        $own = (int) app(DesktopSecurityService::class)->cached($userId)['maxDevices'];

        return DesktopSecurityService::stricter($platform, $own);
    }

    /**
     * الأجهزة اللي الحساب مسجّل دخول عليها دلوقتي (جلسة نشطة غير منتهية)، الأحدث نشاطًا الأول.
     * الجهاز = بصمة المتصفح؛ جلسة من غير بصمة (قديمة) بتتحسب جهاز لوحدها.
     * كل عنصر: ['key', 'session_ids' => [...], 'device_hash', 'device_label', 'location_label', 'last_activity_at'].
     *
     * @return array<int,array<string,mixed>>
     */
    public function activeDevices(int $userId): array
    {
        $cols = ['id', 'device_label', 'location_label', 'last_activity_at'];
        if ($this->hasDeviceColumn()) {
            $cols[] = 'device_hash';
        }
        $rows = DB::table('user_sessions')
            ->where('user_id', $userId)
            ->where('is_active', 1)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderByDesc('last_activity_at')
            ->orderByDesc('id')
            ->get($cols);

        $devices = [];
        foreach ($rows as $r) {
            $hash = $r->device_hash ?? null;
            $key = $hash ? 'd:' . $hash : 's:' . $r->id;
            if (!isset($devices[$key])) {
                $devices[$key] = [
                    'key'              => $key,
                    'session_ids'      => [],
                    'device_hash'      => $hash ?: null,
                    'device_label'     => $r->device_label,
                    'location_label'   => $r->location_label,
                    'last_activity_at' => $r->last_activity_at,
                ];
            }
            $devices[$key]['session_ids'][] = (int) $r->id;
        }

        return array_values($devices);
    }

    /**
     * يطبّق حد الأجهزة قبل فتح جلسة جديدة:
     *  1) أي جلسة قديمة لنفس المتصفح بتتقفل (نفس الجهاز ميتحسبش مرتين).
     *  2) لو الحد (حسب دور الحساب) > 0 والأجهزة التانية وصلت له، أقدم الأجهزة نشاطًا بتتسجّل خروج
     *     عشان يفضل مكان للجهاز الجديد. الحد 0 = مفيش حد.
     *
     *  3) $onlyLinked (الجلسة الجديدة بـ QR): بنشيل أجهزة الـ QR القديمة بس، ومبنمسش أي جهاز عادي/أساسي أبدًا.
     *
     * @return int عدد الجلسات اللي اتقفلت
     */
    public function enforceDeviceLimit(int $userId, ?string $role = null, bool $onlyLinked = false): int
    {
        $ended = 0;
        $mine = $this->currentDeviceHash();
        $others = [];
        foreach ($this->activeDevices($userId) as $d) {
            if ($onlyLinked && !$this->allQrSessions($d['session_ids'])) {
                continue; // جهاز عادي/أساسي: محمي من الطرد بدخول QR (مش بيتحسب من اللي يتشال)
            }
            if ($mine !== null && $d['device_hash'] === $mine) {
                foreach ($d['session_ids'] as $sid) {
                    $ended += $this->end($sid, 'same_device_relogin') ? 1 : 0;
                }
                continue;
            }
            $others[] = $d;
        }

        $limit = $this->effectiveDeviceLimit($userId, $role);
        if ($limit < 1) {
            return $ended;
        }
        $excess = count($others) - ($limit - 1); // نسيب مكان للجهاز الجديد
        if ($excess > 0) {
            // $others مترتبة من الأحدث للأقدم: بنشيل من الآخر.
            foreach (array_slice($others, -$excess) as $d) {
                foreach ($d['session_ids'] as $sid) {
                    $ended += $this->end($sid, 'device_limit') ? 1 : 0;
                }
            }
        }

        return $ended;
    }

    /**
     * لو الدخول الجديد لازم يتمنع (وضع "منع الدخول الجديد" + الحساب وصل لحد الأجهزة) يرجّع [message, data]،
     * وإلا null. بيتنادى بعد التأكد من كلمة السر عشان محدش يعرف حالة حساب مش بتاعه.
     */
    public function loginBlock(int $userId, string $locale, ?string $role = null): ?array
    {
        $mine = app(DesktopSecurityService::class)->cached($userId);
        // "منع الدخول الجديد": بقرار الأدمن (كل الحسابات) أو بقرار صاحب الحساب نفسه (من إعدادات الأمان).
        $blocks = \App\Support\PlatformPolicy::deviceMode() === 'block'
            || ($mine['deviceOverflow'] === 'block' && (int) $mine['maxDevices'] > 0);
        if (!$blocks) {
            return null;
        }
        $limit = $this->effectiveDeviceLimit($userId, $role);
        if ($limit < 1) {
            return null;
        }
        $mine = $this->currentDeviceHash();
        // نفس المتصفح اللي عنده جلسة (رجع بعد مسح الدخول محليًا مثلًا) مش "جهاز جديد": start() بيستبدل جلسته.
        $others = array_values(array_filter($this->activeDevices($userId), fn ($d) => $mine === null || $d['device_hash'] !== $mine));
        if (count($others) < $limit) {
            return null;
        }

        $message = $locale === 'ar'
            ? "وصل هذا الحساب إلى الحد الأقصى من الأجهزة ({$limit}). سجّل الخروج من أحد الأجهزة المفتوحة أولًا ثم حاول مرة أخرى."
            : "This account has reached its device limit ({$limit}). Sign out of one of the open devices first, then try again.";

        // takeover_token: يثبت إن كلمة السر اتكتبت صح، وبيفتح مسار "مش أنا" (OTP) ومسار "سجّل خروج من جهاز".
        $takeover = \App\Services\UipJwtService::encode(['typ' => 'session_takeover', 'sub' => $userId], 900);

        return [$message, [
            'code'           => 'account_in_use',
            'reason'         => 'device_limit',
            'device_limit'   => $limit,
            'devices'        => array_map(fn ($d) => [
                'id'               => $d['session_ids'][0],
                'device_label'     => $d['device_label'],
                'location_label'   => $d['location_label'],
                'last_activity_at' => $d['last_activity_at'],
            ], $others),
            'takeover_token' => $takeover,
        ]];
    }

    /** نبضة: الجلسة لسه مفتوحة (بتحدّث "آخر نشاط" اللي بيظهر في قائمة الأجهزة). */
    public function heartbeat(int $sessionId): void
    {
        // كان بيكتب في الداتابيز مع كل poll لكل مستخدم؛ دلوقتي مرة كل 30 ثانية لكل جلسة (touch() بيعمل نفس الحاجة كل 60ث).
        if (!Cache::add('sess:hb:' . $sessionId, 1, 30)) {
            return;
        }
        DB::table('user_sessions')->where('id', $sessionId)->where('is_active', 1)->update(['last_activity_at' => now()]);
    }

    /**
     * كان بيقصّر عمر الجلسة لما المتصفح يتقفل. دلوقتي الدخول دايم (زي فيسبوك): قفل المتصفح أو التبويب
     * مبيسجّلش خروج ومبيحرّرش الحساب — الطريق الوحيد للخروج هو تسجيل خروج صريح أو إلغاء الجهاز أو حد الأجهزة.
     * فضلت الدالة (من غير أثر) عشان نسخ الفرونت القديمة اللي لسه بتناديها متفضلش تعمل 404.
     */
    public function release(int $sessionId): void
    {
    }

    /** يقفل كل جلسات المستخدم النشطة (غير الاستثناء) — بيتنادى لما جلسة جديدة بتتفتح. */
    public function endOthers(int $userId, string $reason, ?int $exceptId = null): void
    {
        $ids = DB::table('user_sessions')->where('user_id', $userId)->where('is_active', 1)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->pluck('id')->all();
        foreach ($ids as $id) {
            $this->end((int) $id, $reason);
        }
    }

    /** Refresh: نفس الجلسة، refresh token جديد. */
    public function rotate(int $sessionId, string $newRawRefresh, int $refreshTtlSeconds): void
    {
        $update = [
            'session_token'    => hash('sha256', $newRawRefresh),
            'last_activity_at' => now(),
            'expires_at'       => now()->addSeconds($refreshTtlSeconds),
        ];
        // التوكن السابق بيفضل مقبول لمدة ROTATION_GRACE_SECONDS (رد ضاع في الشبكة) — شوف findByPrevHash().
        if ($this->hasPrevTokenColumn()) {
            $update['prev_token_hash'] = DB::table('user_sessions')->where('id', $sessionId)->value('session_token');
            $update['rotated_at'] = now();
        }
        DB::table('user_sessions')->where('id', $sessionId)->update($update);
    }

    /** كام ثانية بعد التبديل التوكن القديم لسه ينفع (بيحمي من ضياع رد الـ refresh من غير ما نفتح باب سرقة). */
    public const ROTATION_GRACE_SECONDS = 60;

    /** الجلسة النشطة اللي التوكن ده كان توكنها وبُدّل من أقل من دقيقة، أو null. */
    public function findByPrevHash(string $hash): ?object
    {
        if (!$this->hasPrevTokenColumn()) {
            return null;
        }
        return DB::table('user_sessions')
            ->where('prev_token_hash', $hash)
            ->where('is_active', 1)
            ->where('rotated_at', '>=', now()->subSeconds(self::ROTATION_GRACE_SECONDS))
            ->first() ?: null;
    }

    /** الجلسة صاحبة التوكن ده سواء حالي أو قديم (اتبدّل) — من غير مهلة. بتتستخدم في كشف إعادة استخدام التوكن. */
    public function findByAnyHash(string $hash): ?object
    {
        $q = DB::table('user_sessions')->where(function ($w) use ($hash) {
            $w->where('session_token', $hash);
            if ($this->hasPrevTokenColumn()) {
                $w->orWhere('prev_token_hash', $hash);
            }
        });

        return $q->orderByDesc('id')->first() ?: null;
    }

    private function hasPrevTokenColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = Schema::hasColumn('user_sessions', 'prev_token_hash');
            } catch (\Throwable) {
                $has = false;
            }
        }
        return $has;
    }

    public function findByRefreshHash(string $hash): ?object
    {
        return DB::table('user_sessions')->where('session_token', $hash)->first() ?: null;
    }

    /** هل الجلسة فضلت من غير أي نشاط أكتر من المدة المسموحة في Security > Policies > Sessions؟ */
    public function idleExpired(?object $row): bool
    {
        if (!$row || empty($row->last_activity_at)) {
            return false;
        }
        $limit = app(SessionPolicyService::class)->idleTimeoutSeconds();
        // خروج تلقائي اختاره صاحب الحساب (إعدادات الأمان): الأشد يكسب، وبيشتغل حتى مع "دخول دائم" بتاع المنصة.
        if (!empty($row->user_id)) {
            $own = (int) app(DesktopSecurityService::class)->cached((int) $row->user_id)['autoLogoutMinutes'] * 60;
            $limit = DesktopSecurityService::stricter($limit, $own);
        }
        if ($limit <= 0) {
            return false;
        }
        $last = strtotime((string) $row->last_activity_at);
        return $last !== false && (time() - $last) > $limit;
    }

    /** مدة كاش صف الجلسة (ثواني). الإلغاء (end/endAllForUser) بيمسحه فورًا؛ أي تغيير تاني بيبان خلال المدة دي. */
    private const ACTIVE_CACHE_SECONDS = 10;

    /** هل الجلسة لسه شغالة؟ التوكنات القديمة (من غير sid) بتعدّي. */
    public function isActive(?int $sessionId): bool
    {
        if (!$sessionId) {
            return true;
        }
        $cacheKey = 'sess:row:' . $sessionId;
        try {
            $arr = Cache::remember($cacheKey, self::ACTIVE_CACHE_SECONDS, function () use ($sessionId) {
                $r = DB::table('user_sessions')->where('id', $sessionId)->first($this->activeColumns());
                return $r ? (array) $r : false;
            });
        } catch (\Throwable $e) {
            $r = DB::table('user_sessions')->where('id', $sessionId)->first($this->activeColumns());
            $arr = $r ? (array) $r : false;
        }
        if (!$arr) {
            return false;
        }
        $row = (object) $arr;
        if (!(bool) $row->is_active || ($row->expires_at && strtotime((string) $row->expires_at) <= time())) {
            return false;
        }
        // خمول: الجلسة بتتقفل فعليًا (is_active=0 + revoke للـ refresh token) مش بس بترفض الطلب ده.
        if ($this->idleExpired($row)) {
            $this->end($sessionId, 'idle_timeout');
            return false;
        }
        // جهاز مربوط بـ QR عدّى العمر الأقصى اللي حدده الأدمن (Platform Policy → QR sign-in).
        if ($this->linkedExpired($row)) {
            $this->end($sessionId, 'qr_session_expired');
            return false;
        }
        return true;
    }

    /** @return string[] */
    private function activeColumns(): array
    {
        $cols = ['user_id', 'is_active', 'expires_at', 'last_activity_at', 'created_at'];
        if ($this->hasLoginMethodColumn()) {
            $cols[] = 'login_method';
        }
        return $cols;
    }

    /** الجلسة دي اتفتحت بالدخول بـ QR؟ (جهاز مربوط مينفعش يربط أجهزة تانية). لو مش قادرين نعرف: false (الدخول العادي مبيتأثرش). */
    public function isQrLinked(?int $sessionId): bool
    {
        if (!$sessionId || !$this->hasLoginMethodColumn()) {
            return false;
        }
        try {
            return DB::table('user_sessions')->where('id', $sessionId)->value('login_method') === 'qr';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * زي isQrLinked بس fail-closed: لو القراءة فشلت (والعمود موجود) بنعتبر الجلسة مربوطة وبنرفض.
     * بيتستخدم في بوابة الأفعال الحساسة (UipPrimaryDeviceMiddleware) عشان خطأ مؤقت ميفتحش الثغرة.
     */
    public function isQrLinkedStrict(?int $sessionId): bool
    {
        if (!$sessionId || !$this->hasLoginMethodColumn()) {
            return false;
        }
        try {
            return DB::table('user_sessions')->where('id', $sessionId)->value('login_method') === 'qr';
        } catch (\Throwable $e) {
            Log::warning('Linked-device check failed (refusing): ' . $e->getMessage());
            return true;
        }
    }

    /** كل الجلسات دي اتفتحت بـ QR؟ (جلسة واحدة عادية = الجهاز عادي/أساسي). من غير عمود login_method: false. */
    private function allQrSessions(array $ids): bool
    {
        if (!$ids || !$this->hasLoginMethodColumn()) {
            return false;
        }
        try {
            return !DB::table('user_sessions')->whereIn('id', $ids)
                ->where(function ($q) {
                    $q->whereNull('login_method')->orWhere('login_method', '!=', 'qr');
                })->exists();
        } catch (\Throwable) {
            return false; // مش قادرين نتأكد: نحميه (مش هيتشال)
        }
    }

    /**
     * "جهاز أساسي واحد" (AccountAccessPolicyService): الجهاز الأساسي = جهاز مسجّل دخول عادي (مش مربوط بـ QR) وجلسته لسه شغّالة فعلًا
     * (isActive بيراعي الخمول/الانتهاء). primaryDeviceOther بيستثني متصفح الطلب الحالي (نفس الجهاز بيرجع يدخل عادي)،
     * و primaryDeviceAny بيرجّعه حتى لو هو الجهاز الحالي (للعرض في الإعدادات).
     *
     * @return array<string,mixed>|null عنصر من activeDevices أو null
     */
    public function primaryDeviceOther(int $userId): ?array
    {
        return $this->findPrimaryDevice($userId, true);
    }

    public function primaryDeviceAny(int $userId): ?array
    {
        return $this->findPrimaryDevice($userId, false);
    }

    private function findPrimaryDevice(int $userId, bool $excludeCurrent): ?array
    {
        $mine = $excludeCurrent ? $this->currentDeviceHash() : null;
        foreach ($this->activeDevices($userId) as $d) {
            if ($mine !== null && $d['device_hash'] === $mine) {
                continue;
            }
            if ($this->allQrSessions($d['session_ids'])) {
                continue; // جهاز مربوط بـ QR: مش أساسي
            }
            foreach ($d['session_ids'] as $sid) {
                if ($this->isActive($sid)) {
                    return $d;
                }
            }
        }

        return null;
    }

    /**
     * فيه مكان لجهاز QR جديد من غير ما نطرد أي جهاز عادي/أساسي؟ (الربط بيترفض بدل ما يطرد الأساسي.)
     * بيعدّ أجهزة QR القديمة على إنها قابلة للاستبدال (الأقدم بيتشال).
     */
    public function qrSlotAvailable(int $userId, ?string $role = null): bool
    {
        $limit = $this->effectiveDeviceLimit($userId, $role);
        if ($limit < 1) {
            return true;
        }
        $mine = $this->currentDeviceHash();
        $protected = 0;
        foreach ($this->activeDevices($userId) as $d) {
            if ($mine !== null && $d['device_hash'] === $mine) {
                continue; // نفس المتصفح بيتستبدل
            }
            if (!$this->allQrSessions($d['session_ids'])) {
                $protected++;
            }
        }

        return $protected < $limit;
    }

    /** الجلسة دي لجهاز مربوط بـ QR وعدّت أقصى عمر لها؟ (0 = مفيش حد إضافي). */
    public function linkedExpired(?object $row): bool
    {
        if (!$row || ($row->login_method ?? null) !== 'qr' || empty($row->created_at)) {
            return false;
        }
        $max = app(QrLoginSettingsService::class)->linkedSessionMaxSeconds();
        if ($max <= 0) {
            return false;
        }
        $created = strtotime((string) $row->created_at);
        return $created !== false && (time() - $created) > $max;
    }

    /** الـ migration بتاعة linked_from_session_id ممكن تتأخر عن الكود. */
    public function hasLinkedFromColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = Schema::hasColumn('user_sessions', 'linked_from_session_id');
            } catch (\Throwable) {
                $has = false;
            }
        }

        return $has;
    }

    /** الأساسي خرج: لو الخيار مفعّل (للحساب أو بإجبار الأدمن) نقفل الأجهزة اللي هو وافق على ربطها (وأي أجهزة ربطتها هي). */
    private function closeLinkedOf(int $sessionId, int $userId): void
    {
        try {
            if (!$this->hasLinkedFromColumn() || !app(QrLoginSettingsService::class)->closeLinkedFor($userId)) {
                return;
            }
            $ids = DB::table('user_sessions')->where('linked_from_session_id', $sessionId)->where('is_active', 1)->pluck('id')->all();
            foreach ($ids as $id) {
                $this->end((int) $id, 'primary_signed_out');
            }
        } catch (\Throwable $e) {
            Log::warning('Closing QR-linked devices failed: ' . $e->getMessage());
        }
    }

    /** يحدّث آخر نشاط بحد أقصى مرة كل دقيقة لكل جلسة. */
    public function touch(int $sessionId): void
    {
        $key = 'sess:touch:' . $sessionId;
        if (Cache::add($key, 1, self::TOUCH_EVERY_SECONDS)) {
            DB::table('user_sessions')->where('id', $sessionId)->where('is_active', 1)->update(['last_activity_at' => now()]);
        }
    }

    /** إنهاء جلسة (logout / revoke) + إلغاء الـ refresh token بتاعها. */
    public function end(int $sessionId, string $reason, ?int $revokedBy = null): bool
    {
        $row = DB::table('user_sessions')->where('id', $sessionId)->first();
        if (!$row) {
            return false;
        }
        DB::table('user_sessions')->where('id', $sessionId)->update([
            'is_active'     => 0,
            'revoked_by'    => $revokedBy,
            'revoked_at'    => now(),
            'revoke_reason' => $reason,
        ]);
        RefreshToken::where('token_hash', $row->session_token)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        Cache::forget('sess:row:' . $sessionId);
        // استبدال الجلسة على نفس الجهاز (دخول تاني) مش خروج: الأجهزة المربوطة تفضل.
        if (!in_array($reason, ['same_device_relogin', 'released_at_login'], true)) {
            $this->closeLinkedOf($sessionId, (int) $row->user_id);
        }
        return true;
    }

    /** كل جلسات مستخدم (refresh token reuse مثلًا). */
    public function endAllForUser(int $userId, string $reason): void
    {
        $ids = DB::table('user_sessions')->where('user_id', $userId)->where('is_active', 1)->pluck('id')->all();
        foreach ($ids as $sid) {
            Cache::forget('sess:row:' . (int) $sid);
        }
        DB::table('user_sessions')->where('user_id', $userId)->where('is_active', 1)->update([
            'is_active' => 0, 'revoked_at' => now(), 'revoke_reason' => $reason,
        ]);
    }

    /** "مدينة، محافظة، دولة" لو المزوّدين عرفوا المدينة، وإلا الدولة بس. */
    private function locationLabel(?string $ip): ?string
    {
        if (!$ip) {
            return null;
        }
        try {
            $r = $this->geo->resolve($ip);
        } catch (\Throwable) {
            return null;
        }
        if ($r['status'] === 'ok') {
            return self::placeLabel($r) ?: ($r['name'] ?: $r['code']);
        }
        return $r['status'] === 'local' ? 'Local network' : null;
    }

    /** @param array<string,mixed> $r نتيجة GeoIpService */
    private static function placeLabel(array $r): ?string
    {
        $parts = [];
        foreach ([$r['city'] ?? null, $r['region'] ?? null, ($r['name'] ?? null) ?: ($r['code'] ?? null)] as $p) {
            $p = trim((string) $p);
            if ($p !== '' && !in_array(mb_strtolower($p), array_map('mb_strtolower', $parts), true)) {
                $parts[] = $p;
            }
        }

        return $parts ? mb_substr(implode(', ', $parts), 0, 150) : null;
    }

    /** مزوّد الإنترنت + نوع الاتصال ("Vodafone Egypt · Mobile data"). */
    private static function networkLabel(array $r): ?string
    {
        $isp = trim((string) ($r['isp'] ?? ''));
        if ($isp === '') {
            return null;
        }
        $extra = !empty($r['proxy']) ? ' · VPN/Proxy' : (!empty($r['hosting']) ? ' · Hosting' : (!empty($r['mobile']) ? ' · Mobile data' : ''));

        return mb_substr($isp . $extra, 0, 120);
    }

    /** أعمدة تفاصيل الجهاز (migration 2028_04_01) ممكن تتأخر عن الكود. */
    /** الـ migration بتاعة login_method ممكن تتأخر عن الكود: من غيرها الـ login لازم يفضل شغال. */
    public function hasLoginMethodColumn(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = Schema::hasColumn('user_sessions', 'login_method');
            } catch (\Throwable) {
                $has = false;
            }
        }

        return $has;
    }

    public function hasDetailColumns(): bool
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = Schema::hasColumn('user_sessions', 'network_label');
            } catch (\Throwable) {
                $has = false;
            }
        }

        return $has;
    }

    /**
     * تفاصيل الموقع للجلسة (مدينة/محافظة/دولة + ISP). بتتنادى بعيد عن مسار الدخول (من طلب device-info أو من قايمة الأجهزة)،
     * ونتيجة الـ IP متخزّنة 30 يوم في ip_geo_cache فالجلسات اللي بعد كده من نفس الشبكة مبتكلّفش اتصال خارجي.
     */
    public function enrichGeo(int $sessionId, ?string $ip): void
    {
        if (!$ip || !$this->hasDetailColumns() || !Cache::add('sess:geo:' . $sessionId, 1, 600)) {
            return;
        }
        try {
            $r = $this->geo->resolve($ip, true);
        } catch (\Throwable) {
            return;
        }
        $upd = null;
        if ($r['status'] === 'ok') {
            $upd = ['location_label' => self::placeLabel($r) ?: null, 'network_label' => self::networkLabel($r), 'geo_at' => now()];
            if ($upd['location_label'] === null) {
                unset($upd['location_label']);
            }
        } elseif ($r['status'] === 'local') {
            $upd = ['location_label' => 'Local network', 'geo_at' => now()];
        } elseif ($r['status'] === 'unknown') {
            $upd = ['geo_at' => now()]; // مفيش بيانات للـ IP ده: متسألش تاني على الجلسة دي
        }
        if ($upd) {
            DB::table('user_sessions')->where('id', $sessionId)->update($upd);
        }
    }

    /**
     * معلومات الجهاز اللي المتصفح نفسه بيطلّعها (Client Hints: الموديل، إصدار النظام، إصدار المتصفح) — اسم الكمبيوتر الحقيقي
     * (hostname) المتصفح مبيديهوش لأي موقع، فالاسم اللي بيظهر = الموديل/النظام + اسم يسمّيه صاحب الحساب.
     * بيتحدّث على كل جلسات نفس المتصفح (بصمة الجهاز) عشان القايمة تفضل موحّدة.
     *
     * @param array<string,mixed> $info model, platform, platformVersion, browser, browserVersion, mobile
     */
    public function applyClientInfo(int $userId, int $sessionId, array $info): void
    {
        if (!$this->hasDetailColumns()) {
            return;
        }
        $clean = fn ($v, int $n) => ($v = trim(preg_replace('/[\x00-\x1F\x7F<>]/u', '', (string) $v))) === '' ? null : mb_substr($v, 0, $n);
        $model = $clean($info['model'] ?? null, 80);
        $platform = $clean($info['platform'] ?? null, 30);
        $pv = $clean($info['platformVersion'] ?? null, 30);
        $browser = $clean($info['browser'] ?? null, 30);
        $bv = $clean($info['browserVersion'] ?? null, 20);

        $os = self::osLabel($platform, $pv);
        $browserLabel = $browser ? trim($browser . ($bv ? ' ' . preg_replace('/^(\d+).*$/', '$1', $bv) : '')) : null;

        $upd = array_filter([
            'device_model'  => $model,
            'os_label'      => $os,
            'browser_label' => $browserLabel,
        ], fn ($v) => $v !== null);
        if ($browserLabel && $os) {
            $upd['device_label'] = mb_substr($browserLabel . ' on ' . $os, 0, 120);
        }
        if (!$upd) {
            return;
        }
        $row = DB::table('user_sessions')->where('id', $sessionId)->where('user_id', $userId)->first(['id', 'device_hash']);
        if (!$row) {
            return;
        }
        $q = DB::table('user_sessions')->where('user_id', $userId)->where('is_active', 1);
        if ($this->hasDeviceColumn() && !empty($row->device_hash)) {
            $q->where('device_hash', $row->device_hash);
        } else {
            $q->where('id', $sessionId);
        }
        $q->update($upd);
    }

    private static function osLabel(?string $platform, ?string $version): ?string
    {
        if (!$platform) {
            return null;
        }
        $major = $version !== null ? (int) explode('.', $version)[0] : 0;
        switch (strtolower($platform)) {
            case 'windows':
                // Chrome بيقول platformVersion >= 13 على Windows 11
                return $major >= 13 ? 'Windows 11' : ($major > 0 ? 'Windows 10' : 'Windows');
            case 'android':
                return $major > 0 ? 'Android ' . $major : 'Android';
            case 'macos':
                return $major > 0 ? 'macOS ' . $major : 'macOS';
            case 'ios':
                return $major > 0 ? 'iOS ' . $major : 'iOS';
            case 'chrome os':
            case 'chromeos':
                return 'ChromeOS';
            default:
                return mb_substr($platform, 0, 30);
        }
    }

    /** الاسم اللي بيظهر للجهاز: اسم صاحب الحساب، وإلا موديل الموبايل / "Windows 11 PC" / "Mac" … */
    public static function deviceTitle(?string $name, ?string $model, ?string $os, ?string $ua, ?string $fallback): string
    {
        $name = trim((string) $name);
        if ($name !== '') {
            return $name;
        }
        $ua = (string) $ua;
        $model = trim((string) $model);
        if ($model === '' && preg_match('/Android [\d.]+; ([^;)]+?)(?: Build|[;)])/i', $ua, $m) && !preg_match('/^(K|Linux|Mobile)$/i', trim($m[1]))) {
            $model = trim($m[1]);
        }
        if ($model !== '') {
            if (preg_match('/^SM-/i', $model)) {
                return 'Samsung ' . $model;
            }
            if (preg_match('/^Pixel/i', $model)) {
                return 'Google ' . $model;
            }
            if (preg_match('/^(CPH|PH[A-Z]\d)/i', $model)) {
                return 'OPPO ' . $model;
            }
            if (preg_match('/^RMX/i', $model)) {
                return 'realme ' . $model;
            }

            return $model;
        }
        $os = (string) $os;
        if (stripos($os, 'Windows') === 0 || stripos($ua, 'Windows') !== false) {
            return ($os !== '' ? $os : 'Windows') . ' PC';
        }
        if (preg_match('/iPhone/i', $ua)) {
            return 'iPhone';
        }
        if (preg_match('/iPad/i', $ua)) {
            return 'iPad';
        }
        if (stripos($os, 'macOS') === 0 || stripos($ua, 'Macintosh') !== false) {
            return 'Mac';
        }
        if (stripos($os, 'Android') === 0 || stripos($ua, 'Android') !== false) {
            return preg_match('/Mobile/i', $ua) ? 'Android phone' : 'Android tablet';
        }
        if (stripos($os, 'ChromeOS') === 0 || stripos($ua, 'CrOS') !== false) {
            return 'Chromebook';
        }
        if (stripos($ua, 'Linux') !== false) {
            return 'Linux PC';
        }

        return $fallback ?: 'Unknown device';
    }

    private function deviceLabel(string $ua): ?string
    {
        if ($ua === '') {
            return null;
        }
        $browser = 'Browser';
        foreach ([
            'Edg/' => 'Edge', 'OPR/' => 'Opera', 'Firefox/' => 'Firefox',
            'Chrome/' => 'Chrome', 'Safari/' => 'Safari', 'curl/' => 'curl',
        ] as $needle => $name) {
            if (stripos($ua, $needle) !== false) {
                $browser = $name;
                break;
            }
        }
        $os = 'Unknown OS';
        foreach ([
            'Windows' => 'Windows', 'Android' => 'Android', 'iPhone' => 'iOS', 'iPad' => 'iPadOS',
            'Mac OS X' => 'macOS', 'Linux' => 'Linux',
        ] as $needle => $name) {
            if (stripos($ua, $needle) !== false) {
                $os = $name;
                break;
            }
        }
        return "{$browser} on {$os}";
    }
}
