<?php

namespace App\Support;

/**
 * خطأ متوقّع في UIPull (رابط مش مدعوم، فيديو خاص، حصة خلصت...). الرسالة موجّهة للطالب والـ code ثابت للفرونت.
 * `raw` = أول سطور stderr الأصلية من yt-dlp (للتشخيص في اللوج وفي uipull:probe -v فقط، مبتتبعتش للطالب).
 */
class UIPullException extends \RuntimeException
{
    public function __construct(string $message, private string $errorCode = 'failed', private int $httpStatus = 422, private string $raw = '')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    public function raw(): string
    {
        return $this->raw;
    }
}
