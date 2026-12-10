<?php

namespace App\Services\Realtime;

/**
 * خطة Pusher الاحتياطي — بند 6: محرك القرار (pure).
 *
 * دوال نقية بالكامل: مفيش cache ولا DB ولا config ولا وقت من النظام (now بييجي كمدخل)،
 * عشان تتختبر لوحدها — نفس فلسفة MeetingTransportService::decide().
 *
 *   healthInput() : يحوّل ناتج HealthMonitor::provider() (بند 5) لمدخلات مسطّحة.
 *   assess()      : حالة مزوّد واحد: healthy | unknown | degraded | down | unavailable (+ الأسباب).
 *   decide()      : مين المزوّد النشط بعد القرار؟ (في وضع auto بس؛ باقي الأوضاع بترجع من غير تبديل).
 *
 * القواعد:
 *   - الأولوية للتحكم اليدوي (force) — بتتخطى كل العتبات والـ dwell.
 *   - "down" (فشل متتالي / نسبة فشل عالية / مستخدمين كتير مش قادرين يتصلوا) → تبديل للمزوّد الأحسن.
 *     بيتخطى min_dwell لو المزوّد التاني سليم تماماً؛ ولو الاتنين وحشين الـ dwell بيمنع التذبذب بينهم.
 *   - "degraded" (بطء بس) → تبديل لمزوّد سليم بس، وبعد min_dwell، ومش أثناء اجتماعات شغّالة (busy).
 *   - مفيش قرار من غير دليل: مزوّد "unknown" (مفيش فحص ولا إرسال ولا تقارير) مش بيتعتبر عطلان.
 *   - الرجوع للـ primary (failback) بعد ما يثبت سليم failback_stable_seconds، وبعد min_dwell،
 *     ومش أثناء اجتماع شغّال — الرجوع في نص اجتماع بيسبّب انقطاع للـ signaling من غير سبب.
 */
final class FailoverDecision
{
    public const HEALTHY = 'healthy';
    public const UNKNOWN = 'unknown';
    public const DEGRADED = 'degraded';
    public const DOWN = 'down';
    public const UNAVAILABLE = 'unavailable'; // مفاتيحه ناقصة: مينفعش نبعت له أصلاً

    /** ترتيب الجودة (الأقل أحسن). */
    private const RANK = [
        self::HEALTHY     => 0,
        self::UNKNOWN     => 1,
        self::DEGRADED    => 2,
        self::DOWN        => 3,
        self::UNAVAILABLE => 4,
    ];

    /** العتبات الافتراضية (بتتدمج مع اللي بيتبعت). */
    public const DEFAULT_THRESHOLDS = [
        'failover_fail_rate_pct'        => 30,
        'failover_latency_ms'           => 2000,
        'failover_consecutive_failures' => 3,
        'failback_stable_seconds'       => 300,
        'min_dwell_seconds'             => 120,
        'min_samples'                   => 10,   // أقل عدد محاولات إرسال في النافذة عشان نسبة الفشل تتعدّ
        'client_fail_rate_pct'          => 50,   // نسبة المستخدمين (المختلفين) اللي فشلوا
        'streak_fresh_seconds'          => 120,  // سلسلة فشل إرسال أقدم من كده بتتجاهل (مفيش traffic يأكدها)
    ];

