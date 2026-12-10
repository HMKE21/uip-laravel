<?php

namespace Tests\Unit;

use App\Services\Realtime\FailoverDecision as D;
use PHPUnit\Framework\TestCase;

/** قرار Reverb <-> Pusher (pure: من غير DB ولا cache ولا وقت النظام) — خطة Pusher بند 6. */
class RealtimeFailoverDecisionTest extends TestCase
{
    private const NOW = 100000;

    private function healthy(array $over = []): array
    {
        return $over + [
            'configured' => true, 'probe_fresh' => true, 'probe_failures' => 0, 'publish_failures' => 0,
            'publish_samples' => 50, 'publish_fail_rate_pct' => 0, 'latency_ms' => 80,
            'clients_enough' => false, 'clients_fail_rate_pct' => null, 'healthy_since' => self::NOW - 3600,
        ];
    }

    /** @param array<string,mixed> $over */
    private function decide(array $over = [], array $reverb = [], array $pusher = []): array
    {
        return D::decide($over + [
            'mode' => 'auto', 'primary' => 'reverb', 'current' => 'reverb', 'force' => null,
            'now' => self::NOW, 'changed_at' => self::NOW - 3600, 'busy' => false,
            'health' => ['reverb' => $this->healthy($reverb), 'pusher' => $this->healthy($pusher)],
            'thresholds' => [],
        ]);
    }

    // ---------------------------------------------------------------- assess

    public function test_assess_levels(): void
    {
        $t = [];
        $this->assertSame(D::HEALTHY, D::assess($this->healthy(), $t)['status']);
        $this->assertSame(D::UNAVAILABLE, D::assess($this->healthy(['configured' => false]), $t)['status']);
        $this->assertSame(D::DEGRADED, D::assess($this->healthy(['latency_ms' => 2500]), $t)['status']);
        $this->assertSame(D::DOWN, D::assess($this->healthy(['probe_failures' => 3]), $t)['status']);
        $this->assertSame(D::DOWN, D::assess($this->healthy(['publish_failures' => 3]), $t)['status']);
    }

    public function test_two_failures_are_not_an_outage_yet(): void
    {
        $this->assertSame(D::HEALTHY, D::assess($this->healthy(['probe_failures' => 2, 'publish_failures' => 2]), [])['status']);
    }

    public function test_fail_rate_needs_enough_samples(): void
    {
        $this->assertSame(D::HEALTHY, D::assess($this->healthy(['publish_samples' => 4, 'publish_fail_rate_pct' => 75]), [])['status']);
        $r = D::assess($this->healthy(['publish_samples' => 40, 'publish_fail_rate_pct' => 30]), []);
        $this->assertSame(D::DOWN, $r['status']);
        $this->assertSame(['publish_fail_rate'], $r['reasons']);
    }

    public function test_clients_count_only_with_enough_evidence(): void
    {
        $bad = ['clients_fail_rate_pct' => 80];
        $this->assertSame(D::HEALTHY, D::assess($this->healthy($bad + ['clients_enough' => false]), [])['status']);
        $this->assertSame(D::DOWN, D::assess($this->healthy($bad + ['clients_enough' => true]), [])['status']);
    }

    public function test_no_evidence_is_unknown_not_down(): void
    {
        $r = D::assess($this->healthy(['probe_fresh' => false, 'publish_samples' => 0, 'publish_fail_rate_pct' => null, 'healthy_since' => null]), []);
        $this->assertSame(D::UNKNOWN, $r['status']);
        $this->assertTrue($r['usable']);
    }

    public function test_thresholds_are_respected(): void
    {
        $this->assertSame(D::DOWN, D::assess($this->healthy(['probe_failures' => 1]), ['failover_consecutive_failures' => 1])['status']);
        $this->assertSame(D::HEALTHY, D::assess($this->healthy(['latency_ms' => 2500]), ['failover_latency_ms' => 5000])['status']);
    }

    // ---------------------------------------------------------------- healthInput

