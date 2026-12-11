<?php

namespace App\Services\Realtime;

use Illuminate\Support\Facades\Queue;
use Pusher\Pusher;

/**
 * خطة Pusher الاحتياطي — بند 5: الفحص الدوري لمزوّد واحد (بيتنادى من `php artisan realtime:health`).
 *
 * بيستخدم نفس بروتوكول الـ REST بتاع Pusher (Reverb بيدعمه) بمفاتيح المزوّد نفسه، بـ client مستقل
 * بمهلة قصيرة (realtime.health.probe_timeout) عشان مزوّد واقع ما يعلّقش الفحص:
 *   1) GET /channels  → هل الـ API شغال + مفاتيحنا مقبولة + عدد القنوات المفتوحة.
 *   2) (اختياري) publish حقيقي على قناة صحة — بيختبر مسار الإرسال نفسه. مقفول افتراضياً على Pusher (بيحسب من الحصة).
 *   3) GET /connections (Reverb بس، best-effort) → عدد الاتصالات الحية.
 * + مقاييس السيرفر: تراكم الـ queue وحمل المعالج.
 *
 * النتيجة بتتسجّل في HealthStore (source = probe) وبترجع كمان كـ array. ولا حاجة هنا بترمي استثناء.
 */
final class HealthProbe
{
    /**
     * @return array{ok:bool,latency_ms:?int,error:?string,meta:array<string,mixed>}|null null = المزوّد مش مجهّز (مفيش حاجة تتفحص).
     */
    public static function run(string $provider): ?array
    {
        if (!in_array($provider, RealtimeManager::PROVIDERS, true) || !RealtimeManager::isConfigured($provider)) {
            return null;
        }

        $ok = false;
        $latency = null;
        $error = null;
        $meta = ['channels' => null, 'connections' => null, 'publish_probe' => false] + self::serverMeta();

        try {
            $client = self::client($provider);

            $t0 = hrtime(true);
            // مش getChannels(): الـ SDK بيعمل get_object_vars() على $res->channels، ولما مفيش ولا قناة مفتوحة Reverb
            // بيرجّع channels كـ array فاضي فالـ SDK بيرمي TypeError وبيتحسب فحص فاشل (وده كان ممكن يبدّل المزوّد من غير سبب).
            $res = $client->get('/channels');
            $getMs = self::elapsedMs($t0);
            if (!is_object($res) && !is_array($res)) {
                throw new \RuntimeException('empty response from /channels');
            }
            $channels = is_object($res) ? ($res->channels ?? []) : ($res['channels'] ?? []);
            $meta['channels'] = count((array) $channels);
            $latency = $getMs;

            if (self::publishProbeEnabled($provider)) {
                $meta['publish_probe'] = true;
                $t1 = hrtime(true);
                $client->trigger((string) config('realtime.health.probe_channel', 'realtime-health'), 'health.ping', ['t' => time()]);
                $latency = max($getMs, self::elapsedMs($t1));
            }

            $ok = true;
            $meta['connections'] = self::connections($client, $provider);
        } catch (\Throwable $e) {
            $error = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
            $latency ??= isset($t0) ? self::elapsedMs($t0) : null;
        }

        HealthStore::record($provider, HealthStore::PROBE, $ok, $latency, $error);
        HealthStore::flush();
        HealthStore::saveMeta($provider, $meta + ['probed_at' => time()]);

        return [
            'ok'         => $ok,
            'latency_ms' => $latency,
            'error'      => $error === null ? null : HealthStore::sanitize($error),
            'meta'       => $meta,
        ];
    }

    private static function client(string $provider): Pusher
    {
        if ($provider === RealtimeManager::PUSHER) {
            RealtimeSettings::apply(); // مفاتيح DB فوق ENV
        }
        $c = (array) config('broadcasting.connections.' . $provider, []);
        $options = (array) ($c['options'] ?? []);
        $options['timeout'] = max(1, (int) config('realtime.health.probe_timeout', 5));

        return new Pusher((string) ($c['key'] ?? ''), (string) ($c['secret'] ?? ''), (string) ($c['app_id'] ?? ''), $options);
    }

    private static function publishProbeEnabled(string $provider): bool
    {
        return (bool) config('realtime.health.probe_publish.' . $provider, false);
    }

    /** عدد الاتصالات الحية — Reverb بس، وأي فشل هنا مايأثرش على نتيجة الفحص. */
    private static function connections(Pusher $client, string $provider): ?int
    {
        if ($provider !== RealtimeManager::REVERB) {
            return null;
        }
        try {
            $r = $client->get('/connections');
            $n = is_object($r) ? ($r->connections ?? null) : (is_array($r) ? ($r['connections'] ?? null) : null);

            return is_numeric($n) ? (int) $n : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return array{queue:?int,load:?float} */
    private static function serverMeta(): array
    {
        $queue = null;
        try {
            $queue = (int) Queue::size();
        } catch (\Throwable $e) {
        }

        $load = null;
        if (function_exists('sys_getloadavg')) {
            $l = @sys_getloadavg();
            $load = is_array($l) && isset($l[0]) ? round((float) $l[0], 2) : null;
        }

        return ['queue' => $queue, 'load' => $load];
    }

    private static function elapsedMs(int $t0): int
    {
        return (int) round((hrtime(true) - $t0) / 1_000_000);
    }
}
