<?php

namespace App\Services;

use App\Repositories\SettingRepository;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantSecurity;
use Illuminate\Support\Facades\Cache;

/**
 * قواعد الوصول الخاصة بكل حساب (الإعدادات ▸ الأمان والأجهزة ▸ "قواعد الوصول للحساب"):
 *
 *  1) جهاز أساسي واحد (single_primary):
 *     الحساب بيدخل بالباسورد/جوجل/المفتاح من جهاز واحد بس (الجهاز الأساسي). أي جهاز تاني بيدخل بالـ QR بس (QrLoginService).
 *     جهاز جديد مش مسموح له بدخول عادي طول ما الجهاز الأساسي لسه مسجّل دخول؛ بعد ما الأساسي يخرج (أو جلسته تنتهي)
 *     أي جهاز يدخل عادي ويبقى هو الأساسي الجديد. حسابات الستاف مستثناة (مبتدخلش بـ QR أصلًا، فمفيش طريق تاني ليها).
 *
 *  2) قواعد الـ IP (ip_mode + ip_rules):
 *     off      : مفيش قيود.
 *     password : الدخول العادي (باسورد / جوجل / مفتاح مرور / رابط سحري) مسموح من الـ IPs المحددة بس. الدخول بالـ QR مش متأثر.
 *     all      : الحساب كله مسموح من الـ IPs المحددة بس — أي دخول (حتى QR) وأي طلب على جلسة شغّالة من IP تاني بيترفض.
 *     القايمة: IP أو CIDR (IPv4 / IPv6)، لحد MAX_RULES.
 *     السيرفر بيرفض الحفظ لو الـ IP الحالي مش في القايمة (إلا لو add_current_ip) — عشان صاحب الحساب ميقفلش على نفسه.
 *
 * التخزين: جدول settings (scope=user) — مفيش migration. القراءة متكاشّة 30 ثانية (الـ middleware بيسأل كل request) والكاش بيتمسح عند الحفظ.
 * كل قراءة بتقع بأمان: لو الـ DB وقعت بنرجّع "مفيش قيود" عشان محدش يتقفل بسبب عطل.
 */
class AccountAccessPolicyService
{
    public const KEY_SINGLE = 'acct_single_primary';
    public const KEY_IP_MODE = 'acct_ip_mode';
    public const KEY_IP_RULES = 'acct_ip_rules';

    public const MODES = ['off', 'password', 'all'];
    public const MAX_RULES = 20;

    /** أدوار الستاف: مبتدخلش بـ QR، فـ "جهاز أساسي واحد" مش متاح ليها. */
    private const STAFF_ROLES = ['admin', 'data_analyst', 'security_admin', 'security_officer'];

    private const DEFAULTS = ['single_primary' => false, 'ip_mode' => 'off', 'ip_rules' => []];

    public function __construct(private SettingRepository $settings)
    {
    }

    private function cacheKey(int $userId): string
    {
        return 'acct.access.' . TenantContext::ns() . $userId;
    }

    public static function singlePrimaryAvailableFor(?string $role): bool
    {
        return $role === null || !in_array($role, self::STAFF_ROLES, true);
    }

    /** @return array{single_primary:bool, ip_mode:string, ip_rules:array<int,string>} */
    public function get(int $userId): array
    {
        try {
            return Cache::remember($this->cacheKey($userId), 30, fn () => $this->read($userId));
        } catch (\Throwable) {
            return self::DEFAULTS;
        }
    }

    private function read(int $userId): array
    {
        try {
            $single = $this->settings->get(self::KEY_SINGLE, 'user', $userId);
            $mode = (string) $this->settings->get(self::KEY_IP_MODE, 'user', $userId, 'off');
            $rawRules = $this->settings->get(self::KEY_IP_RULES, 'user', $userId);
            $rules = is_string($rawRules) ? json_decode($rawRules, true) : null;
        } catch (\Throwable) {
            return self::DEFAULTS;
        }

        $rules = is_array($rules) ? array_values(array_filter(array_map(fn ($r) => self::normalizeRule((string) $r), $rules))) : [];

        return [
            'single_primary' => in_array((string) $single, ['1', 'true', 'on'], true),
            'ip_mode'        => in_array($mode, self::MODES, true) ? $mode : 'off',
            'ip_rules'       => array_slice($rules, 0, self::MAX_RULES),
        ];
    }

    /** IP أو CIDR سليم => نفس القيمة منضّفة، غير كده null. */
    public static function normalizeRule(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || strlen($raw) > 60) {
            return null;
        }
        [$net, $bits] = array_pad(explode('/', $raw, 2), 2, null);
        $bin = @inet_pton((string) $net);
        if ($bin === false) {
            return null;
        }
        if ($bits === null) {
            return strtolower((string) $net);
        }
        if (!ctype_digit((string) $bits)) {
            return null;
        }
        $max = strlen($bin) * 8;
        if ((int) $bits > $max) {
            return null;
        }

