<?php

namespace App\Services\Comms;

/** رسالة SMS جاهزة للإرسال (الرقم E.164). */
final class SmsMessage
{
    public function __construct(
        public string $to,
        public string $text,
        public ?string $sender = null,
        public bool $secret = false,
        public string $reference = '',
        /** البند 5: رابط تقرير التسليم (DLR) الموقّع — Twilio بيستخدمه تلقائيًا؛ null لو APP_URL مش https عام. */
        public ?string $callbackUrl = null,
    ) {
    }

    /** الرقم من غير علامة + (Brevo / Vonage بيحبوه كده). */
    public function toDigits(): string
    {
        return ltrim($this->to, '+');
    }
}
