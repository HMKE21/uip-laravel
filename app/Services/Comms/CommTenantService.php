<?php

namespace App\Services\Comms;

use App\Repositories\SettingRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * UIPE Communication Gateway — البند 4: إعدادات الاتصال لكل جامعة (multi-tenant).
 *
 * الجامعة ممكن يبقى ليها:
 *   - sms_enabled           مفتاح إيقاف SMS (الأدمن فقط). false → الـ SMS للجامعة بيتحجب والإيميل يكمّل.
 *   - allow_global_provider السماح بمزوّد المنصة العام (الأدمن فقط). false → لازم الجامعة تضبط مزوّد خاص بيها.
 *   - brand_ar / brand_en   الاسم اللي بيظهر في الرسالة ({brand})، الافتراضي UIPE.
 *   - sender_id             Sender ID بيتطبّق لما الجامعة بتستخدم مزوّد المنصة (لو ليها مزوّد خاص الـ Sender ID بتاعه هو الأصل).
 *   - default_locale        لغة الرسايل الافتراضية لو مفيش لغة مفضّلة للمستخدم.
 *   - allowed_countries     الدول المسموحة (الأدمن فقط) — فاضي = الإعداد العام.
 *   - limits                حدود الإرسال (الأدمن فقط) — بتغطّي على config('comms.limits').
 *   - modes                 override لأوضاع القنوات لكل غرض (إيميل/SMS/الاتنين…) للجامعة دي بس.
 *
 * مفيش دالة قراءة هنا بترمي استثناء: لو الجدول مش موجود (قبل migrate) بنرجع الافتراضيات.
 */
class CommTenantService
{
    public const MODES = ['email', 'sms', 'both', 'email_then_sms', 'sms_then_email'];

    /** الأغراض اللي ليها وضع قناة (نفس مفاتيح PUT /v1/comms/modes). */
    public const PURPOSES = [
        'otp', 'otp_email_verify', 'otp_password_reset', 'otp_login', 'otp_desktop_lock', 'otp_session_takeover', 'otp_account_recovery', 'otp_self_delete',
        'default', 'notify', 'security', 'account_lock', 'fees', 'exams', 'escalation',
    ];

    public const LIMIT_KEYS = ['per_number_hour', 'per_number_day', 'per_scope_day'];

    private const CACHE_TTL = 60;

    public function __construct(private SettingRepository $settings)
    {
    }

    private static function cacheKey(int $uni): string
    {
        return 'comm_tenant:v1:' . $uni;
    }

    /** @return array<string,mixed> */
    private static function defaults(?int $uni): array
    {
        return [
            'university_id' => $uni,
            'exists' => false,
            'sms_enabled' => true,
            'allow_global_provider' => true,
            'brand_ar' => null,
            'brand_en' => null,
            'sender_id' => null,
            'default_locale' => null,
            'allowed_countries' => null,
            'limits' => null,
            'modes' => [],
            'updated_at' => null,
        ];
    }

    /** @return array<string,mixed> الإعدادات المخزّنة (أو الافتراضيات). */
    public function get(?int $uni): array
    {
        if (!$uni) {
            return self::defaults(null);
        }
        try {
            $raw = Cache::remember(self::cacheKey($uni), self::CACHE_TTL, function () use ($uni) {
                $row = DB::table('comm_tenant_settings')->where('university_id', $uni)->first();

                return $row ? (array) $row : [];
            });
        } catch (Throwable) {
            return self::defaults($uni);
        }
        if (!$raw) {
            return self::defaults($uni);
        }

        return [
            'university_id' => $uni,
            'exists' => true,
            'sms_enabled' => (bool) $raw['sms_enabled'],
            'allow_global_provider' => (bool) $raw['allow_global_provider'],
            'brand_ar' => $raw['brand_ar'] ?: null,
            'brand_en' => $raw['brand_en'] ?: null,
            'sender_id' => $raw['sender_id'] ?: null,
            'default_locale' => $raw['default_locale'] ?: null,
            'allowed_countries' => self::decode($raw['allowed_countries'] ?? null),
            'limits' => self::decode($raw['limits'] ?? null),
            'modes' => self::decode($raw['modes'] ?? null) ?? [],
            'updated_at' => $raw['updated_at'] ?? null,
        ];
    }

    /** @return array<mixed>|null */
    private static function decode(mixed $v): ?array
    {
        if (is_array($v)) {
            return $v ?: null;
        }
        if (!is_string($v) || $v === '') {
            return null;
        }
        $a = json_decode($v, true);

        return is_array($a) && $a ? $a : null;
    }

