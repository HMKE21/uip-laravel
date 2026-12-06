<?php

namespace Tests\Unit;

use App\Services\Comms\CommBadNumberService;
use App\Services\Comms\CommCircuitService;
use App\Services\Comms\CommCostService;
use App\Services\Comms\CommDeliveryService;
use Tests\TestCase;

/** البند 5 — منطق صافي (من غير قاعدة بيانات): تصنيف أكواد الأرقام الغلط، توحيد تقارير المزوّدين، توقيع الروابط. */
class CommMonitoringTest extends TestCase
{
    public function test_bad_number_classification(): void
    {
        $this->assertSame('permanent', CommBadNumberService::classify('twilio_21211'));
        $this->assertSame('user_blocked', CommBadNumberService::classify('twilio_21610'));
        $this->assertSame('temporary', CommBadNumberService::classify('twilio_30003'));
        $this->assertSame('permanent', CommBadNumberService::classify('vonage_dlr_9'));
        $this->assertSame('temporary', CommBadNumberService::classify('vonage_dlr_2'));
        $this->assertSame('permanent', CommBadNumberService::classify('brevo_hard_bounce'));
        $this->assertNull(CommBadNumberService::classify('twilio_400'));   // مش بتاع الرقم
        $this->assertNull(CommBadNumberService::classify('not_configured'));
        $this->assertNull(CommBadNumberService::classify(null));
    }

    public function test_dlr_parsers(): void
    {
        $tw = CommDeliveryService::parse('twilio', ['MessageSid' => 'SM1', 'MessageStatus' => 'undelivered', 'ErrorCode' => '30003']);
        $this->assertSame([['provider_id' => 'SM1', 'reference' => null, 'delivered' => false, 'code' => 'twilio_30003']], $tw);
        $this->assertSame([], CommDeliveryService::parse('twilio', ['MessageSid' => 'SM1', 'MessageStatus' => 'queued']));

        $vo = CommDeliveryService::parse('vonage', ['messageId' => 'A1', 'status' => 'failed', 'err-code' => '9']);
        $this->assertSame('vonage_dlr_9', $vo[0]['code']);
        $this->assertTrue(CommDeliveryService::parse('vonage', ['messageId' => 'A1', 'status' => 'delivered'])[0]['delivered']);

        $br = CommDeliveryService::parse('brevo', ['event' => 'hardBounces', 'messageId' => 77]);
        $this->assertSame('brevo_hard_bounce', $br[0]['code']);
        $this->assertSame('77', $br[0]['provider_id']);

        $tb = CommDeliveryService::parse('textbee', ['webhookEvent' => 'MESSAGE_FAILED', 'smsBatchId' => 'B1', 'errorMessage' => 'SIM has no balance']);
        $this->assertSame('dlr_failed', $tb[0]['code']); // عطل التليفون مبيتحسبش على الرقم

        $ht = CommDeliveryService::parse('http', ['reference' => '3f2b8c1e-0000-4000-8000-000000000000', 'status' => 'failed', 'code' => 'invalid_number']);
        $this->assertSame('dlr_invalid_number', $ht[0]['code']);
    }

    public function test_signed_callback_links(): void
    {
        $sig = CommDeliveryService::sign('twilio', 'g');
        $this->assertTrue(CommDeliveryService::verifySig('twilio', 'g', $sig));
        $this->assertFalse(CommDeliveryService::verifySig('twilio', 'u5', $sig));
        $this->assertFalse(CommDeliveryService::verifySig('vonage', 'g', $sig));
        $this->assertFalse(CommDeliveryService::verifySig('nope', 'g', $sig));
    }

    public function test_scope_keys_and_money(): void
    {
        $this->assertSame('g', CommCircuitService::scopeKey(null));
        $this->assertSame('u:12', CommCircuitService::scopeKey(12));
        $this->assertSame('0.0075', CommCostService::fromMicro(7500));
        $this->assertSame('0', CommCostService::fromMicro(0));
    }
}
