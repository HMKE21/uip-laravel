<?php

namespace App\Services\Realtime;

use App\Models\RealtimeSetting;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * خطة Pusher الاحتياطي — بند 3: إعدادات الـ Realtime من DB مع الـ ENV كقيمة افتراضية.
 *
 * الأولوية: صف في realtime_settings (غير فاضي) ← وإلا قيمة الـ config/ENV.
 * لو الجدول مش موجود أو القاعدة واقعة، المنصة بتكمّل على ENV من غير أي خطأ.
 *
 * مبنستخدمش Laravel Cache هنا عمداً: الـ cache معزول لكل tenant، فتعديل على المنصة الأم
 * ماكانش هيمسح نسخ العملاء. بدلها memo في الـ process بمدة قصيرة (realtime.settings_ttl).
 *
 * الـ secret بيتخزن مشفّر بـ APP_KEY ومابيرجعش في snapshot() أبداً.
 */
final class RealtimeSettings
{
    /** المفتاح => نوع التحقق. */
    private const SCHEMA = [
        'mode'    => 'enum:reverb|pusher|auto|both',
        'primary' => 'enum:reverb|pusher',

        'threshold.failover_fail_rate_pct'        => 'int:1:100',
        'threshold.failover_latency_ms'           => 'int:100:60000',
        'threshold.failover_consecutive_failures' => 'int:1:100',
        'threshold.failback_stable_seconds'       => 'int:0:86400',
        'threshold.min_dwell_seconds'             => 'int:0:86400',
        'threshold.health_interval_seconds'       => 'int:5:3600',
        'threshold.min_samples'                   => 'int:1:10000',
        'threshold.client_fail_rate_pct'          => 'int:1:100',
        'threshold.streak_fresh_seconds'          => 'int:10:3600',

        // بند 11 — حماية الـ publish (FanOutBroadcaster / PublishBreaker): تتعدّل من اللوحة، والـ ENV (config/realtime.php) هو الافتراضي.
        'publish.retries'        => 'int:0:3',
        'publish.retry_delay_ms' => 'int:0:1000',
        'breaker.enabled'           => 'enum:on|off',
        'breaker.failure_threshold' => 'int:1:100',
        'breaker.cooldown_seconds'  => 'int:1:600',

        'pusher.app_id'  => 'str:50',
        'pusher.key'     => 'str:100',
        'pusher.secret'  => 'secret',
        'pusher.cluster' => 'str:30',
        'pusher.host'    => 'host',
        'pusher.port'    => 'int:1:65535',
        'pusher.scheme'  => 'enum:http|https',
    ];

    /** @var array<string,string>|null القيم من DB بعد فك التشفير. */
    private static ?array $memo = null;
    private static int $loadedAt = 0;