    public function test_health_input_maps_monitor_output(): void
    {
        $m = [
            'configured' => true, 'probe_fresh' => true,
            'publish' => ['ok' => 8, 'fail' => 2, 'fail_rate_pct' => 20, 'avg_ms' => 120, 'max_ms' => 400],
            'probe' => ['ok' => 5, 'fail' => 0, 'fail_rate_pct' => 0, 'avg_ms' => 300, 'max_ms' => 350],
            'clients' => ['reporters' => 4, 'failed' => 1, 'fail_rate_pct' => 25, 'avg_handshake_ms' => 90, 'enough_evidence' => true],
            'publish_state' => ['consecutive_failures' => 0, 'healthy_since' => self::NOW - 600, 'last_fail_at' => self::NOW - 700],
            'probe_state' => ['consecutive_failures' => 0, 'healthy_since' => self::NOW - 900, 'last_fail_at' => null],
        ];
        $h = D::healthInput($m, self::NOW);
        $this->assertSame(10, $h['publish_samples']);
        $this->assertSame(300, $h['latency_ms']);               // أسوأ متوسط
        $this->assertSame(self::NOW - 600, $h['healthy_since']); // الأحدث (كل المصادر لازم تكون سليمة)
        $this->assertTrue($h['clients_enough']);
    }

    public function test_stale_publish_failure_streak_is_ignored(): void
    {
        $m = [
            'configured' => true, 'probe_fresh' => true,
            'publish' => ['ok' => 0, 'fail' => 0], 'probe' => ['avg_ms' => 50],
            'clients' => ['enough_evidence' => false, 'fail_rate_pct' => null],
            'publish_state' => ['consecutive_failures' => 5, 'healthy_since' => null, 'last_fail_at' => self::NOW - 3000],
            'probe_state' => ['consecutive_failures' => 0, 'healthy_since' => self::NOW - 1000],
        ];
        $h = D::healthInput($m, self::NOW);
        $this->assertSame(0, $h['publish_failures']);
        $this->assertSame(self::NOW - 1000, $h['healthy_since']);

        $m['publish_state']['last_fail_at'] = self::NOW - 20; // لسه بيفشل دلوقتي
        $h = D::healthInput($m, self::NOW);
        $this->assertSame(5, $h['publish_failures']);
        $this->assertNull($h['healthy_since']);
    }

    // ---------------------------------------------------------------- decide

    public function test_everything_healthy_stays_put(): void
    {
        $d = $this->decide();
        $this->assertFalse($d['switch']);
        $this->assertSame('reverb', $d['provider']);
        $this->assertSame('ok', $d['reason']);
    }

    public function test_non_auto_modes_never_switch(): void
    {
        foreach (['reverb', 'pusher', 'both'] as $mode) {
            $d = $this->decide(['mode' => $mode], ['probe_failures' => 9]);
            $this->assertFalse($d['switch'], $mode);
        }
    }

    public function test_outage_fails_over_to_healthy_backup_ignoring_dwell(): void
    {
        $d = $this->decide(['changed_at' => self::NOW - 5], ['probe_failures' => 3]);
        $this->assertTrue($d['switch']);
        $this->assertSame('pusher', $d['provider']);
        $this->assertSame('failover:probe_failed', $d['reason']);
    }

    public function test_both_down_does_not_flap(): void
    {
        $d = $this->decide([], ['probe_failures' => 3], ['probe_failures' => 3]);
        $this->assertFalse($d['switch']);
        $this->assertSame('all_down', $d['reason']);
    }

    public function test_down_to_unknown_needs_dwell(): void
    {
        $unknown = ['probe_fresh' => false, 'publish_samples' => 0, 'publish_fail_rate_pct' => null, 'healthy_since' => null];
        $recent = $this->decide(['changed_at' => self::NOW - 10], ['publish_failures' => 3], $unknown);
        $this->assertFalse($recent['switch']);
        $this->assertSame('dwell', $recent['reason']);

        $old = $this->decide([], ['publish_failures' => 3], $unknown);
        $this->assertTrue($old['switch']);
    }

