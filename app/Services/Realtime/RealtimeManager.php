<?php

namespace App\Services\Realtime;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * خطة Pusher الاحتياطي — بند 2: النقطة الوحيدة اللي بتعرف "مين المزوّد النشط دلوقتي".
 *
 * كل broadcast في المنصة (الـ 41 Event + Realtime::toUsers + PostsRealtime + MeetingTransport…)
 * بيعدّي على اتصال 'realtime' (FanOutBroadcaster) اللي بيسأل الكلاس ده يبعت لمين.
 * كده مفيش Event محتاج يتعدّل، وأي Event جديد بيتغطى تلقائياً.
 *
 * مصدر الإعدادات: settings() — من DB (RealtimeSettings، بند 3) والـ ENV/config كـ fallback.
 * القرار نفسه في resolveProviders() دالة نقية (من غير config/cache) عشان تتختبر لوحدها.
 */
final class RealtimeManager
{
    public const REVERB = 'reverb';
    public const PUSHER = 'pusher';
    public const CONNECTION = 'realtime';

    public const MODE_REVERB = 'reverb';
    public const MODE_PUSHER = 'pusher';
    public const MODE_AUTO = 'auto';
    public const MODE_BOTH = 'both';
    public const MODES = [self::MODE_REVERB, self::MODE_PUSHER, self::MODE_AUTO, self::MODE_BOTH];
    public const PROVIDERS = [self::REVERB, self::PUSHER];

    /** @var array<string,array{ok:int,fail:int,last_error:?string,last_at:?int}> عدّادات داخل الـ process (التخزين الدائم في HealthStore — بند 5). */
    private static array $stats = [];

    /**
     * @return array{mode:string,primary:string,backup:string}
     */
    public static function settings(): array
    {
        $mode = self::normalizeMode((string) RealtimeSettings::get('mode', (string) config('realtime.mode', self::MODE_REVERB)));
        $primary = self::normalizeProvider((string) RealtimeSettings::get('primary', (string) config('realtime.primary', self::REVERB)));

        return [
            'mode'    => $mode,
            'primary' => $primary,
            'backup'  => $primary === self::REVERB ? self::PUSHER : self::REVERB,
        ];
    }

    /** اتصال broadcasting الافتراضي متحوّل لـ 'realtime' (بيتم في RealtimeServiceProvider). */
    public static function managed(): bool
    {
        return (string) config('broadcasting.default') === self::CONNECTION;
    }

    /** في مزوّد واحد على الأقل جاهز للإرسال؟ */
    public static function enabled(): bool
    {
        return self::managed() && self::activeProviders() !== [];
    }

    /**
     * المزوّدين اللي هيتبعت لهم دلوقتي (بالترتيب).
     *
     * @return string[]
     */
    public static function activeProviders(): array
    {
        $s = self::settings();

        return self::resolveProviders(
            $s['mode'],
            $s['primary'],
            self::autoActive(),
            [
                self::REVERB => self::isConfigured(self::REVERB),
                self::PUSHER => self::isConfigured(self::PUSHER),
            ]
        );
    }

    /**
     * بند 4: المزوّدين اللي المتصفح محتاج يعرفهم (بالترتيب: الأساسي ثم الاحتياطي).
     * في auto بنضيف الاحتياطي المجهّز عشان الفرونت يقدر يبدّل من غير ما يطلب الـ config تاني.
     *
     * @return string[]
     */
    public static function clientProviders(): array
    {
        $s = self::settings();
        $list = self::activeProviders();

        if ($s['mode'] === self::MODE_AUTO) {
            foreach ([$s['primary'], $s['backup']] as $p) {
                if (!in_array($p, $list, true) && self::isConfigured($p)) {
                    $list[] = $p;
                }
            }
        }

        return $list;
    }

