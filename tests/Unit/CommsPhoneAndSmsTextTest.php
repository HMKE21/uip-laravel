<?php

namespace Tests\Unit;

use App\Services\Comms\PhoneNumber;
use App\Services\Comms\SmsText;
use PHPUnit\Framework\TestCase;

class CommsPhoneAndSmsTextTest extends TestCase
{
    public function test_egyptian_numbers_are_normalized_to_e164(): void
    {
        foreach (['01012345678', '+201012345678', '00201012345678', '201012345678', '010 1234 5678'] as $raw) {
            $this->assertSame('+201012345678', PhoneNumber::normalize($raw, '20'), $raw);
        }
    }

    public function test_invalid_numbers_are_rejected(): void
    {
        foreach (['', 'abc', '0212345678', '01312345678', '123'] as $raw) {
            $this->assertNull(PhoneNumber::normalize($raw, '20'), $raw);
        }
    }

    public function test_country_allow_list_and_mask(): void
    {
        $this->assertSame('20', PhoneNumber::allowedCountry('+201012345678', ['20']));
        $this->assertNull(PhoneNumber::allowedCountry('+966501234567', ['20']));
        $this->assertSame('+201*******78', PhoneNumber::mask('+201012345678'));
    }

    public function test_sms_segments(): void
    {
        $this->assertSame(1, SmsText::measure(str_repeat('a', 160))['segments']);
        $this->assertSame(2, SmsText::measure(str_repeat('a', 161))['segments']);
        $this->assertSame('ucs2', SmsText::measure('مرحبا')['encoding']);
        $this->assertSame(1, SmsText::measure(str_repeat('ب', 70))['segments']);
        $this->assertSame(2, SmsText::measure(str_repeat('ب', 71))['segments']);
    }
}
