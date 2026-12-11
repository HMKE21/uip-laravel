<?php

namespace App\Services\Realtime;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * خطة Pusher الاحتياطي — بند 11: circuit breaker على الـ publish لكل مزوّد.
 *
 * المشكلة: لما مزوّد يقع (Reverb مثلاً)، كل broadcast بيستنى المهلة كاملة (connect/timeout) وبعدين يفشل — فالريكويستات
 * اللي بتبعت events (رسايل، اجتماعات…) بتبطّأ كلها. الـ breaker بعد عدد فشل متتالي بيفتح الدايرة: الإرسال لنفس المزوّد
 * بيفشل فوراً (من غير انتظار) لحد ما تعدّي مدة التبريد، وبعدها بيسمح بمحاولة واحدة (probe) بس:
 * نجحت → الدايرة تقفل ويرجع الإرسال، فشلت → تفتح من جديد لمدة تبريد تانية.
 *
 * مهم:
 *  - الفشل اللي سببه الرسالة نفسها (payload كبير، قناة غلط — PusherLimits::isClientError) مايتحسبش.
 *  - الـ breaker بيحمي الطلبات؛ قرار تبديل المزوّد لسه بتاع FailoverEngine (من الـ health). الاتنين مستقلين:
 *    محاولة الـ probe بتتسجّل في الـ health زي أي publish، فسلسلة الفشل بتفضل "طازة" والـ failover بيشوفها.
 *  - الحالة في file store مشترك (مش Cache العادي لأنه معزول لكل tenant، ومش في ذاكرة الـ process لأن PHP-FPM بيبدأ من الصفر
 *    مع كل ريكويست). لو التخزين اتعطل بنكمّل بذاكرة الـ process — المنصة ماتتكسرش.
 *  - الحالة لكل سيرفر (مش موزّعة): كل سيرفر بيحمي نفسه، وده كفاية لهدفه (تفادي انتظار المهلة).
 *
 * الانتقالات (phase / next) دوال نقية بتتختبر من غير cache ولا وقت النظام.
 */
final class PublishBreaker
{
    public const CLOSED = 'closed';
    public const OPEN = 'open';

    /** نتيجة attempt(): */
    public const GO = 'go';       // مسموح (الدايرة مقفولة)
    public const PROBE = 'probe'; // الدايرة مفتوحة والتبريد خلص: دي محاولة الاختبار الوحيدة
    public const SKIP = 'skip';   // الدايرة مفتوحة: اتفادى المحاولة

    /** @var array<string,array{state:string,failures:int,opened_at:int,opens:int}> بديل لو التخزين المشترك مش شغّال. */
    private static array $local = [];
    private static ?\Illuminate\Contracts\Cache\Repository $store = null;
    private static bool $storeFailed = false;

    // ------------------------------------------------------------------
    // الانتقالات (نقية)
    // ------------------------------------------------------------------

    /** @return array{state:string,failures:int,opened_at:int,opens:int} */
    public static function fresh(): array
    {
        return ['state' => self::CLOSED, 'failures' => 0, 'opened_at' => 0, 'opens' => 0];
    }

    /**
     * @param array{state?:string,failures?:int,opened_at?:int,opens?:int} $s
     * @param array{failure_threshold:int,cooldown_seconds:int} $cfg
     * @return string 'go' (مقفولة) | 'probe' (مفتوحة والتبريد خلص) | 'skip' (مفتوحة وجوه التبريد)
     */
    public static function phase(array $s, int $now, array $cfg): string
    {
        if (($s['state'] ?? self::CLOSED) !== self::OPEN) {
            return self::GO;
        }

        return ($now - (int) ($s['opened_at'] ?? 0)) >= max(1, (int) $cfg['cooldown_seconds']) ? self::PROBE : self::SKIP;
    }

    /**
     * الحالة الجديدة بعد نتيجة محاولة (بعد كل المحاولات المتكررة، مش كل محاولة لوحدها).
     *
     * @param array{state?:string,failures?:int,opened_at?:int,opens?:int} $s
     * @param array{failure_threshold:int,cooldown_seconds:int} $cfg
     * @return array{state:string,failures:int,opened_at:int,opens:int}
     */
    public static function next(array $s, bool $ok, int $now, array $cfg): array
    {
        $s = $s + self::fresh();
        $threshold = max(1, (int) $cfg['failure_threshold']);

        if ($ok) {
            return ['state' => self::CLOSED, 'failures' => 0, 'opened_at' => 0, 'opens' => (int) $s['opens']];
        }

        $failures = (int) $s['failures'] + 1;
        $wasOpen = $s['state'] === self::OPEN;

        // فشل الـ probe (أو وصلنا للعتبة): نفتح/نجدّد التبريد من دلوقتي.
        if ($wasOpen || $failures >= $threshold) {
            return [
                'state'     => self::OPEN,
                'failures'  => $failures,
                'opened_at' => $now,
                'opens'     => (int) $s['opens'] + ($wasOpen ? 0 : 1),
            ];
        }

        return ['state' => self::CLOSED, 'failures' => $failures, 'opened_at' => 0, 'opens' => (int) $s['opens']];
    }

    // ------------------------------------------------------------------
    // التخزين
    // ------------------------------------------------------------------

