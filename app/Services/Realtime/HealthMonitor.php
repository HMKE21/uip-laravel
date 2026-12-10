<?php

namespace App\Services\Realtime;

/**
 * خطة Pusher الاحتياطي — بند 5: واجهة القراءة الموحّدة لصحة المزوّدين.
 *
 * بتجمّع ٣ مصادر في صورة واحدة لكل مزوّد، من غير أي قرار:
 *   publish : نتايج الإرسال الحقيقي من المنصة (FanOutBroadcaster)
 *   probe   : الفحص الدوري (HealthProbe) + connections/channels/queue/load
 *   clients : تقارير المتصفحات (مستخدمين مختلفين) — لأن السيرفر لوحده مش بيشوف مشاكل شبكة المستخدم
 *
 * القرار (decide) في بند 6 دالة نقية بتاخد النتيجة دي كمدخلات؛ ولوحة الأدمن (بند 10) بتعرضها.
 */
final class HealthMonitor
{
    /**
     * @return array<string,mixed>
     */
    public static function provider(string $provider): array
    {
        $window = max(1, (int) config('realtime.health.window_minutes', 5));
        $clientWindow = max(1, (int) config('realtime.health.client_window_minutes', 5));
        $minReporters = max(1, (int) config('realtime.health.client_min_reporters', 3));
        $stale = max(10, (int) config('realtime.health.probe_stale_seconds', 180));

        $probeState = HealthStore::state($provider, HealthStore::PROBE);
        $publishState = HealthStore::state($provider, HealthStore::PUBLISH);
        $clients = HealthStore::clientWindow($provider, $clientWindow);

        $lastProbeAt = $probeState ? max((int) ($probeState['last_ok_at'] ?? 0), (int) ($probeState['last_fail_at'] ?? 0)) : 0;

        return [
            'provider'      => $provider,
            'configured'    => RealtimeManager::isConfigured($provider),
            'window_minutes' => $window,
            'publish'       => HealthStore::window($provider, HealthStore::PUBLISH, $window),
            'probe'         => HealthStore::window($provider, HealthStore::PROBE, $window),
            'clients'       => $clients + ['enough_evidence' => $clients['reporters'] >= $minReporters],
            'publish_state' => $publishState,
            'probe_state'   => $probeState,
            // الفحص الدوري واقف (الـ scheduler مش شغال)؟ لو true القرار مايعتمدش على probe.
            'probe_fresh'   => $lastProbeAt > 0 && (time() - $lastProbeAt) <= $stale,
            'meta'          => $probeState['meta'] ?? [],
            'taken_at'      => time(),
        ];
    }

    /**
     * @return array<string,array<string,mixed>> reverb + pusher
     */
    public static function snapshot(): array
    {
        // اللي لسه ما اتكتبش من الـ request الحالي يتكتب الأول عشان الصورة تبقى كاملة.
        HealthStore::flush();

        $out = [];
        foreach (RealtimeManager::PROVIDERS as $p) {
            $out[$p] = self::provider($p);
        }

        return $out;
    }
}