    /**
     * يحوّل ناتج HealthMonitor::provider() لمدخلات مسطّحة لـ assess().
     *
     * @param array<string,mixed> $m ناتج HealthMonitor::provider()
     * @return array<string,mixed>
     */
    public static function healthInput(array $m, int $now, int $streakFreshSeconds = 120): array
    {
        $publishState = is_array($m['publish_state'] ?? null) ? $m['publish_state'] : null;
        $probeState = is_array($m['probe_state'] ?? null) ? $m['probe_state'] : null;
        $probeFresh = (bool) ($m['probe_fresh'] ?? false);

        // سلسلة فشل الإرسال لازم تكون حديثة، وإلا هي بقايا من وقت مفيش فيه traffic.
        $pubConsec = (int) ($publishState['consecutive_failures'] ?? 0);
        $pubLastFail = isset($publishState['last_fail_at']) ? (int) $publishState['last_fail_at'] : null;
        $pubStreakFresh = $pubConsec > 0 && $pubLastFail !== null && ($now - $pubLastFail) <= $streakFreshSeconds;

        $probeConsec = (int) ($probeState['consecutive_failures'] ?? 0);

        // healthy_since: من إمتى المزوّد سليم من كل المصادر اللي ليها دليل حديث.
        $since = [];
        $unhealthyNow = false;
        if ($probeFresh && $probeState !== null) {
            if ($probeConsec > 0) {
                $unhealthyNow = true;
            } elseif (isset($probeState['healthy_since'])) {
                $since[] = (int) $probeState['healthy_since'];
            }
        }
        if ($publishState !== null) {
            if ($pubStreakFresh) {
                $unhealthyNow = true;
            } elseif ($pubConsec === 0 && isset($publishState['healthy_since'])) {
                $since[] = (int) $publishState['healthy_since'];
            }
        }
        $healthySince = ($unhealthyNow || $since === []) ? null : max($since);

        $latencies = array_filter([
            $m['probe']['avg_ms'] ?? null,
            $m['publish']['avg_ms'] ?? null,
        ], static fn ($v) => $v !== null);

        $pubOk = (int) ($m['publish']['ok'] ?? 0);
        $pubFail = (int) ($m['publish']['fail'] ?? 0);

        return [
            'configured'            => (bool) ($m['configured'] ?? false),
            'probe_fresh'           => $probeFresh,
            'probe_failures'        => $probeFresh ? $probeConsec : 0,
            'publish_failures'      => $pubStreakFresh ? $pubConsec : 0,
            'publish_samples'       => $pubOk + $pubFail,
            'publish_fail_rate_pct' => $m['publish']['fail_rate_pct'] ?? null,
            'latency_ms'            => $latencies === [] ? null : (int) max($latencies),
            'clients_enough'        => (bool) ($m['clients']['enough_evidence'] ?? false),
            'clients_fail_rate_pct' => $m['clients']['fail_rate_pct'] ?? null,
            'healthy_since'         => $healthySince,
        ];
    }

    /**
     * حالة مزوّد واحد.
     *
     * @param array<string,mixed> $h مدخلات healthInput()
     * @param array<string,int|float> $t عتبات
     * @return array{status:string,reasons:string[],usable:bool,healthy_since:?int}
     */
    public static function assess(array $h, array $t): array
    {
        $t += self::DEFAULT_THRESHOLDS;

        if (empty($h['configured'])) {
            return ['status' => self::UNAVAILABLE, 'reasons' => ['not_configured'], 'usable' => false, 'healthy_since' => null];
        }

        $down = [];
        $needFailures = max(1, (int) $t['failover_consecutive_failures']);

        if ((int) ($h['probe_failures'] ?? 0) >= $needFailures) {
            $down[] = 'probe_failed';
        }
        if ((int) ($h['publish_failures'] ?? 0) >= $needFailures) {
            $down[] = 'publish_failed';
        }
        if ((int) ($h['publish_samples'] ?? 0) >= (int) $t['min_samples']
            && ($h['publish_fail_rate_pct'] ?? null) !== null
            && (int) $h['publish_fail_rate_pct'] >= (int) $t['failover_fail_rate_pct']) {
            $down[] = 'publish_fail_rate';
        }
        if (!empty($h['clients_enough'])
            && ($h['clients_fail_rate_pct'] ?? null) !== null
            && (int) $h['clients_fail_rate_pct'] >= (int) $t['client_fail_rate_pct']) {
            $down[] = 'clients_failing';
        }
        if ($down !== []) {
            return ['status' => self::DOWN, 'reasons' => $down, 'usable' => true, 'healthy_since' => null];
        }

        if (($h['latency_ms'] ?? null) !== null && (int) $h['latency_ms'] >= (int) $t['failover_latency_ms']) {
            return ['status' => self::DEGRADED, 'reasons' => ['latency'], 'usable' => true, 'healthy_since' => null];
        }

        $hasEvidence = !empty($h['probe_fresh']) || (int) ($h['publish_samples'] ?? 0) > 0 || !empty($h['clients_enough']);
        if (!$hasEvidence) {
            return ['status' => self::UNKNOWN, 'reasons' => ['no_evidence'], 'usable' => true, 'healthy_since' => null];
        }

        return [
            'status'        => self::HEALTHY,
            'reasons'       => [],
            'usable'        => true,
            'healthy_since' => isset($h['healthy_since']) ? (int) $h['healthy_since'] : null,
        ];
    }