        return strtolower((string) $net) . '/' . (int) $bits;
    }

    public static function ipAllowed(?string $ip, array $rules): bool
    {
        return $rules === [] || TenantSecurity::ipInList($ip, $rules);
    }

    /**
     * سبب رفض الـ IP (لو القاعدة مفعّلة والـ IP برّه القايمة) أو null.
     * @param string $method 'qr' | 'password' (أي دخول عادي) | 'session' (طلب على جلسة شغّالة)
     */
    public function ipDenial(int $userId, ?string $ip, string $method): ?string
    {
        $p = $this->get($userId);
        if ($p['ip_mode'] === 'off' || $p['ip_rules'] === []) {
            return null;
        }
        $applies = $p['ip_mode'] === 'all' || ($p['ip_mode'] === 'password' && $method === 'password');
        if (!$applies) {
            return null;
        }

        return self::ipAllowed($ip, $p['ip_rules']) ? null : 'account_ip_not_allowed';
    }

    /**
     * "جهاز أساسي واحد": الدخول العادي من جهاز جديد والأساسي لسه مسجّل؟ => [message, data] وإلا null.
     * بيتنادى من LoginController::finishLogin بعد التأكد من هوية صاحب الحساب (مفيش تسريب لحالة حساب مش بتاعك).
     */
    public function primaryBlock(int $userId, ?string $role, string $locale): ?array
    {
        if (!self::singlePrimaryAvailableFor($role) || !$this->get($userId)['single_primary']) {
            return null;
        }
        $primary = app(UserSessionService::class)->primaryDeviceOther($userId);
        if (!$primary) {
            return null;
        }

        $message = $locale === 'ar'
            ? 'هذا الحساب مفتوح على جهازه الأساسي، ولا يُسمح بدخول عادي من جهاز جديد. ادخل بالـ QR من الجهاز الأساسي، أو سجّل الخروج منه أولًا.'
            : 'This account is signed in on its main device, and new devices cannot sign in the normal way. Sign in with a QR code from the main device, or sign out there first.';

        return [$message, [
            'code'        => 'primary_device_active',
            'qr_required' => true,
            'device'      => [
                'device_label'     => $primary['device_label'],
                'location_label'   => $primary['location_label'],
                'last_activity_at' => $primary['last_activity_at'],
            ],
        ]];
    }

    /** اللي شاشة الإعدادات محتاجاه. */
    public function forUser(int $userId, ?string $role, ?string $currentIp): array
    {
        $p = $this->get($userId);
        $primary = $this->primaryDeviceSummary($userId);

        return [
            'single_primary'           => $p['single_primary'],
            'single_primary_available' => self::singlePrimaryAvailableFor($role),
            'ip_mode'                  => $p['ip_mode'],
            'ip_rules'                 => $p['ip_rules'],
            'max_rules'                => self::MAX_RULES,
            'current_ip'               => $currentIp,
            'current_ip_allowed'       => self::ipAllowed($currentIp, $p['ip_rules']),
            'primary_device'           => $primary,
        ];
    }

    /** الجهاز الأساسي الحالي (مش مربوط بـ QR) للعرض: label + مكان + آخر نشاط، أو null لو مفيش. */
    private function primaryDeviceSummary(int $userId): ?array
    {
        try {
            $d = app(UserSessionService::class)->primaryDeviceAny($userId);
            return $d ? [
                'device_label'     => $d['device_label'],
                'location_label'   => $d['location_label'],
                'last_activity_at' => $d['last_activity_at'],
            ] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * حفظ الإعدادات — اللي مش مبعوت مبيتغيّرش.
     * @return array{ok:bool, code?:string, bad?:string, data?:array}
     */
    public function save(int $userId, ?string $role, ?string $currentIp, array $input): array
    {
        $cur = $this->get($userId);

        $single = $cur['single_primary'];
        if (array_key_exists('single_primary', $input)) {
            $single = filter_var($input['single_primary'], FILTER_VALIDATE_BOOLEAN);
            if ($single && !self::singlePrimaryAvailableFor($role)) {
                return ['ok' => false, 'code' => 'staff'];
            }
        }

        $mode = $cur['ip_mode'];
        if (array_key_exists('ip_mode', $input)) {
            if (!in_array($input['ip_mode'], self::MODES, true)) {
                return ['ok' => false, 'code' => 'invalid'];
            }
            $mode = (string) $input['ip_mode'];
        }

        $rules = $cur['ip_rules'];
        if (array_key_exists('ip_rules', $input)) {
            if (!is_array($input['ip_rules'])) {
                return ['ok' => false, 'code' => 'invalid'];
            }
            $rules = [];
            foreach ($input['ip_rules'] as $raw) {
                $n = self::normalizeRule((string) $raw);
                if ($n === null) {
                    return ['ok' => false, 'code' => 'invalid_ip', 'bad' => mb_substr((string) $raw, 0, 60)];
                }
                $rules[$n] = $n;
            }
            $rules = array_values($rules);
        }

        if ($mode !== 'off') {
            if ($rules === []) {
                return ['ok' => false, 'code' => 'rules_required'];
            }
            // لازم الـ IP اللي بتحفظ منه يفضل مسموح، وإلا صاحب الحساب هيتقفل برّه.
            if (!self::ipAllowed($currentIp, $rules)) {
                if (!empty($input['add_current_ip']) && $currentIp && @inet_pton($currentIp) !== false) {
                    $rules[] = strtolower($currentIp);
                    $rules = array_values(array_unique($rules));
                } else {
                    return ['ok' => false, 'code' => 'current_ip_missing'];
                }
            }
        }
        if (count($rules) > self::MAX_RULES) {
            return ['ok' => false, 'code' => 'too_many'];
        }

        $this->settings->set(self::KEY_SINGLE, $single ? '1' : '0', 'user', $userId);
        $this->settings->set(self::KEY_IP_MODE, $mode, 'user', $userId);
        $this->settings->set(self::KEY_IP_RULES, json_encode($rules, JSON_UNESCAPED_UNICODE), 'user', $userId);
        Cache::forget($this->cacheKey($userId));

        return ['ok' => true, 'data' => $this->forUser($userId, $role, $currentIp), 'before' => $cur];
    }
}
