<?php

namespace Tests\Unit;

use App\Services\AnonymizerDetectionService as A;
use PHPUnit\Framework\TestCase;

/** قرار حظر VPN/Tor/Proxy (pure: من غير شبكة ولا DB). */
class AnonymizerDecisionTest extends TestCase
{
    private function geo(array $over = []): array
    {
        return array_merge(['status' => 'ok', 'proxy' => false, 'hosting' => false, 'mobile' => false], $over);
    }

    public function test_clean_residential_ip_is_allowed(): void
    {
        $r = A::decide(false, $this->geo());
        $this->assertFalse($r['blocked']);
        $this->assertSame([], $r['reasons']);
    }

    public function test_tor_exit_is_blocked_even_if_geoip_is_down(): void
    {
        $r = A::decide(true, ['status' => 'error']);
        $this->assertTrue($r['blocked']);
        $this->assertSame([A::REASON_TOR], $r['reasons']);
    }

    public function test_proxy_flag_means_vpn(): void
    {
        $r = A::decide(false, $this->geo(['proxy' => true]));
        $this->assertTrue($r['blocked']);
        $this->assertSame([A::REASON_VPN], $r['reasons']);
    }

    public function test_datacenter_ip_is_blocked_and_can_be_relaxed(): void
    {
        $this->assertSame([A::REASON_DATACENTER], A::decide(false, $this->geo(['hosting' => true]))['reasons']);
        $this->assertFalse(A::decide(false, $this->geo(['hosting' => true]), ['block_hosting' => false])['blocked']);
    }

    public function test_multiple_reasons_are_all_reported(): void
    {
        $r = A::decide(true, $this->geo(['proxy' => true, 'hosting' => true]));
        $this->assertSame([A::REASON_TOR, A::REASON_VPN, A::REASON_DATACENTER], $r['reasons']);
    }

    public function test_geoip_outage_fails_open_by_default_and_closed_on_request(): void
    {
        $open = A::decide(false, ['status' => 'error']);
        $this->assertFalse($open['blocked']);
        $this->assertFalse($open['checked']);

        $closed = A::decide(false, null, ['fail_open' => false]);
        $this->assertTrue($closed['blocked']);
        $this->assertSame([A::REASON_UNVERIFIED], $closed['reasons']);
    }

    public function test_tor_list_parsing_normalises_and_skips_garbage(): void
    {
        $map = A::parseTorList("1.2.3.4\r\n2001:0db8:0000:0000:0000:0000:0000:0001\n# comment\nnot-an-ip\n\n5.6.7.8");
        $this->assertArrayHasKey('1.2.3.4', $map);
        $this->assertArrayHasKey('2001:db8::1', $map);
        $this->assertArrayHasKey('5.6.7.8', $map);
        $this->assertCount(3, $map);
        $this->assertSame('2001:db8::1', A::normalizeIp('2001:DB8:0:0:0:0:0:1'));
        $this->assertNull(A::normalizeIp('nope'));
    }
}