    /**
     * دالة نقية: من الوضع + الأولوية + المزوّد النشط في auto + المزوّدين المجهّزين → قايمة الإرسال.
     * لو المزوّد المطلوب مفاتيحه ناقصة بنرجع لأي مزوّد مجهّز بدل ما الرسايل تضيع
     * (مثلاً وضع pusher قبل ما تتحط المفاتيح → بيكمّل على Reverb).
     *
     * @param array<string,bool> $configured
     * @return string[]
     */
    public static function resolveProviders(string $mode, string $primary, ?string $autoActive, array $configured): array
    {
        $mode = self::normalizeMode($mode);
        $primary = self::normalizeProvider($primary);
        $backup = $primary === self::REVERB ? self::PUSHER : self::REVERB;

        $wanted = match ($mode) {
            self::MODE_REVERB => [self::REVERB],
            self::MODE_PUSHER => [self::PUSHER],
            self::MODE_BOTH   => [$primary, $backup],
            default           => [in_array($autoActive, self::PROVIDERS, true) ? $autoActive : $primary],
        };

        $ready = array_values(array_filter($wanted, fn (string $p) => !empty($configured[$p])));
        if ($ready !== []) {
            return $ready;
        }

        // المطلوب مش مجهّز: ارجع لأي مزوّد مجهّز (الأولوية للـ primary) بدل ما نبعت لمفيش.
        foreach ([$primary, $backup] as $p) {
            if (!empty($configured[$p])) {
                return [$p];
            }
        }

        return [];
    }

    /** مفاتيح المزوّد كاملة (key + secret + app_id)؟ */
    public static function isConfigured(string $provider): bool
    {
        if ($provider === self::PUSHER) {
            RealtimeSettings::apply(); // مفاتيح DB فوق ENV قبل الفحص وقبل بناء الـ driver
        }
        $c = (array) config('broadcasting.connections.' . $provider, []);

        return trim((string) ($c['key'] ?? '')) !== ''
            && trim((string) ($c['secret'] ?? '')) !== ''
            && trim((string) ($c['app_id'] ?? '')) !== '';
    }

    /** المزوّد النشط في وضع auto (بيكتبه محرك القرار — بند 6). null = استخدم الـ primary. */
    public static function autoActive(): ?string
    {
        try {
            $v = Cache::get((string) config('realtime.active_cache_key', 'realtime:active_provider'));

            return is_string($v) && in_array($v, self::PROVIDERS, true) ? $v : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function normalizeMode(string $mode): string
    {
        $mode = strtolower(trim($mode));
        // أسماء بديلة مفهومة (failover = auto)
        if (in_array($mode, ['failover', 'auto-failover', 'auto_failover'], true)) {
            return self::MODE_AUTO;
        }

        return in_array($mode, self::MODES, true) ? $mode : self::MODE_REVERB;
    }

    public static function normalizeProvider(string $provider): string
    {
        $provider = strtolower(trim($provider));

        return in_array($provider, self::PROVIDERS, true) ? $provider : self::REVERB;
    }

    /**
     * نتيجة محاولة publish لمزوّد (بند 5): عدّاد داخل الـ process + تسجيل في HealthStore (بيتكتب بعد الرد، مش وقت البث).
     * $latencyMs = زمن الـ publish الفعلي لو اتقاس.
     */
    public static function recordPublish(string $provider, bool $ok, ?string $error = null, ?int $latencyMs = null): void
    {
        $s = &self::$stats[$provider];
        $s ??= ['ok' => 0, 'fail' => 0, 'last_error' => null, 'last_at' => null];
        $ok ? $s['ok']++ : $s['fail']++;
        $s['last_at'] = time();
        if (!$ok) {
            $s['last_error'] = $error === null ? null : HealthStore::sanitize($error);
            Log::warning('realtime publish failed on ' . $provider . ': ' . $s['last_error']);
        }
        unset($s);

        HealthStore::record($provider, HealthStore::PUBLISH, $ok, $latencyMs, $error);
    }

    /** @return array<string,array{ok:int,fail:int,last_error:?string,last_at:?int}> */
    public static function stats(): array
    {
        return self::$stats;
    }

    public static function resetStats(): void
    {
        self::$stats = [];
    }
}
