<?php

namespace Tests\Unit;

use App\Services\Realtime\FailoverDecision as D;
use App\Services\Realtime\MeetingRealtimeRoom as Room;
use App\Services\Realtime\PublishBreaker as B;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * خطة Pusher الاحتياطي — بند 12: سيناريو "Reverb وقع أثناء اجتماع شغال".
 *
 * ثلاث طبقات بتتصرّف مع بعض، وكلها دوال نقية (من غير DB ولا cache ولا وقت النظام):
 *   1) FailoverDecision::decide()  : المزوّد النشط للمنصة كلها (الرسايل والإشعارات والاجتماعات الجديدة).
 *   2) MeetingRealtimeRoom::decide(): مزوّد الغرفة الشغّالة (بتتحوّل بـ epoch، ومفيش رجوع تلقائي في نص اجتماع).
 *   3) PublishBreaker::phase/next() : الإرسال لمزوّد واقع بيفشل فوراً بدل ما كل ريكويست يستنى المهلة.
 *
 * بنغذّي الطبقتين الأولى والتانية بنفس الـ health عشان نتأكد إنهم متّفقين: مفيش حالة المنصة تقول "Pusher"
 * والغرفة لسه على Reverb الواقع (أو العكس) من غير سبب.
 */
class RealtimeMeetingOutageScenarioTest extends TestCase
{
    private const T0 = 1_000_000;

    /** مزوّد سليم من ساعة. */
    private function healthy(int $now = self::T0, int $sinceAgo = 3600): array
    {
        return [
            'configured' => true, 'probe_fresh' => true, 'probe_failures' => 0, 'publish_failures' => 0,
            'publish_samples' => 50, 'publish_fail_rate_pct' => 0, 'latency_ms' => 80,
            'clients_enough' => false, 'clients_fail_rate_pct' => null, 'healthy_since' => $now - $sinceAgo,
        ];
    }

    /** مزوّد واقع: الفحص والإرسال بيفشلوا ورا بعض ونسبة الفشل 100%. */
    private function down(): array
    {
        return [
            'configured' => true, 'probe_fresh' => true, 'probe_failures' => 4, 'publish_failures' => 4,
            'publish_samples' => 20, 'publish_fail_rate_pct' => 100, 'latency_ms' => null,
            'clients_enough' => true, 'clients_fail_rate_pct' => 90, 'healthy_since' => null,
        ];
    }

    /**
     * يشغّل طبقتين القرار على نفس المدخلات.
     *
     * @param array<string,mixed> $reverb
     * @param array<string,mixed> $pusher
     * @param array<string,mixed> $over
     * @return array{global:array<string,mixed>,room:array<string,mixed>}
     */
    private function tick(array $reverb, array $pusher, int $now, string $current, string $pinned, int $globalChangedAt, int $roomChangedAt, bool $busy, array $over = []): array
    {
        $health = ['reverb' => $reverb, 'pusher' => $pusher];
        $global = D::decide($over + [
            'mode' => 'auto', 'primary' => 'reverb', 'current' => $current, 'force' => null,
            'now' => $now, 'changed_at' => $globalChangedAt, 'busy' => $busy, 'health' => $health, 'thresholds' => [],
        ]);

        $status = [];
        foreach (['reverb', 'pusher'] as $p) {
            $status[$p] = D::assess($health[$p], [])['status'];
        }
        $room = Room::decide([
            'mode' => $over['mode'] ?? 'auto', 'primary' => 'reverb', 'pinned' => $pinned, 'global' => $global['provider'],
            'forced' => $over['force'] ?? null,
            'configured' => ['reverb' => !empty($reverb['configured']), 'pusher' => !empty($pusher['configured'])],
            'status' => $status, 'now' => $now, 'changed_at' => $roomChangedAt,
        ]);

        return ['global' => $global, 'room' => $room];
    }

    // ------------------------------------------------------------------ الحادثة

    #[Test]
    public function a_healthy_platform_does_not_move_anything(): void
    {
        $r = $this->tick($this->healthy(), $this->healthy(), self::T0, 'reverb', 'reverb', self::T0 - 3600, self::T0 - 3600, true);

        $this->assertFalse($r['global']['switch']);
        $this->assertFalse($r['room']['switch']);
        $this->assertSame('reverb', $r['room']['provider']);
    }

    #[Test]
    public function when_reverb_dies_mid_meeting_both_the_platform_and_the_room_move_to_pusher(): void
    {
        $r = $this->tick($this->down(), $this->healthy(), self::T0, 'reverb', 'reverb', self::T0 - 3600, self::T0 - 3600, true);

        // عطل حقيقي بيبدّل حتى لو في اجتماع شغّال (busy بيأجّل البطء والرجوع بس).
        $this->assertTrue($r['global']['switch']);
        $this->assertSame('pusher', $r['global']['provider']);
        $this->assertStringStartsWith('failover:', $r['global']['reason']);

        $this->assertTrue($r['room']['switch']);
        $this->assertSame('pusher', $r['room']['provider']);
        $this->assertSame('provider_down', $r['room']['reason']);
    }

