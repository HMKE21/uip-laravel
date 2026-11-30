<?php

namespace App\Services\Deen;

/** خطأ مزامنة بكود ثابت يوصل للفرونت: sync_unavailable (503) | sync_disabled (403) | no_changes / too_many_changes (422). */
class DeenSyncException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