    // ───────────────────────── القراءة المستخدمة في البوابة ─────────────────────────

    public function smsEnabled(?int $uni): bool
    {
        return (bool) $this->get($uni)['sms_enabled'];
    }

    public function allowGlobalProvider(?int $uni): bool
    {
        return (bool) $this->get($uni)['allow_global_provider'];
    }

    public function senderOverride(?int $uni): ?string
    {
        return $this->get($uni)['sender_id'];
    }

    /** الاسم التجاري للرسالة. */
    public function brand(?int $uni, string $locale = 'ar'): string
    {
        $t = $this->get($uni);
        $b = $locale === 'en' ? ($t['brand_en'] ?: $t['brand_ar']) : ($t['brand_ar'] ?: $t['brand_en']);

        return $b ? (string) $b : (string) config('comms.brand', 'UIPE');
    }

    public function defaultLocale(?int $uni): ?string
    {
        $l = $this->get($uni)['default_locale'];

        return in_array($l, CommTemplateCatalog::LOCALES, true) ? $l : null;
    }

    /** @return string[] أكواد الدول المسموحة للجامعة (override أو العام). */
    public function allowedCountries(?int $uni): array
    {
        $own = $this->get($uni)['allowed_countries'];
        $list = is_array($own) && $own ? $own : (array) config('comms.allowed_countries', ['20']);

        return array_values(array_map('strval', $list));
    }

    /** @return array<string,int> حدود الإرسال الفعّالة (العام + override الجامعة). */
    public function limits(?int $uni): array
    {
        $out = (array) config('comms.limits', []);
        $own = $this->get($uni)['limits'];
        if (is_array($own)) {
            foreach (self::LIMIT_KEYS as $k) {
                if (array_key_exists($k, $own) && is_numeric($own[$k])) {
                    $out[$k] = (int) $own[$k];
                }
            }
        }

        return $out;
    }

    /** وضع القناة المضبوط للجامعة لغرض (مفتاح من PURPOSES) أو null = مفيش override. */
    public function modeFor(?int $uni, string $purposeKey): ?string
    {
        $m = $this->get($uni)['modes'][$purposeKey] ?? null;

        return is_string($m) && in_array($m, self::MODES, true) ? $m : null;
    }

    // ───────────────────────── الحفظ ─────────────────────────

