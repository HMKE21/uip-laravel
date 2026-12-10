<?php

namespace App\Services\Realtime;

use App\Models\Meeting;
use Illuminate\Support\Facades\Log;

/**
 * خطة Pusher الاحتياطي — بند 6: الجزء اللي بيشغّل القرار فعلياً (الـ pure منه في FailoverDecision).
 *
 *   evaluate()  : بيتنادى من `realtime:health` بعد كل دورة فحص. يجمع الصحة (HealthMonitor) والعتبات
 *                 (RealtimeSettings) ويقرر تحت قفل صف الحالة، ولو لازم تبديل بيكتبه في FailoverStore
 *                 + سجل الأحداث. النتيجة بتأثر على RealtimeManager::autoActive() مباشرة.
 *   forceTo()   : زرار "Failover الآن" — تبديل يدوي بيفضل ثابت (force) لحد ما الأدمن يعمل failback().
 *   failback()  : زرار "Failback" — بيشيل الـ force ويرجّع الـ primary فوراً.
 *   preview()   : قرار تجريبي من غير ما يتنفّذ (للوحة وللـ CLI).
 *
 * التبديل التلقائي بيتم في وضع auto بس. في reverb / pusher / both المحرك بيسجّل آخر قرار ومايغيّرش المزوّد النشط.
 * ولا method هنا بترمي استثناء: المراقبة والقرار ما يكسروش المنصة.
 */
final class FailoverEngine
{
    /**
     * @return array{decision:?array<string,mixed>,switched:bool,state:?array<string,mixed>}
     */
    public static function evaluate(?int $now = null): array
    {
        $now ??= time();

        try {
            $settings = RealtimeManager::settings();
            [$health, $thresholds] = self::inputs($now);
            $busy = self::busy();
        } catch (\Throwable $e) {
            Log::warning('realtime failover inputs failed: ' . $e->getMessage());

            return ['decision' => null, 'switched' => false, 'state' => null];
        }

        $decision = null;
        $switched = false;

        $state = FailoverStore::apply(function (array $st) use ($now, $settings, $health, $thresholds, $busy, &$decision, &$switched) {
            $from = $st['active'] ?? $settings['primary'];

            $decision = FailoverDecision::decide([
                'mode'       => $settings['mode'],
                'primary'    => $settings['primary'],
                'current'    => $from,
                'force'      => $st['forced'],
                'now'        => $now,
                'changed_at' => $st['changed_at'],
                'busy'       => $busy,
                'health'     => $health,
                'thresholds' => $thresholds,
            ]);

            $update = ['evaluated_at' => $now, 'last_reason' => mb_substr($decision['reason'], 0, 80)];
            $event = null;

            if ($decision['switch']) {
                $switched = true;
                $update['active'] = $decision['provider'];
                $update['changed_at'] = $now;
                $manual = $decision['reason'] === 'manual_force';
                $event = [
                    'from'     => $from,
                    'to'       => $decision['provider'],
                    'source'   => $manual ? 'manual' : 'auto',
                    'reason'   => $decision['reason'],
                    'actor_id' => $manual ? $st['forced_by'] : null,
                    'snapshot' => self::snapshot($decision['assessments'], $health, $busy),
                ];
            }

            return ['state' => $update, 'event' => $event];
        });

        if ($switched && $decision !== null) {
            Log::warning('realtime provider switched to ' . $decision['provider'] . ' (' . $decision['reason'] . ')');
        }

        return ['decision' => $decision, 'switched' => $switched, 'state' => $state];
    }

    /**
     * "Failover الآن": تبديل يدوي فوري للمزوّد المطلوب، وبيفضل ثابت (force) لحد failback().
     * بيتجاهل العتبات والـ dwell — بس مابيقبلش مزوّد مفاتيحه ناقصة.
     *
     * @return array{ok:bool,error?:string,state?:array<string,mixed>}
     */
    public static function forceTo(string $provider, ?int $actorId = null): array
    {
        if (!in_array($provider, RealtimeManager::PROVIDERS, true)) {
            return ['ok' => false, 'error' => 'invalid_provider'];
        }
        if (!RealtimeManager::isConfigured($provider)) {
            return ['ok' => false, 'error' => 'not_configured'];
        }

        return self::manualSwitch($provider, $provider, $actorId, 'manual_force');
    }

    /**
     * "Failback": بيشيل الـ force ويرجّع الـ primary فوراً (لو مجهّز). لو لسه عطلان، التقييم الجاي هيبدّل تاني تلقائياً.
     *
     * @return array{ok:bool,error?:string,state?:array<string,mixed>}
     */
    public static function failback(?int $actorId = null): array
    {
        $primary = RealtimeManager::settings()['primary'];
        if (!RealtimeManager::isConfigured($primary)) {
            return ['ok' => false, 'error' => 'not_configured'];
        }

        return self::manualSwitch($primary, null, $actorId, 'manual_failback');
    }