    #[Test]
    public function a_room_that_just_moved_waits_before_moving_again(): void
    {
        // الغرفة اتحوّلت من 30 ثانية: ماتتنططش تاني قبل MIN_DWELL_SECONDS حتى لو المزوّد الحالي وحش.
        $r = $this->tick($this->down(), $this->healthy(), self::T0, 'reverb', 'reverb', self::T0 - 3600, self::T0 - 30, true);

        $this->assertFalse($r['room']['switch']);
        $this->assertSame('dwell', $r['room']['reason']);
    }

    #[Test]
    public function if_both_providers_are_down_nothing_flaps(): void
    {
        $r = $this->tick($this->down(), $this->down(), self::T0, 'reverb', 'reverb', self::T0 - 3600, self::T0 - 3600, true);

        $this->assertFalse($r['global']['switch']);
        $this->assertSame('all_down', $r['global']['reason']);
        $this->assertFalse($r['room']['switch']);
        $this->assertSame('reverb', $r['room']['provider']);
    }

    #[Test]
    public function without_pusher_keys_an_outage_has_nowhere_to_go(): void
    {
        $noPusher = ['configured' => false] + $this->healthy();

        $r = $this->tick($this->down(), $noPusher, self::T0, 'reverb', 'reverb', self::T0 - 3600, self::T0 - 3600, true);

        $this->assertFalse($r['global']['switch']);
        $this->assertFalse($r['room']['switch']);
        $this->assertSame('reverb', $r['room']['provider']); // الرسايل تفضل بتحاول على Reverb بدل ما تتبعت لمفيش
    }

    #[Test]
    public function slowness_alone_never_moves_a_live_meeting(): void
    {
        $slow = ['latency_ms' => 3500] + $this->healthy();

        $r = $this->tick($slow, $this->healthy(), self::T0, 'reverb', 'reverb', self::T0 - 3600, self::T0 - 3600, true);

        $this->assertFalse($r['global']['switch']);
        $this->assertSame('busy', $r['global']['reason']);
        $this->assertFalse($r['room']['switch']); // الغرفة بتتحرك على العطل بس، مش البطء
        $this->assertSame('ok', $r['room']['reason']);

        // نفس البطء من غير اجتماع شغّال: المنصة بتبدّل بهدوء لمزوّد سليم.
        $quiet = $this->tick($slow, $this->healthy(), self::T0, 'reverb', 'reverb', self::T0 - 3600, self::T0 - 3600, false);
        $this->assertTrue($quiet['global']['switch']);
        $this->assertSame('failover:latency', $quiet['global']['reason']);
    }

    // ------------------------------------------------------------------ التعافي

    #[Test]
    public function recovery_never_pulls_a_live_meeting_back_to_reverb(): void
    {
        $now = self::T0 + 900;
        $reverbBack = $this->healthy($now, 600);          // رجع سليم من 10 دقايق (أكتر من failback_stable 5 دقايق)
        $pusher = $this->healthy($now, 900);
        $switchedAt = self::T0;

        $live = $this->tick($reverbBack, $pusher, $now, 'pusher', 'pusher', $switchedAt, $switchedAt, true);

        $this->assertFalse($live['global']['switch']);
        $this->assertSame('busy', $live['global']['reason']); // الرجوع متأجّل لحد ما الاجتماعات تخلص
        $this->assertFalse($live['room']['switch']);          // والغرفة نفسها مفيهاش رجوع تلقائي أصلاً
        $this->assertSame('pusher', $live['room']['provider']);

        // الاجتماعات خلصت: المنصة (الاجتماعات الجديدة) ترجع للأساسي.
        $ended = $this->tick($reverbBack, $pusher, $now, 'pusher', 'pusher', $switchedAt, $switchedAt, false);
        $this->assertTrue($ended['global']['switch']);
        $this->assertSame('reverb', $ended['global']['provider']);
        $this->assertSame('failback', $ended['global']['reason']);
        $this->assertFalse($ended['room']['switch']);         // الغرفة القديمة تفضل على Pusher لحد ما تنتهي
    }

    #[Test]
    public function failback_waits_until_reverb_has_been_stable(): void
    {
        $now = self::T0 + 900;
        $justBack = $this->healthy($now, 60); // سليم من دقيقة بس

        $r = $this->tick($justBack, $this->healthy($now, 900), $now, 'pusher', 'pusher', self::T0, self::T0, false);

        $this->assertFalse($r['global']['switch']);
        $this->assertSame('failback_wait', $r['global']['reason']);
    }

    #[Test]
    public function if_the_backup_fails_after_the_move_the_platform_goes_back_to_the_recovering_primary(): void
    {
        $now = self::T0 + 900;

        $r = $this->tick($this->healthy($now, 600), $this->down(), $now, 'pusher', 'pusher', self::T0, self::T0, true);

        $this->assertTrue($r['global']['switch']);
        $this->assertSame('reverb', $r['global']['provider']);
        $this->assertTrue($r['room']['switch']);
        $this->assertSame('reverb', $r['room']['provider']);
        $this->assertSame('provider_down', $r['room']['reason']);
    }

