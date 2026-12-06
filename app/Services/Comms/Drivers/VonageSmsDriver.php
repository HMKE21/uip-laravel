<?php

namespace App\Services\Comms\Drivers;

use App\Services\Comms\SmsMessage;
use App\Services\Comms\SmsResult;
use App\Services\Comms\SmsText;

class VonageSmsDriver extends BaseSmsDriver
{
    public function name(): string
    {
        return 'vonage';
    }

    public function fields(): array
    {
        return [
            ['key' => 'api_key', 'label_ar' => 'API key', 'label_en' => 'API key', 'secret' => false, 'required' => true, 'type' => 'text'],
            ['key' => 'api_secret', 'label_ar' => 'API secret', 'label_en' => 'API secret', 'secret' => true, 'required' => true, 'type' => 'text'],
        ];
    }

    public function send(SmsMessage $m, array $cfg): SmsResult
    {
        $key = self::cred($cfg, 'api_key');
        $secret = self::cred($cfg, 'api_secret');
        $from = trim((string) ($m->sender ?? ''));
        if ($key === '' || $secret === '' || $from === '') {
            return SmsResult::fail('not_configured', 'Vonage needs API key, API secret and a sender.');
        }

        try {
            $r = $this->http()->asForm()->post('https://rest.nexmo.com/sms/json', [
                'api_key' => $key,
                'api_secret' => $secret,
                'from' => $from,
                'to' => $m->toDigits(),
                'text' => $m->text,
                'type' => SmsText::measure($m->text)['encoding'] === 'ucs2' ? 'unicode' : 'text',
            ]);
        } catch (\Throwable $e) {
            return $this->failFromException($e);
        }

        if (!$r->successful()) {
            return $this->failFromResponse($r, 'vonage');
        }
        $first = $r->json('messages.0') ?: [];
        if ((string) ($first['status'] ?? '') === '0') {
            return SmsResult::ok((string) ($first['message-id'] ?? ''));
        }
        $code = (string) ($first['status'] ?? 'unknown');

        // 1 = throttled, 5 = internal error → مؤقت.
        return SmsResult::fail('vonage_' . $code, (string) ($first['error-text'] ?? 'Vonage rejected the message.'), in_array($code, ['1', '5'], true));
    }
}
