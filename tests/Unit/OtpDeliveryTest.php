<?php

namespace Tests\Unit;

use App\Services\Comms\OtpDelivery;
use App\Services\Comms\PhoneNumber;
use App\Services\Comms\SmsText;
use Tests\TestCase;

class OtpDeliveryTest extends TestCase
{
    public function test_sms_text_contains_code_and_fits_a_few_segments(): void
    {
        foreach (array_keys(OtpDelivery::PURPOSES) as $purpose) {
            foreach (['ar', 'en'] as $loc) {
                $t = OtpDelivery::smsText($purpose, '123456', 10, $loc);
                $this->assertStringContainsString('123456', $t);
                $this->assertLessThanOrEqual(3, SmsText::measure($t)['segments'], "$purpose/$loc");
            }
        }
    }

    public function test_only_matching_verified_phone_is_usable(): void
    {
        $e164 = '+201012345678';
        $u = (object) ['phone' => '01012345678', 'phone_verified_at' => now(), 'phone_verified_hash' => PhoneNumber::hash($e164)];
        $this->assertSame($e164, OtpDelivery::verifiedPhone($u));

        // الرقم اتغيّر بعد التوثيق → التوثيق يسقط.
        $changed = (object) ['phone' => '01112345678', 'phone_verified_at' => now(), 'phone_verified_hash' => PhoneNumber::hash($e164)];
        $this->assertNull(OtpDelivery::verifiedPhone($changed));

        // مفيش توثيق.
        $this->assertNull(OtpDelivery::verifiedPhone((object) ['phone' => '01012345678']));
    }
}