    /**
     * الإعدادات الفعلية: قيمة اللوحة (RealtimeSettings، بند 10) فوق الـ default من config/realtime.php.
     * لو قراءة الإعدادات فشلت لأي سبب بنكمّل بالـ config (الحماية ما تتعطلش بسبب الإعدادات).
     *
     * @return array{enabled:bool,failure_threshold:int,cooldown_seconds:int,probe_timeout_seconds:int}
     */
    public static function config(): array
    {
        $enabled = (bool) config('realtime.breaker.enabled', true);
        $threshold = (int) config('realtime.breaker.failure_threshold', 5);
        $cooldown = (int) config('realtime.breaker.cooldown_seconds', 15);

        try {
            $enabled = RealtimeSettings::get('breaker.enabled', $enabled ? 'on' : 'off') !== 'off';
            $threshold = RealtimeSettings::int('breaker.failure_threshold', $threshold);
            $cooldown = RealtimeSettings::int('breaker.cooldown_seconds', $cooldown);
        } catch (\Throwable $e) {
            // config فقط
        }

        return [
            'enabled'               => $enabled,
            'failure_threshold'     => max(1, $threshold),
            'cooldown_seconds'      => max(1, $cooldown),
            'probe_timeout_seconds' => max(1, (int) config('realtime.breaker.probe_timeout_seconds', 10)),
        ];
    }

    /**
     * هل نحاول نبعت لـ $provider دلوقتي؟ ولا حاجة هنا بترمي استثناء.
     *
     * @return string self::GO | self::PROBE | self::SKIP
     */
    public static function attempt(string $provider, ?int $now = null): string
    {
        $cfg = self::config();
        if (!$cfg['enabled']) {
            return self::GO;
        }

        $now ??= time();
        $phase = self::phase(self::read($provider), $now, $cfg);
        if ($phase !== self::PROBE) {
            return $phase;
        }

        // ريكويستات كتير ممكن توصل هنا مع بعض: واحد بس ياخد محاولة الاختبار (add ذرّية)، والباقي يتفادى.
        try {
            $granted = self::store()->add('probe:' . $provider, $now, $cfg['probe_timeout_seconds']);
        } catch (\Throwable $e) {
            $granted = true;
        }

        return $granted ? self::PROBE : self::SKIP;
    }

    /**
     * نتيجة نهائية لمحاولة نبعت (بعد الـ retries). $clientError = الرسالة نفسها مرفوضة: مايتحسبش ولا يتغيّر حاجة.
     */
    public static function record(string $provider, bool $ok, bool $clientError = false, ?int $now = null): void
    {
        $cfg = self::config();
        if (!$cfg['enabled'] || $clientError) {
            return;
        }

        $now ??= time();
        $before = self::read($provider);
        $after = self::next($before, $ok, $now, $cfg);
        self::write($provider, $after);

        if ($before['state'] !== $after['state']) {
            Log::warning('realtime circuit ' . $provider . ' ' . ($after['state'] === self::OPEN ? 'OPENED' : 'closed') . ' (failures ' . $after['failures'] . ')');
        }
    }

    /**
     * حالة الدوائر للوحة الأدمن (بند 10) — أرقام وحالات بس.
     *
     * @return array<string,array{state:string,failures:int,opens:int,opened_at:int,next_probe_at:?int}>
     */
    public static function snapshot(?int $now = null): array
    {
        $cfg = self::config();
        $out = [];
        foreach (RealtimeManager::PROVIDERS as $p) {
            $s = self::read($p);
            $out[$p] = [
                'state'         => $s['state'],
                'failures'      => $s['failures'],
                'opens'         => $s['opens'],
                'opened_at'     => $s['opened_at'],
                'next_probe_at' => $s['state'] === self::OPEN ? $s['opened_at'] + $cfg['cooldown_seconds'] : null,
            ];
        }

        return $out;
    }

    /** إعادة التعيين (زرار "اختبار اتصال" في اللوحة، والاختبارات). */
    public static function reset(?string $provider = null): void
    {
        foreach ($provider === null ? RealtimeManager::PROVIDERS : [$provider] as $p) {
            unset(self::$local[$p]);
            try {
                self::store()->forget('state:' . $p);
                self::store()->forget('probe:' . $p);
            } catch (\Throwable $e) {
                // ignore
            }
        }
    }

    /** @return array{state:string,failures:int,opened_at:int,opens:int} */
    private static function read(string $provider): array
    {
        try {
            $s = self::store()->get('state:' . $provider);
            if (is_array($s)) {
                return $s + self::fresh();
            }
        } catch (\Throwable $e) {
            // نكمّل بالنسخة المحلية
        }

        return self::$local[$provider] ?? self::fresh();
    }

    /** @param array{state:string,failures:int,opened_at:int,opens:int} $s */
    private static function write(string $provider, array $s): void
    {
        self::$local[$provider] = $s;
        try {
            self::store()->put('state:' . $provider, $s, 3600);
        } catch (\Throwable $e) {
            // النسخة المحلية كفاية للـ process ده
        }
    }

    /** file store مشترك (مش معزول بالـ tenant): Cache::build بمسار صريح ما بيتأثرش بـ TenantContext::isolateCache. */
    private static function store(): \Illuminate\Contracts\Cache\Repository
    {
        if (self::$store !== null) {
            return self::$store;
        }
        if (self::$storeFailed) {
            throw new \RuntimeException('breaker store unavailable');
        }

        try {
            return self::$store = Cache::build([
                'driver' => (string) config('realtime.breaker.store_driver', 'file'),
                'path'   => (string) (config('realtime.breaker.store_path') ?: storage_path('framework/cache/realtime-breaker')),
            ]);
        } catch (\Throwable $e) {
            self::$storeFailed = true;
            Log::debug('realtime breaker store unavailable: ' . $e->getMessage());
            throw $e;
        }
    }
}