    /**
     * يحفظ (جزئيًا) إعدادات جامعة. الحقول الحساسة (sms_enabled, allow_global_provider, allowed_countries, limits) للأدمن بس؛
     * الجامعة بتعدّل الاسم التجاري واللغة والـ Sender ID وأوضاع القنوات.
     *
     * @param array<string,mixed> $in
     * @return array{ok:bool,error:?string}
     */
    public function save(?int $uni, array $in, string $role, ?int $byUserId): array
    {
        if (!$uni) {
            return ['ok' => false, 'error' => 'Choose a university first.'];
        }
        $isAdmin = $role === 'admin';
        $cur = $this->get($uni);
        $row = [];

        foreach (['brand_ar', 'brand_en'] as $f) {
            if (array_key_exists($f, $in)) {
                $v = trim((string) $in[$f]);
                if ($v !== '' && preg_match('/^[^\x00-\x1F{}\[\]]{1,32}$/u', $v) !== 1) {
                    return ['ok' => false, 'error' => "{$f} must be 1-32 characters without braces or brackets."];
                }
                $row[$f] = $v !== '' ? $v : null;
            }
        }
        if (array_key_exists('sender_id', $in)) {
            $v = trim((string) $in['sender_id']);
            if ($v !== '' && preg_match('/^([A-Za-z0-9]{1,11}|\+?\d{1,15})$/', $v) !== 1) {
                return ['ok' => false, 'error' => 'Sender ID must be up to 11 letters/digits (no spaces) or a phone number.'];
            }
            $row['sender_id'] = $v !== '' ? $v : null;
        }
        if (array_key_exists('default_locale', $in)) {
            $v = strtolower(trim((string) $in['default_locale']));
            if ($v !== '' && !in_array($v, CommTemplateCatalog::LOCALES, true)) {
                return ['ok' => false, 'error' => 'default_locale must be ar or en.'];
            }
            $row['default_locale'] = $v !== '' ? $v : null;
        }
        if (array_key_exists('modes', $in)) {
            if (!is_array($in['modes'])) {
                return ['ok' => false, 'error' => 'modes must be an object of purpose → mode.'];
            }
            $modes = $cur['modes'];
            foreach ($in['modes'] as $purpose => $mode) {
                if (!in_array((string) $purpose, self::PURPOSES, true)) {
                    return ['ok' => false, 'error' => "Unknown purpose: {$purpose}."];
                }
                if ($mode === null || $mode === '') {
                    unset($modes[$purpose]); // يشيل الـ override ويرجع للعام

                    continue;
                }
                if (!in_array((string) $mode, self::MODES, true)) {
                    return ['ok' => false, 'error' => "Invalid mode for {$purpose}."];
                }
                $modes[$purpose] = (string) $mode;
            }
            $row['modes'] = $modes ? json_encode($modes) : null;
        }

        $adminOnly = ['sms_enabled', 'allow_global_provider', 'allowed_countries', 'limits'];
        if (!$isAdmin) {
            foreach ($adminOnly as $f) {
                if (array_key_exists($f, $in)) {
                    return ['ok' => false, 'error' => "Only the platform admin can change {$f}."];
                }
            }
        } else {
            foreach (['sms_enabled', 'allow_global_provider'] as $f) {
                if (array_key_exists($f, $in)) {
                    $row[$f] = filter_var($in[$f], FILTER_VALIDATE_BOOLEAN);
                }
            }
            if (array_key_exists('allowed_countries', $in)) {
                $codes = [];
                foreach ((array) $in['allowed_countries'] as $c) {
                    $c = ltrim(trim((string) $c), '+');
                    if ($c === '') {
                        continue;
                    }
                    if (preg_match('/^\d{1,4}$/', $c) !== 1) {
                        return ['ok' => false, 'error' => 'Country codes must be digits only (e.g. 20, 966).'];
                    }
                    $codes[] = $c;
                }
                $codes = array_values(array_unique($codes));
                $row['allowed_countries'] = $codes ? json_encode($codes) : null;
            }
            if (array_key_exists('limits', $in)) {
                $limits = is_array($cur['limits']) ? $cur['limits'] : [];
                foreach ((array) $in['limits'] as $k => $v) {
                    if (!in_array((string) $k, self::LIMIT_KEYS, true)) {
                        return ['ok' => false, 'error' => "Unknown limit: {$k}."];
                    }
                    if ($v === null || $v === '') {
                        unset($limits[$k]);

                        continue;
                    }
                    if (!is_numeric($v) || (int) $v < 0 || (int) $v > 1000000) {
                        return ['ok' => false, 'error' => "{$k} must be a number between 0 and 1000000 (0 = no limit)."];
                    }
                    $limits[$k] = (int) $v;
                }
                $row['limits'] = $limits ? json_encode($limits) : null;
            }
        }

        $row['updated_by_user_id'] = $byUserId;
        $row['updated_at'] = now();
        $exists = DB::table('comm_tenant_settings')->where('university_id', $uni)->exists();
        if ($exists) {
            DB::table('comm_tenant_settings')->where('university_id', $uni)->update($row);
        } else {
            DB::table('comm_tenant_settings')->insert($row + ['university_id' => $uni, 'created_at' => now()]);
        }
        Cache::forget(self::cacheKey($uni));

        return ['ok' => true, 'error' => null];
    }

    /** للواجهة: الإعدادات + القيم الفعّالة (بعد دمج العام). */
    public function present(?int $uni): array
    {
        $t = $this->get($uni);

        return $t + ['effective' => [
            'brand_ar' => $this->brand($uni, 'ar'),
            'brand_en' => $this->brand($uni, 'en'),
            'allowed_countries' => $this->allowedCountries($uni),
            'limits' => $this->limits($uni),
        ]];
    }

    /** أوضاع الأغراض الفعّالة لجامعة: override الجامعة، وإلا العام (settings)، وإلا config. */
    public function effectiveModes(?int $uni): array
    {
        $out = [];
        foreach (self::PURPOSES as $p) {
            $own = $this->modeFor($uni, $p);
            $stored = (string) $this->settings->get('comms_mode_' . $p, 'global', null, '');
            $global = in_array($stored, self::MODES, true)
                ? $stored
                : (string) (config('comms.default_modes.' . $p) ?? config('comms.default_modes.default', 'email'));
            $out[$p] = ['mode' => $own ?? $global, 'source' => $own ? 'university' : 'global'];
        }

        return $out;
    }
}