    /** @var array<string,mixed>|null اتصال pusher الأصلي (من ENV) قبل ما نكتب فوقه. */
    private static ?array $basePusher = null;

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::SCHEMA);
    }

    public static function isSecret(string $key): bool
    {
        return (self::SCHEMA[$key] ?? null) === 'secret';
    }

    /**
     * قيم DB فقط (غير الفاضية).
     *
     * @return array<string,string>
     */
    public static function all(): array
    {
        $ttl = max(0, (int) config('realtime.settings_ttl', 10));
        if (self::$memo !== null && (time() - self::$loadedAt) < $ttl) {
            return self::$memo;
        }

        $values = [];
        try {
            foreach (RealtimeSetting::query()->get(['key', 'value', 'is_secret']) as $row) {
                $key = (string) $row->key;
                $value = (string) ($row->value ?? '');
                if ($value === '' || !isset(self::SCHEMA[$key])) {
                    continue;
                }
                if ($row->is_secret) {
                    try {
                        $value = Crypt::decryptString($value);
                    } catch (\Throwable $e) {
                        // APP_KEY اتغيّر: تجاهل القيمة وارجع للـ ENV.
                        Log::warning("realtime setting {$key} could not be decrypted; falling back to ENV");
                        continue;
                    }
                }
                $values[$key] = $value;
            }
        } catch (\Throwable $e) {
            Log::debug('realtime settings unavailable, using ENV: ' . $e->getMessage());
            // لو عندنا نسخة قديمة نكمّل بيها بدل ما نقلب فجأة على ENV أثناء عطل لحظي في القاعدة.
            $values = self::$memo ?? [];
        }

        self::$loadedAt = time();

        return self::$memo = $values;
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        return self::all()[$key] ?? $default;
    }

    public static function threshold(string $name): int
    {
        return (int) self::get('threshold.' . $name, (string) config('realtime.thresholds.' . $name, 0));
    }

    /**
     * قيمة رقمية (إعداد DB فوق الـ default). لو القيمة المخزّنة مش رقم صحيح بنرجع للـ default.
     * بتتنادى مع كل broadcast (retries / breaker) فمفيش أي استعلام زيادة: all() محفوظة في ذاكرة الـ process.
     */
    public static function int(string $key, int $default): int
    {
        $v = self::get($key);

        return $v !== null && ctype_digit($v) ? (int) $v : $default;
    }

    /**
     * يكتب مفاتيح Pusher من DB فوق config الاتصال. لو حاجة اتغيّرت بيرمي الـ driver القديم
     * عشان يتبني من جديد بالمفاتيح الجديدة. آمن يتنادى أكتر من مرة.
     */
    public static function apply(): void
    {
        $current = (array) config('broadcasting.connections.pusher', []);
        self::$basePusher ??= $current;

        $db = self::all();
        $cfg = self::$basePusher;

        foreach (['app_id', 'key', 'secret'] as $field) {
            if (isset($db['pusher.' . $field])) {
                $cfg[$field] = $db['pusher.' . $field];
            }
        }

        $options = (array) ($cfg['options'] ?? []);
        if (isset($db['pusher.cluster'])) {
            $options['cluster'] = $db['pusher.cluster'];
            // الـ host المشتق من cluster الـ ENV لازم يتحسب من جديد (host مخصص من ENV بيفضل).
            $host = (string) ($options['host'] ?? '');
            if ($host === '' || preg_match('/^api-[a-z0-9-]+\.pusher\.com$/i', $host)) {
                $options['host'] = 'api-' . $db['pusher.cluster'] . '.pusher.com';
            }
        }
        if (isset($db['pusher.host'])) {
            $options['host'] = $db['pusher.host'];
        }
        if (isset($db['pusher.port'])) {
            $options['port'] = (int) $db['pusher.port'];
        }
        if (isset($db['pusher.scheme'])) {
            $options['scheme'] = $db['pusher.scheme'];
            $options['useTLS'] = $db['pusher.scheme'] === 'https';
        }
        if ($options !== []) {
            $cfg['options'] = $options;
        }

        if ($cfg !== $current) {
            config(['broadcasting.connections.pusher' => $cfg]);
            Broadcast::purge('pusher');
        }
    }

    /**
     * حفظ مجموعة إعدادات. كلها بتتحقق الأول، فلو واحدة غلط مفيش حاجة بتتحفظ.
     *  - null            : امسح القيمة (ارجع للـ ENV)
     *  - '' لقيمة عادية  : امسح القيمة
     *  - '' للـ secret   : سيبه زي ما هو (حقل اللوحة المخفي بيتبعت فاضي)
     *
     * @param array<string,mixed> $values
     * @return string[] المفاتيح اللي اتغيّرت (من غير قيم — للـ audit في بند 10)
     * @throws InvalidArgumentException
     */
    public static function set(array $values, ?int $userId = null): array
    {
        $clean = [];
        foreach ($values as $key => $raw) {
            $key = (string) $key;
            if (!isset(self::SCHEMA[$key])) {
                throw new InvalidArgumentException("Unknown realtime setting: {$key}");
            }
            if (self::isSecret($key) && $raw !== null && trim((string) $raw) === '') {
                continue;
            }
            $clean[$key] = self::validate($key, self::SCHEMA[$key], $raw === null ? null : (string) $raw);
        }

        if ($clean === []) {
            return [];
        }

        DB::connection((new RealtimeSetting())->getConnectionName())->transaction(function () use ($clean, $userId) {
            foreach ($clean as $key => $value) {
                if ($value === null) {
                    RealtimeSetting::query()->where('key', $key)->delete();
                    continue;
                }
                $secret = self::isSecret($key);
                RealtimeSetting::query()->updateOrCreate(
                    ['key' => $key],
                    [
                        'value'      => $secret ? Crypt::encryptString($value) : $value,
                        'is_secret'  => $secret,
                        'updated_by' => $userId,
                    ]
                );
            }
        });

        self::flush();
        self::apply();

        return array_keys($clean);
    }

    /**
     * للّوحة والأوامر: القيمة الفعلية ومصدرها. الـ secret بيرجع حالة بس.
     *
     * @return array<string,array{value:?string,source:string,secret:bool}>
     */
    public static function snapshot(): array
    {
        self::apply();
        $db = self::all();
        $out = [];

        foreach (self::SCHEMA as $key => $type) {
            [$group, $name] = array_pad(explode('.', $key, 2), 2, null);
            $fallback = match (true) {
                $key === 'breaker.enabled' => config('realtime.breaker.enabled', true) ? 'on' : 'off', // bool في الـ config، on|off في اللوحة
                $group === 'threshold' => config('realtime.thresholds.' . $name),
                $group === 'pusher'    => in_array($name, ['app_id', 'key', 'secret'], true)
                    ? (self::$basePusher[$name] ?? null)
                    : (self::$basePusher['options'][$name] ?? null),
                default                => config('realtime.' . $key),
            };
            $fallback = $fallback === null ? '' : (string) $fallback;

            $value = $db[$key] ?? ($fallback !== '' ? $fallback : null);
            $secret = $type === 'secret';

            $out[$key] = [
                'value'  => $secret ? null : $value,
                'source' => isset($db[$key]) ? 'db' : ($fallback !== '' ? 'env' : 'none'),
                'secret' => $secret,
            ];
        }

        return $out;
    }

    public static function flush(): void
    {
        self::$memo = null;
        self::$loadedAt = 0;
    }

    /** للاختبارات: ينسى كمان نسخة الـ ENV الأصلية. */
    public static function reset(): void
    {
        self::flush();
        self::$basePusher = null;
    }

    private static function validate(string $key, string $type, ?string $raw): ?string
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return null;
        }
        $fail = fn () => throw new InvalidArgumentException("Invalid value for realtime setting: {$key}");

        $parts = explode(':', $type);
        switch ($parts[0]) {
            case 'enum':
                $value = strtolower($value);
                if ($key === 'mode') {
                    if (in_array($value, ['failover', 'auto-failover', 'auto_failover'], true)) {
                        $value = 'auto';
                    }
                }
                return in_array($value, explode('|', $parts[1]), true) ? $value : $fail();

            case 'int':
                if (!preg_match('/^\d{1,9}$/', $value)) {
                    $fail();
                }
                $n = (int) $value;
                return $n >= (int) $parts[1] && $n <= (int) $parts[2] ? (string) $n : $fail();

            case 'host':
                $value = rtrim((string) preg_replace('#^https?://#i', '', $value), '/');
                return strlen($value) <= 190 && preg_match('/^[A-Za-z0-9.-]+$/', $value) ? $value : $fail();

            default: // str:max | secret
                $max = (int) ($parts[1] ?? 255);
                return strlen($value) <= $max && preg_match('/^[\x21-\x7E]+$/', $value) ? $value : $fail();
        }
    }
}