    /**
     * قرار تجريبي بالحالة الحالية من غير تنفيذ.
     *
     * @return array{decision:?array<string,mixed>,state:array<string,mixed>,busy:bool}
     */
    public static function preview(?int $now = null): array
    {
        $now ??= time();
        $state = FailoverStore::state(true);
        $settings = RealtimeManager::settings();
        [$health, $thresholds] = self::inputs($now);
        $busy = self::busy();

        $decision = FailoverDecision::decide([
            'mode'       => $settings['mode'],
            'primary'    => $settings['primary'],
            'current'    => $state['active'] ?? $settings['primary'],
            'force'      => $state['forced'],
            'now'        => $now,
            'changed_at' => $state['changed_at'],
            'busy'       => $busy,
            'health'     => $health,
            'thresholds' => $thresholds,
        ]);

        return ['decision' => $decision, 'state' => $state, 'busy' => $busy];
    }

    /**
     * العتبات الفعلية (DB ← ENV ← الافتراضي) + مدخلات صحة كل مزوّد.
     *
     * @return array{0:array<string,array<string,mixed>>,1:array<string,int>}
     */
    public static function inputs(int $now): array
    {
        $thresholds = [];
        foreach (FailoverDecision::DEFAULT_THRESHOLDS as $name => $default) {
            $thresholds[$name] = self::threshold($name, (int) $default);
        }

        $health = [];
        foreach (HealthMonitor::snapshot() as $provider => $m) {
            $health[$provider] = FailoverDecision::healthInput($m, $now, $thresholds['streak_fresh_seconds']);
        }

        return [$health, $thresholds];
    }

    /**
     * في اجتماع شغّال دلوقتي؟ (بيأجّل الـ failback والتبديل بسبب البطء — العطل الفعلي مابيتأجّلش.)
     * بيبص على قاعدة المنصة الأم (اللي الـ scheduler شغّال عليها)؛ اجتماعات الـ tenants
     * بتتحمي لاحقاً بتحويل الغرفة كلها بـ epoch (بند 8).
     */
    public static function busy(): bool
    {
        try {
            $window = max(1, (int) config('realtime.failover.busy_window_minutes', 180));

            return Meeting::query()
                ->whereNotNull('started_at')
                ->whereNull('ended_at')
                ->whereNull('cancelled_at')
                ->where('started_at', '>=', now()->subMinutes($window))
                ->exists();
        } catch (\Throwable $e) {
            return false; // مانعطّلش الـ failback لو الجدول مش موجود/القاعدة مشغولة
        }
    }

    /** قيمة العتبة: DB ← config ← الافتراضي (0 مسموح بس لو اتحط صراحة). */
    private static function threshold(string $name, int $default): int
    {
        $v = RealtimeSettings::get('threshold.' . $name);
        if ($v !== null && is_numeric($v)) {
            return (int) $v;
        }
        $c = config('realtime.thresholds.' . $name);

        return is_numeric($c) ? (int) $c : $default;
    }

    /** @return array{ok:bool,error?:string,state?:array<string,mixed>} */
    private static function manualSwitch(string $to, ?string $force, ?int $actorId, string $reason): array
    {
        $now = time();
        $settings = RealtimeManager::settings();
        [$health, $thresholds] = self::inputs($now);
        $busy = self::busy();
        $assess = [];
        foreach (RealtimeManager::PROVIDERS as $p) {
            $assess[$p] = FailoverDecision::assess($health[$p] ?? [], $thresholds);
        }

        $state = FailoverStore::apply(function (array $st) use ($to, $force, $actorId, $reason, $now, $settings, $health, $assess, $busy) {
            $from = $st['active'] ?? $settings['primary'];
            $update = [
                'forced'      => $force,
                'forced_by'   => $force === null ? null : $actorId,
                'forced_at'   => $force === null ? null : $now,
                'last_reason' => $reason,
            ];
            $event = null;
            if ($from !== $to) {
                $update['active'] = $to;
                $update['changed_at'] = $now;
                $event = [
                    'from'     => $from,
                    'to'       => $to,
                    'source'   => 'manual',
                    'reason'   => $reason,
                    'actor_id' => $actorId,
                    'snapshot' => self::snapshot($assess, $health, $busy),
                ];
            }

            return ['state' => $update, 'event' => $event];
        });

        return $state === null ? ['ok' => false, 'error' => 'storage_unavailable'] : ['ok' => true, 'state' => $state];
    }

    /**
     * لقطة للسجل: حالات وأرقام بس (مفيش مفاتيح ولا نصوص أخطاء خام).
     *
     * @param array<string,array<string,mixed>> $assessments
     * @param array<string,array<string,mixed>> $health
     * @return array<string,mixed>
     */
    private static function snapshot(array $assessments, array $health, bool $busy): array
    {
        $out = ['busy' => $busy];
        foreach (RealtimeManager::PROVIDERS as $p) {
            $h = $health[$p] ?? [];
            $out[$p] = [
                'status'                => $assessments[$p]['status'] ?? null,
                'reasons'               => $assessments[$p]['reasons'] ?? [],
                'latency_ms'            => $h['latency_ms'] ?? null,
                'publish_fail_rate_pct' => $h['publish_fail_rate_pct'] ?? null,
                'probe_failures'        => $h['probe_failures'] ?? 0,
                'publish_failures'      => $h['publish_failures'] ?? 0,
                'clients_fail_rate_pct' => $h['clients_fail_rate_pct'] ?? null,
            ];
        }

        return $out;
    }
}