    // ------------------------------------------------------------------ تحكم الأدمن أثناء الاجتماع

    #[Test]
    public function an_admin_failover_now_moves_the_platform_and_the_room_immediately(): void
    {
        $r = $this->tick($this->healthy(), $this->healthy(), self::T0, 'reverb', 'reverb', self::T0 - 5, self::T0 - 5, true, ['force' => 'pusher']);

        $this->assertSame('manual_force', $r['global']['reason']);
        $this->assertSame('pusher', $r['global']['provider']);
        $this->assertSame('manual_force', $r['room']['reason']);
        $this->assertSame('pusher', $r['room']['provider']);
    }

    #[Test]
    public function an_admin_choosing_a_single_provider_moves_the_room_to_it(): void
    {
        // "Pusher فقط": الغرفة (على Reverb) تتبع الوضع حتى لو Reverb سليم.
        $health = ['reverb' => $this->healthy(), 'pusher' => $this->healthy()];
        $room = Room::decide([
            'mode' => 'pusher', 'primary' => 'reverb', 'pinned' => 'reverb', 'global' => 'pusher', 'forced' => null,
            'configured' => ['reverb' => true, 'pusher' => true],
            'status' => ['reverb' => D::assess($health['reverb'], [])['status'], 'pusher' => D::assess($health['pusher'], [])['status']],
            'now' => self::T0, 'changed_at' => self::T0 - 5,
        ]);

        $this->assertTrue($room['switch']);
        $this->assertSame('pusher', $room['provider']);
        $this->assertSame('mode', $room['reason']);
    }

    #[Test]
    public function in_both_mode_a_room_never_moves(): void
    {
        $r = $this->tick($this->down(), $this->healthy(), self::T0, 'reverb', 'reverb', self::T0 - 3600, self::T0 - 3600, true, ['mode' => 'both']);

        $this->assertFalse($r['global']['switch']);
        $this->assertSame('mode_both', $r['global']['reason']);
        $this->assertFalse($r['room']['switch']);
        $this->assertSame('mode_both', $r['room']['reason']);
    }

    // ------------------------------------------------------------------ الـ circuit breaker أثناء العطل

    #[Test]
    public function the_breaker_makes_sends_to_a_dead_provider_fail_fast_then_probes_once(): void
    {
        $cfg = ['failure_threshold' => 3, 'cooldown_seconds' => 15];
        $s = B::fresh();

        // فشلين: لسه مقفولة (الإرسال مسموح).
        $s = B::next($s, false, self::T0, $cfg);
        $s = B::next($s, false, self::T0 + 1, $cfg);
        $this->assertSame(B::GO, B::phase($s, self::T0 + 2, $cfg));

        // التالت يفتحها: الإرسال بيفشل فوراً من غير انتظار مهلة الاتصال.
        $s = B::next($s, false, self::T0 + 2, $cfg);
        $this->assertSame(B::OPEN, $s['state']);
        $this->assertSame(1, $s['opens']);
        $this->assertSame(B::SKIP, B::phase($s, self::T0 + 10, $cfg));

        // بعد التبريد: محاولة اختبار واحدة. لو فشلت، تبريد جديد من غير ما نعدّ فتحة جديدة.
        $this->assertSame(B::PROBE, B::phase($s, self::T0 + 17, $cfg));
        $s = B::next($s, false, self::T0 + 17, $cfg);
        $this->assertSame(B::OPEN, $s['state']);
        $this->assertSame(1, $s['opens']);
        $this->assertSame(B::SKIP, B::phase($s, self::T0 + 25, $cfg));

        // المزوّد رجع: محاولة الاختبار الجاية تنجح وتقفل الدايرة.
        $this->assertSame(B::PROBE, B::phase($s, self::T0 + 33, $cfg));
        $s = B::next($s, true, self::T0 + 33, $cfg);
        $this->assertSame(B::CLOSED, $s['state']);
        $this->assertSame(0, $s['failures']);
        $this->assertSame(B::GO, B::phase($s, self::T0 + 34, $cfg));
    }

    #[Test]
    public function a_success_in_between_resets_the_failure_streak(): void
    {
        $cfg = ['failure_threshold' => 3, 'cooldown_seconds' => 15];
        $s = B::next(B::next(B::fresh(), false, self::T0, $cfg), false, self::T0 + 1, $cfg);

        // نجاح في النص بيصفّر السلسلة: فشلين + نجاح + فشلين مايفتحوش الدايرة.
        $s = B::next($s, true, self::T0 + 2, $cfg);
        $s = B::next(B::next($s, false, self::T0 + 3, $cfg), false, self::T0 + 4, $cfg);

        $this->assertSame(B::CLOSED, $s['state']);
        $this->assertSame(2, $s['failures']);
    }
}