    /**
     * القرار النهائي.
     *
     * @param array{
     *   mode:string, primary:string, current:?string, force:?string,
     *   now:int, changed_at:int, busy:bool,
     *   health:array<string,array<string,mixed>>, thresholds:array<string,int|float>
     * } $in
     * @return array{provider:string,switch:bool,reason:string,assessments:array<string,array<string,mixed>>}
     */
    public static function decide(array $in): array
    {
        $mode = RealtimeManager::normalizeMode((string) ($in['mode'] ?? ''));
        $primary = RealtimeManager::normalizeProvider((string) ($in['primary'] ?? ''));
        $backup = $primary === RealtimeManager::REVERB ? RealtimeManager::PUSHER : RealtimeManager::REVERB;
        $current = in_array($in['current'] ?? null, RealtimeManager::PROVIDERS, true) ? (string) $in['current'] : $primary;
        $now = (int) ($in['now'] ?? 0);
        $changedAt = (int) ($in['changed_at'] ?? 0);
        $busy = !empty($in['busy']);
        $t = (array) ($in['thresholds'] ?? []) + self::DEFAULT_THRESHOLDS;

        $a = [];
        foreach (RealtimeManager::PROVIDERS as $p) {
            $a[$p] = self::assess((array) (($in['health'] ?? [])[$p] ?? []), $t);
        }

        $stay = static fn (string $reason): array => ['provider' => $current, 'switch' => false, 'reason' => $reason, 'assessments' => $a];
        $go = static fn (string $to, string $reason): array => ['provider' => $to, 'switch' => $to !== $current, 'reason' => $reason, 'assessments' => $a];

        // الأوضاع التانية مش بتستخدم المزوّد النشط الأوتوماتيك — مفيش حاجة تتبدّل هنا.
        if ($mode === RealtimeManager::MODE_REVERB || $mode === RealtimeManager::MODE_PUSHER) {
            return $stay('mode_forced');
        }
        if ($mode === RealtimeManager::MODE_BOTH) {
            return $stay('mode_both');
        }

        // 1) تحكم يدوي: أعلى أولوية، بيتخطى العتبات والـ dwell (طالما المزوّد المطلوب مجهّز).
        $force = $in['force'] ?? null;
        if (in_array($force, RealtimeManager::PROVIDERS, true) && $a[$force]['usable']) {
            return $go((string) $force, 'manual_force');
        }

        $other = $current === RealtimeManager::REVERB ? RealtimeManager::PUSHER : RealtimeManager::REVERB;
        $cur = $a[$current];
        $oth = $a[$other];
        $dwellOver = ($now - $changedAt) >= max(0, (int) $t['min_dwell_seconds']);
        $rank = static fn (array $x): int => self::RANK[$x['status']];

        // 2) المزوّد الحالي مفاتيحه اتشالت/ناقصة: مفيش حل غير التاني.
        if (!$cur['usable']) {
            return $oth['usable'] ? $go($other, 'current_unavailable') : $stay('no_provider');
        }

        // 3) عطل فعلي (down).
        if ($cur['status'] === self::DOWN) {
            if (!$oth['usable'] || $rank($oth) >= $rank($cur)) {
                return $stay('all_down'); // مفيش أحسن منه: ماينفعش نتنطط بين اتنين وحشين
            }
            // لو التاني سليم تماماً نتخطى الـ dwell؛ غير كده الـ dwell بيمنع التذبذب.
            if ($oth['status'] === self::HEALTHY || $dwellOver) {
                return $go($other, 'failover:' . ($cur['reasons'][0] ?? 'down'));
            }

            return $stay('dwell');
        }

        // 4) بطء بس (degraded): نبدّل لمزوّد سليم تماماً بس، بهدوء.
        if ($cur['status'] === self::DEGRADED) {
            if ($oth['status'] !== self::HEALTHY) {
                return $stay('degraded_no_better');
            }
            if ($busy) {
                return $stay('busy');
            }

            return $dwellOver ? $go($other, 'failover:latency') : $stay('dwell');
        }

        // 5) الحالي سليم (أو مفيش دليل ضده): رجّع الـ primary لو كنا على الاحتياطي واتعافى وثبت.
        if ($current === $backup) {
            $p = $a[$primary];
            if ($p['status'] === self::HEALTHY && $p['healthy_since'] !== null) {
                $stable = ($now - $p['healthy_since']) >= max(0, (int) $t['failback_stable_seconds']);
                if (!$stable) {
                    return $stay('failback_wait');
                }
                if ($busy) {
                    return $stay('busy');
                }

                return $dwellOver ? $go($primary, 'failback') : $stay('dwell');
            }

            return $stay('on_backup');
        }

        return $stay('ok');
    }
}
