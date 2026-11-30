<?php

namespace App\Services\Deen;

use RuntimeException;

/** خطأ متوقع في سير المراجعة (انتقال غير مسموح، مصدر مش موجود...). الكنترولر بيحوّله لـ apiError بالـ code والـ status. */
class DeenReviewException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $httpStatus = 422)
    {
        parent::__construct($message);
    }
}
