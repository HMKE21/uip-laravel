<?php

namespace App\Services\Comms\Drivers;

use App\Services\Comms\SmsMessage;
use App\Services\Comms\SmsResult;

/**
 * TextBee (textbee.dev) — بوابة SMS مفتوحة المصدر: تليفون أندرويد بشريحتك هو اللي بيبعت (من غير مزوّد مدفوع).
 * الطلب: POST {base}/gateway/devices/{deviceId}/send-sms  ·  Header: x-api-key  ·  Body: {recipients:["+20…"], message:"…"}
 * base الافتراضي https://api.textbee.dev/api/v1 — ولو عندك TextBee مستضاف عندك حط رابطه (https بس، ومش عنوان داخلي).
 * ملاحظة: الإرسال بيعدّي على شريحة التليفون، فالسرعة والباقة والتسليم على شريحتك وشروط شركة المحمول.
 */
class TextBeeSmsDriver extends BaseSmsDriver
{
    public const DEFAULT_BASE = 'https://api.textbee.dev/api/v1';

    public function name(): string
    {
        return 'textbee';
    }

    public function fields(): array
    {
        return [
            ['key' => 'api_key', 'label_ar' => 'API key', 'label_en' => 'API key', 'secret' => true, 'required' => true, 'type' => 'text',
                'hint_ar' => 'من لوحة textbee.dev (Generate API Key).', 'hint_en' => 'From the textbee.dev dashboard (Generate API Key).'],
            ['key' => 'device_id', 'label_ar' => 'Device ID', 'label_en' => 'Device ID', 'secret' => false, 'required' => true, 'type' => 'text',
                'hint_ar' => 'رقم التليفون المسجّل في لوحة TextBee.', 'hint_en' => 'The phone registered in the TextBee dashboard.'],
            ['key' => 'base_url', 'label_ar' => 'رابط الـ API (اختياري — للمستضاف عندك)', 'label_en' => 'API base URL (optional — self-hosted)', 'secret' => false, 'required' => false, 'type' => 'text',
                'hint_en' => 'Default: ' . self::DEFAULT_BASE],
        ];
    }

    public static function baseUrl(array $cfg): string
    {
        $b = rtrim(self::cred($cfg, 'base_url'), '/');

        return $b !== '' ? $b : self::DEFAULT_BASE;
    }

    public function send(SmsMessage $m, array $cfg): SmsResult
    {
        $key = self::cred($cfg, 'api_key');
        $device = self::cred($cfg, 'device_id');
        if ($key === '' || $device === '') {
            return SmsResult::fail('not_configured', 'TextBee needs an API key and a device id.');
        }
        $base = self::baseUrl($cfg);
        if ($base !== self::DEFAULT_BASE && ($bad = HttpSmsDriver::urlProblem($base))) {
            return SmsResult::fail('bad_url', $bad);
        }

        try {
            $r = $this->http()->withHeaders(['x-api-key' => $key])->withoutRedirecting()
                ->post($base . '/gateway/devices/' . rawurlencode($device) . '/send-sms', [
                    'recipients' => [$m->to],
                    'message' => $m->text,
                ]);
        } catch (\Throwable $e) {
            return $this->failFromException($e);
        }

        if ($r->successful()) {
            $id = $r->json('data.smsBatchId') ?? $r->json('smsBatchId') ?? $r->json('data.id') ?? $r->json('id');

            return SmsResult::ok(is_scalar($id) ? (string) $id : null);
        }

        $msg = $r->json('message');

        return $this->failFromResponse($r, 'textbee', is_string($msg) && $msg !== '' ? $msg : null);
    }
}
