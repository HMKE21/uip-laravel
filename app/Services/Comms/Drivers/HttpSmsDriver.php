<?php

namespace App\Services\Comms\Drivers;

use App\Services\Comms\SmsMessage;
use App\Services\Comms\SmsResult;

/**
 * سواق HTTP عام: يوصّل أي مزوّد SMS (مصري أو غيره) بقالب طلب بيكتبه الأدمن من غير كود.
 * الأماكن اللي بتتبدّل في القالب (في القيم النصية بس): {to} الرقم +20.. · {to_digits} من غير + · {message} · {sender} · {ref}
 *
 * الحقول:
 *  url (https بس) · method (POST|GET) · body_type (json|form|query) · headers (JSON) · body (JSON قالب)
 *  success_contains (اختياري: نص لازم يظهر في الرد) · id_path (اختياري: مسار id الرسالة في رد JSON، مثلًا data.id)
 *
 * حماية SSRF: https بس، ومنع localhost والـ IP الداخلية (بما فيها لو الدومين بيحلّ لـ IP داخلي).
 */
class HttpSmsDriver extends BaseSmsDriver
{
    public function name(): string
    {
        return 'http';
    }

    public function fields(): array
    {
        return [
            ['key' => 'url', 'label_ar' => 'رابط الـ API (https)', 'label_en' => 'API URL (https)', 'secret' => false, 'required' => true, 'type' => 'text'],
            ['key' => 'method', 'label_ar' => 'الطريقة', 'label_en' => 'Method', 'secret' => false, 'required' => true, 'type' => 'select', 'options' => ['POST', 'GET']],
            ['key' => 'body_type', 'label_ar' => 'نوع البيانات', 'label_en' => 'Body type', 'secret' => false, 'required' => true, 'type' => 'select', 'options' => ['json', 'form', 'query']],
            ['key' => 'headers', 'label_ar' => 'Headers (JSON — فيها مفتاح الـ API)', 'label_en' => 'Headers (JSON — holds the API key)', 'secret' => true, 'required' => false, 'type' => 'textarea',
                'hint_ar' => 'مثال: {"Authorization":"Bearer XXXX"}', 'hint_en' => 'Example: {"Authorization":"Bearer XXXX"}'],
            ['key' => 'body', 'label_ar' => 'قالب البيانات (JSON)', 'label_en' => 'Body template (JSON)', 'secret' => false, 'required' => true, 'type' => 'textarea',
                'hint_ar' => 'مثال: {"to":"{to_digits}","text":"{message}","from":"{sender}"}', 'hint_en' => 'Example: {"to":"{to_digits}","text":"{message}","from":"{sender}"}'],
            ['key' => 'success_contains', 'label_ar' => 'نص يدل على النجاح (اختياري)', 'label_en' => 'Success text (optional)', 'secret' => false, 'required' => false, 'type' => 'text'],
            ['key' => 'id_path', 'label_ar' => 'مسار رقم الرسالة في الرد (اختياري)', 'label_en' => 'Message-id path in response (optional)', 'secret' => false, 'required' => false, 'type' => 'text', 'hint_en' => 'e.g. data.id'],
        ];
    }

    /** يتحقق من الرابط (للحفظ وقبل كل إرسال). @return string|null رسالة الخطأ أو null لو سليم */
    public static function urlProblem(string $url): ?string
    {
        $p = parse_url($url);
        if (!$p || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || empty($p['host'])) {
            return 'The URL must be https.';
        }
        $host = strtolower((string) $p['host']);
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return 'Internal hosts are not allowed.';
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (!$ips) {
            return 'The host could not be resolved.';
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return 'The host resolves to a private address.';
            }
        }

        return null;
    }

    public function send(SmsMessage $m, array $cfg): SmsResult
    {
        $url = self::cred($cfg, 'url');
        if ($url === '' || self::cred($cfg, 'body') === '') {
            return SmsResult::fail('not_configured', 'The HTTP driver needs a URL and a body template.');
        }
        if ($bad = self::urlProblem($url)) {
            return SmsResult::fail('bad_url', $bad);
        }

        $method = strtoupper(self::cred($cfg, 'method')) === 'GET' ? 'GET' : 'POST';
        $type = in_array(self::cred($cfg, 'body_type'), ['json', 'form', 'query'], true) ? self::cred($cfg, 'body_type') : 'json';
        $headers = json_decode(self::cred($cfg, 'headers') ?: '{}', true);
        $tpl = json_decode(self::cred($cfg, 'body'), true);
        if (!is_array($tpl) || !is_array($headers)) {
            return SmsResult::fail('bad_template', 'Headers and body template must be valid JSON objects.');
        }

        $map = [
            '{to}' => $m->to, '{to_digits}' => $m->toDigits(), '{message}' => $m->text,
            '{sender}' => (string) ($m->sender ?? ''), '{ref}' => $m->reference,
        ];
        array_walk_recursive($tpl, function (&$v) use ($map) {
            if (is_string($v)) {
                $v = strtr($v, $map);
            }
        });
        array_walk_recursive($headers, function (&$v) use ($map) {
            if (is_string($v)) {
                $v = strtr($v, $map);
            }
        });

        try {
            $req = $this->http()->withHeaders($headers)->withoutRedirecting();
            if ($method === 'GET' || $type === 'query') {
                $r = $req->send($method, $url, ['query' => $tpl]);
            } elseif ($type === 'form') {
                $r = $req->asForm()->send($method, $url, ['form_params' => $tpl]);
            } else {
                $r = $req->asJson()->send($method, $url, ['json' => $tpl]);
            }
        } catch (\Throwable $e) {
            return $this->failFromException($e);
        }

        if (!$r->successful()) {
            return $this->failFromResponse($r, 'http', mb_substr(trim(strip_tags($r->body())), 0, 200) ?: null);
        }
        $need = self::cred($cfg, 'success_contains');
        if ($need !== '' && !str_contains($r->body(), $need)) {
            return SmsResult::fail('provider_rejected', 'Response did not contain the success text: ' . mb_substr(trim(strip_tags($r->body())), 0, 200));
        }
        $id = null;
        if (($path = self::cred($cfg, 'id_path')) !== '') {
            $val = $r->json($path);
            $id = is_scalar($val) ? (string) $val : null;
        }

        return SmsResult::ok($id);
    }
}
