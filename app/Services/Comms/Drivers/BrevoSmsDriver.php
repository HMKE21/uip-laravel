<?php

namespace App\Services\Comms\Drivers;

use App\Services\Comms\SmsMessage;
use App\Services\Comms\SmsResult;

/** Brevo Transactional SMS. بيحتاج API key (xkeysib-…) ورصيد SMS مشترى (باكجات)، واسم مرسل ≤ 11 حرف. */
class BrevoSmsDriver extends BaseSmsDriver
{
    public function name(): string
    {
        return 'brevo';
    }

    public function fields(): array
    {
        return [
            ['key' => 'api_key', 'label_ar' => 'Brevo API key', 'label_en' => 'Brevo API key', 'secret' => true, 'required' => true, 'type' => 'text',
                'hint_ar' => 'يبدأ بـ xkeysib- (مش مفتاح SMTP).', 'hint_en' => 'Starts with xkeysib- (not an SMTP key).'],
        ];
    }

    public function send(SmsMessage $m, array $cfg): SmsResult
    {
        $key = self::cred($cfg, 'api_key');
        $sender = trim((string) ($m->sender ?? ''));
        if ($key === '' || $sender === '') {
            return SmsResult::fail('not_configured', 'Brevo needs an API key and a sender name.');
        }

        try {
            $r = $this->http()->withHeaders(['api-key' => $key])->post('https://api.brevo.com/v3/transactionalSMS/sms', [
                'sender' => $sender,
                'recipient' => $m->toDigits(),
                'content' => $m->text,
                'type' => 'transactional',
            ]);
        } catch (\Throwable $e) {
            return $this->failFromException($e);
        }

        if ($r->successful()) {
            return SmsResult::ok((string) ($r->json('messageId') ?? $r->json('reference') ?? ''));
        }

        return $this->failFromResponse($r, 'brevo', (string) ($r->json('message') ?: '') ?: null);
    }
}
