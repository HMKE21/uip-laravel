<?php

namespace App\Services\Comms\Drivers;

use App\Services\Comms\PhoneNumber;
use App\Services\Comms\SmsMessage;
use App\Services\Comms\SmsResult;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** سواق التجربة المجاني: بيسجّل في اللوج إن الرسالة "اتبعتت" من غير ما يبعت فعليًا. نص الـ OTP مبيتكتبش (إلا في local/testing). */
class LogSmsDriver extends BaseSmsDriver
{
    public function name(): string
    {
        return 'log';
    }

    public function fields(): array
    {
        return [];
    }

    public function send(SmsMessage $m, array $cfg): SmsResult
    {
        Log::info('comms.sms[log driver] — NOT actually sent', [
            'to' => PhoneNumber::mask($m->to),
            'sender' => $m->sender,
            // نص الـ OTP مخفي دايمًا إلا في البيئة المحلية/الاختبار (عشان التجربة من غير مزوّد حقيقي).
            'text' => ($m->secret && !app()->environment('local', 'testing')) ? '[hidden]' : $m->text,
        ]);

        return SmsResult::ok('log-' . Str::lower(Str::random(10)));
    }
}
