<?php

namespace App\Services\Comms;

/** نتيجة محاولة إرسال من سواق. retryable = فشل مؤقت (شبكة/5xx/429) ينفع يتعاد. */
final class SmsResult
{
    public function __construct(
        public bool $ok,
        public ?string $providerId = null,
        public ?string $errorCode = null,
        public ?string $error = null,
        public bool $retryable = false,
    ) {
    }

    public static function ok(?string $id = null): self
    {
        return new self(true, $id);
    }

    public static function fail(string $code, string $error, bool $retryable = false): self
    {
        return new self(false, null, $code, mb_substr($error, 0, 480), $retryable);
    }
}