    public function test_latency_switches_only_to_a_healthy_provider_after_dwell(): void
    {
        $slow = ['latency_ms' => 3000];
        $this->assertTrue($this->decide([], $slow)['switch']);
        $this->assertSame('dwell', $this->decide(['changed_at' => self::NOW - 10], $slow)['reason']);
        $this->assertSame('degraded_no_better', $this->decide([], $slow, ['latency_ms' => 3500])['reason']);
    }

    public function test_latency_switch_waits_while_meetings_are_live_but_outage_does_not(): void
    {
        $this->assertSame('busy', $this->decide(['busy' => true], ['latency_ms' => 3000])['reason']);
        $this->assertTrue($this->decide(['busy' => true], ['probe_failures' => 3])['switch']);
    }

    public function test_failback_after_stable_period(): void
    {
        $base = ['current' => 'pusher'];
        $this->assertSame('failback', $this->decide($base)['reason']);
        $this->assertSame('reverb', $this->decide($base)['provider']);

        $young = ['healthy_since' => self::NOW - 60];
        $d = $this->decide($base, $young);
        $this->assertFalse($d['switch']);
        $this->assertSame('failback_wait', $d['reason']);
    }

    public function test_failback_respects_dwell_and_live_meetings(): void
    {
        $this->assertSame('dwell', $this->decide(['current' => 'pusher', 'changed_at' => self::NOW - 30])['reason']);
        $this->assertSame('busy', $this->decide(['current' => 'pusher', 'busy' => true])['reason']);
    }

    public function test_failback_needs_primary_to_be_proven_healthy(): void
    {
        $unknown = ['probe_fresh' => false, 'publish_samples' => 0, 'publish_fail_rate_pct' => null, 'healthy_since' => null];
        $d = $this->decide(['current' => 'pusher'], $unknown);
        $this->assertFalse($d['switch']);
        $this->assertSame('on_backup', $d['reason']);
    }

    public function test_backup_failing_while_primary_recovering_fails_over_back(): void
    {
        $d = $this->decide(['current' => 'pusher'], ['healthy_since' => self::NOW - 20], ['probe_failures' => 4]);
        $this->assertTrue($d['switch']);
        $this->assertSame('reverb', $d['provider']);
    }

    public function test_primary_can_be_pusher(): void
    {
        $d = $this->decide(['primary' => 'pusher', 'current' => 'reverb']);
        $this->assertSame('failback', $d['reason']);
        $this->assertSame('pusher', $d['provider']);
    }

    public function test_manual_force_wins_over_everything(): void
    {
        $d = $this->decide(['force' => 'pusher', 'changed_at' => self::NOW - 1, 'busy' => true], [], ['probe_failures' => 9]);
        $this->assertTrue($d['switch']);
        $this->assertSame('pusher', $d['provider']);
        $this->assertSame('manual_force', $d['reason']);
    }

    public function test_force_is_held_not_overridden_by_failback(): void
    {
        $d = $this->decide(['force' => 'pusher', 'current' => 'pusher']);
        $this->assertFalse($d['switch']);
        $this->assertSame('manual_force', $d['reason']);
    }

    public function test_force_to_unconfigured_provider_is_ignored(): void
    {
        $d = $this->decide(['force' => 'pusher'], [], ['configured' => false]);
        $this->assertFalse($d['switch']);
        $this->assertSame('reverb', $d['provider']);
    }

    public function test_unconfigured_current_moves_to_the_other(): void
    {
        $d = $this->decide(['current' => 'pusher'], [], ['configured' => false]);
        $this->assertTrue($d['switch']);
        $this->assertSame('current_unavailable', $d['reason']);
        $this->assertSame('no_provider', $this->decide([], ['configured' => false], ['configured' => false])['reason']);
    }

    public function test_decide_returns_assessments_for_logging(): void
    {
        $d = $this->decide([], ['probe_failures' => 3]);
        $this->assertSame(D::DOWN, $d['assessments']['reverb']['status']);
        $this->assertSame(D::HEALTHY, $d['assessments']['pusher']['status']);
    }
}
