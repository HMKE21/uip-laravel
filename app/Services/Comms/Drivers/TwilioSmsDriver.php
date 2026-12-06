<?php

namespace App\Services\Comms\Drivers;

use App\Services\Comms\SmsMessage;
use App\Services\Comms\SmsResult;

class TwilioSmsDriver extends BaseSmsDriver
{
    public function name(): string
    {
        return 'twilio';
    }

    public function fields(): array
    {
        return [
            ['key' => 'account_sid', 'label_ar' => 'Account SID', 'label_en' => 'Account SID', 'secret' => false, 'required' => true, 'type' => 'text'],
            ['key' => 'auth_token', 'label_ar' => 'Auth Token', 'label_en' => 'Auth Token', 'secret' => true, 'required' => true, 'type' => 'text'],
            ['key' => 'messaging_service_sid', 'label_ar' => 'Messaging Service SID (اختياري)', 'label_en' => 'Messaging Service SID (optional)', 'secret' => false, 'required' => false, 'type' => 'text',
                'hint_ar' => 'لو اتحدد بيتستخدم بدل رقم/اسم المرسل.', 'hint_en' => 'When set it is used instead of the sender.'],
        ];
    }

    public function send(SmsMessage $m, array $cfg): SmsResult
    {
        $sid = self::cred($cfg, 'account_sid');
        $token = self::cred($cfg, 'auth_token');
        $service = self::cred($cfg, 'messaging_service_sid');
        $from = trim((string) ($m->sender ?? ''));
        if ($sid === '' || $token === '' || ($service === '' && $from === '')) {
            return SmsResult::fail('not_configured', 'Twilio needs Account SID, Auth Token and a sender (or Messaging Service SID).');
        }

        $form = ['To' => $m->to, 'Body' => $m->text];
        $service !== '' ? $form['MessagingServiceSid'] = $service : $form['From'] = $from;
        if ($m->callbackUrl) {
            $form['StatusCallback'] = $m->callbackUrl; // البند 5: تقرير التسليم
        }

        try {
            $r = $this->http()->withBasicAuth($sid, $token)->asForm()
                ->post('https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages.json', $form);
        } catch (\Throwable $e) {
            return $this->failFromException($e);
        }

        if ($r->successful()) {
            return SmsResult::ok((string) $r->json('sid'));
        }

        $res = $this->failFromResponse($r, 'twilio', (string) ($r->json('message') ?: '') ?: null);
        // البند 5: كود خطأ Twilio الحقيقي (مثلًا 21211 رقم غلط) عشان نتعلّم الأرقام الغلط.
        if (is_numeric($r->json('code'))) {
            $res->errorCode = 'twilio_' . (int) $r->json('code');
        }

        return $res;
    }
}
