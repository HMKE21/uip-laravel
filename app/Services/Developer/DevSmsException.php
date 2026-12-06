<?php

namespace App\Services\Developer;

/** خطأ مجال في Developer SMS API: بيشيل كود قابل للقراءة آليًا (errors.code). */
class DevSmsException extends \DomainException
{
    public function __construct(string $message, public string $devCode = 'error', int $status = 422)
    {
        parent::__construct($message, $status);
    }
}
