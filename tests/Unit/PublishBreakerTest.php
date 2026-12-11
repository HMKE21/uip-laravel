<?php

namespace Tests\Unit;

use App\Services\Realtime\PublishBreaker as B;
use PHPUnit\Framework\TestCase;

/** انتقالات الـ circuit breaker (pure: من غير cache ولا وقت النظام) — خطة Pusher بند 11. */
class PublishBreakerTest extends TestCase
{
    private const NOW = 100000;
    private const CFG = ['failure_threshold' => 3, 'cooldown_seconds' => 15];

    public function test_fresh_circuit_is_closed_and_allows(): void
    {
        $this->assertSame(B::GO, B::phase(B::fresh(), self::NOW, self::CFG));
    }

    public function test_failures_below_threshold_keep_it_closed(): void
    {
        $s = B::fresh();
        $s = B::next($s, false, self::NOW, self::CFG);
        $s = B::next($s, false, self::NOW, self::CFG);

        $this->assertSame(B::CLOSED, $s['state']);
        $this->assertSame(2, $s['failures']);
        $this->assertSame(B::GO, B::phase($s, self::NOW, self::CFG));
    }

    public function test_success_resets_the_failure_streak(): void
    {
        $s = B::next(B::next(B::fresh(), false, self::NOW, self::CFG), false, self::NOW, self::CFG);
        $s = B::next($s, true, self::NOW, self::CFG);
        $s = B::next($s, false, self::NOW, self::CFG);

        $this->assertSame(B::CLOSED, $s['state']);
        $this->assertSame(1, $s['failures']);
    }

    public function test_reaching_the_threshold_opens_the_circuit(): void
    {
        $s = B::fresh();
        for ($i = 0; $i < 3; $i++) {
            $s = B::next($s, false, self::NOW, self::CFG);
        }

        $this->assertSame(B::OPEN, $s['state']);
        $this->assertSame(self::NOW, $s['opened_at']);
        $this->assertSame(1, $s['opens']);
    }

    public function test_open_circuit_skips_until_cooldown_then_allows_one_probe(): void
    {
        $s = ['state' => B::OPEN, 'failures' => 3, 'opened_at' => self::NOW, 'opens' => 1];

        $this->assertSame(B::SKIP, B::phase($s, self::NOW + 1, self::CFG));
        $this->assertSame(B::SKIP, B::phase($s, self::NOW + 14, self::CFG));
        $this->assertSame(B::PROBE, B::phase($s, self::NOW + 15, self::CFG));
        $this->assertSame(B::PROBE, B::phase($s, self::NOW + 500, self::CFG));
    }

    public function test_failed_probe_reopens_for_another_cooldown_without_counting_a_new_open(): void
    {
        $s = ['state' => B::OPEN, 'failures' => 3, 'opened_at' => self::NOW, 'opens' => 1];

        $s = B::next($s, false, self::NOW + 20, self::CFG);

        $this->assertSame(B::OPEN, $s['state']);
        $this->assertSame(self::NOW + 20, $s['opened_at']);
        $this->assertSame(1, $s['opens']);
        $this->assertSame(B::SKIP, B::phase($s, self::NOW + 25, self::CFG));
    }

    public function test_successful_probe_closes_the_circuit(): void
    {
        $s = ['state' => B::OPEN, 'failures' => 5, 'opened_at' => self::NOW, 'opens' => 2];

        $s = B::next($s, true, self::NOW + 20, self::CFG);

        $this->assertSame(B::CLOSED, $s['state']);
        $this->assertSame(0, $s['failures']);
        $this->assertSame(2, $s['opens']);
        $this->assertSame(B::GO, B::phase($s, self::NOW + 20, self::CFG));
    }
}
