<?php

namespace App\Services\Comms\Drivers;

use App\Services\Comms\SmsMessage;
use App\Services\Comms\SmsResult;

interface SmsDriver
{
    public function name(): string;

    /**
     * الحقول اللي الأدمن بيملاها للسواق ده (للواجهة): key, label_ar, label_en, secret, required, type (text|textarea|select), hint_ar/hint_en, options.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fields(): array;

    /**
     * @param array{sender_id:?string,credentials:array<string,mixed>,options:array<string,mixed>} $cfg
     */
    public function send(SmsMessage $m, array $cfg): SmsResult;
}
