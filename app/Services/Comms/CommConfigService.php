<?php

namespace App\Services\Comms;

use App\Services\Comms\Drivers\BrevoSmsDriver;
use App\Services\Comms\Drivers\HttpSmsDriver;
use App\Services\Comms\Drivers\LogSmsDriver;
use App\Services\Comms\Drivers\SmsDriver;
use App\Services\Comms\Drivers\TextBeeSmsDriver;
use App\Services\Comms\Drivers\TwilioSmsDriver;
use App\Services\Comms\Drivers\VonageSmsDriver;
use App\Services\MailConfigService;
use Illuminate\Support\Facades\DB;

/**
 * إعدادات مزوّد الـ SMS: صف عام (university_id = NULL) + override اختياري لكل جامعة.
 * الأسرار (مفاتيح/توكنات/Headers) بتتخزن JSON مشفّر بـ APP_KEY (نفس طريقة إعدادات الإيميل) ومبترجعش للواجهة أبدًا — بترجع «موجود/مش موجود» بس.
 * الجامعة اللي ليها override مفعّل بتاخده؛ غير كده بتاخد الإعداد العام.
 */
class CommConfigService
{
    /** @return array<string, SmsDriver> */
    public function drivers(): array
    {
        $all = [
            'log' => new LogSmsDriver(),
            'twilio' => new TwilioSmsDriver(),
            'brevo' => new BrevoSmsDriver(),
            'vonage' => new VonageSmsDriver(),
            'textbee' => new TextBeeSmsDriver(),
            'http' => new HttpSmsDriver(),
        ];

        return array_intersect_key($all, array_flip((array) config('comms.drivers', array_keys($all))));
    }

    public function driver(string $name): ?SmsDriver
    {
        return $this->drivers()[$name] ?? null;
    }

    private function row(?int $universityId): ?object
    {
        return DB::table('comm_provider_configs')->where('channel', 'sms')
            ->when($universityId, fn ($q) => $q->where('university_id', $universityId), fn ($q) => $q->whereNull('university_id'))
            ->first();
    }

    /** @return array<string,mixed> */
    private function creds(?object $row): array
    {
        if (!$row || !$row->credentials) {
            return [];
        }
        $arr = json_decode(MailConfigService::decryptSecret((string) $row->credentials), true);

        return is_array($arr) ? $arr : [];
    }

    /**
     * الإعداد الفعّال للإرسال (بالأسرار المفكوكة): override الجامعة المفعّل، وإلا العام المفعّل، وإلا null (SMS مش متظبط).
     *
     * @return array{driver:string,sender_id:?string,credentials:array<string,mixed>,options:array<string,mixed>,scope:string}|null
     */
    public function resolve(?int $universityId): ?array
    {
        $tenants = app(CommTenantService::class);
        foreach ([$universityId ? ['university', $universityId] : null, ['global', null]] as $try) {
            if (!$try) {
                continue;
            }
            // البند 4: جامعة الأدمن منعها من مزوّد المنصة العام → لازم يبقى ليها مزوّد خاص.
            if ($try[0] === 'global' && $universityId && !$tenants->allowGlobalProvider($universityId)) {
                continue;
            }
            $row = $this->row($try[1]);
            if ($row && $row->enabled && $this->driver((string) $row->driver)) {
                return [
                    'driver' => (string) $row->driver,
                    // Sender ID الجامعة بيتطبّق على مزوّد المنصة؛ مزوّد الجامعة الخاص ليه Sender ID بتاعه.
                    'sender_id' => ($try[0] === 'global' && $universityId ? $tenants->senderOverride($universityId) : null) ?: ($row->sender_id ?: null),
                    'credentials' => $this->creds($row),
                    'options' => $row->options ? (json_decode((string) $row->options, true) ?: []) : [],
                    'scope' => $try[0],
                ];
            }
        }

        return null;
    }

    /** للواجهة: إعداد نطاق واحد من غير أسرار. */
    public function present(?int $universityId): array
    {
        $row = $this->row($universityId);
        $driverName = $row ? (string) $row->driver : 'log';
        $creds = $this->creds($row);

        $fields = [];
        foreach (($this->driver($driverName)?->fields() ?? []) as $f) {
            $val = (string) ($creds[$f['key']] ?? '');
            $fields[] = $f + ($f['secret']
                ? ['has_value' => $val !== '', 'hint' => $val !== '' ? '••••' . mb_substr($val, -2) : null]
                : ['value' => $val]);
        }

        return [
            'scope' => $universityId ? 'university' : 'global',
            'university_id' => $universityId,
            'exists' => (bool) $row,
            'driver' => $driverName,
            'sender_id' => $row?->sender_id,
            'enabled' => $row ? (bool) $row->enabled : false,
            'fields' => $fields,
            'updated_at' => $row?->updated_at,
        ];
    }

    /** معلومات عرض السواقين في الواجهة (اسم، نوع التكلفة، ملاحظة، رابط). */
    private const META = [
        'log' => ['label' => 'Log (test)', 'cost' => 'free', 'url' => null,
            'note_ar' => 'مجاني للتجربة: بيسجّل في اللوج ومبيبعتش فعليًا.', 'note_en' => 'Free for testing: logs only, nothing is actually sent.'],
        'textbee' => ['label' => 'TextBee', 'cost' => 'free_self_hosted', 'url' => 'https://app.textbee.dev',
            'note_ar' => 'مفتوح المصدر: هاتف أندرويد بشريحتك هو الذي يرسل. توجد باقة مجانية، والتكلفة الفعلية على باقة الشريحة.', 'note_en' => 'Open source: your Android phone and SIM send the messages. Has a free tier; real cost is your SIM plan.'],
        'twilio' => ['label' => 'Twilio', 'cost' => 'paid', 'url' => 'https://www.twilio.com',
            'note_ar' => 'مدفوع (يوجد رصيد تجريبي لأرقام موثّقة فقط).', 'note_en' => 'Paid (trial credit only to verified numbers).'],
        'vonage' => ['label' => 'Vonage', 'cost' => 'paid', 'url' => 'https://www.vonage.com',
            'note_ar' => 'مدفوع (يوجد رصيد تجريبي لأرقام موثّقة فقط).', 'note_en' => 'Paid (trial credit only to verified numbers).'],
        'brevo' => ['label' => 'Brevo SMS', 'cost' => 'paid', 'url' => 'https://www.brevo.com',
            'note_ar' => 'يتطلب باقة SMS مشتراة، واسم مرسل حتى 11 حرفًا.', 'note_en' => 'Needs a purchased SMS pack and a sender name up to 11 chars.'],
        'http' => ['label' => 'Custom HTTP', 'cost' => 'varies', 'url' => null,
            'note_ar' => 'أي مزوّد (مصري أو غيره) بقالب طلب من غير كود.', 'note_en' => 'Any provider (Egyptian or other) via a request template, no code.'],
    ];

    /** وصف كل السواقين وحقولهم (لاختيار السواق في الواجهة). */
    public function catalog(): array
    {
        $out = [];
        foreach ($this->drivers() as $name => $d) {
            $out[] = ['driver' => $name, 'fields' => $d->fields()] + (self::META[$name] ?? ['label' => $name, 'cost' => 'varies', 'url' => null]);
        }

        return $out;
    }

    /**
     * يحفظ إعداد نطاق. الأسرار الفاضية = سيب القديم. بيرجّع ['ok'=>bool, 'error'=>?string].
     *
     * @param array{driver?:string,sender_id?:?string,enabled?:bool,credentials?:array<string,mixed>} $in
     */
    public function save(?int $universityId, array $in, ?int $byUserId): array
    {
        $name = (string) ($in['driver'] ?? '');
        $driver = $this->driver($name);
        if (!$driver) {
            return ['ok' => false, 'error' => 'Unknown SMS driver.'];
        }
        $sender = trim((string) ($in['sender_id'] ?? ''));
        if ($sender !== '' && !preg_match('/^([A-Za-z0-9]{1,11}|\+?\d{1,15})$/', $sender)) {
            return ['ok' => false, 'error' => 'Sender ID must be up to 11 letters/digits (no spaces) or a phone number.'];
        }

        $existing = $this->row($universityId);
        $old = ($existing && (string) $existing->driver === $name) ? $this->creds($existing) : [];
        $incoming = (array) ($in['credentials'] ?? []);
        $enabled = array_key_exists('enabled', $in) ? (bool) $in['enabled'] : true;

        $creds = [];
        foreach ($driver->fields() as $f) {
            $k = $f['key'];
            $val = trim((string) ($incoming[$k] ?? ''));
            if ($val === '' && !empty($f['secret'])) {
                $val = (string) ($old[$k] ?? '');
            }
            if (($f['type'] ?? 'text') === 'select' && $val !== '' && !in_array($val, (array) ($f['options'] ?? []), true)) {
                return ['ok' => false, 'error' => "Invalid value for {$k}."];
            }
            if ($enabled && !empty($f['required']) && $val === '') {
                return ['ok' => false, 'error' => "{$f['label_en']} is required."];
            }
            if ($val !== '') {
                $creds[$k] = $val;
            }
        }

        if ($name === 'brevo' && str_starts_with((string) ($creds['api_key'] ?? ''), 'xsmtpsib-')) {
            return ['ok' => false, 'error' => 'That is a Brevo SMTP key. Use an API key (starts with "xkeysib-").'];
        }
        if ($name === 'textbee' && $enabled && ($creds['base_url'] ?? '') !== '') {
            if ($bad = HttpSmsDriver::urlProblem((string) $creds['base_url'])) {
                return ['ok' => false, 'error' => $bad];
            }
        }
        if ($name === 'http' && $enabled) {
            if ($bad = HttpSmsDriver::urlProblem((string) ($creds['url'] ?? ''))) {
                return ['ok' => false, 'error' => $bad];
            }
            foreach (['headers', 'body'] as $j) {
                if (isset($creds[$j]) && !is_array(json_decode($creds[$j], true))) {
                    return ['ok' => false, 'error' => "{$j} must be a valid JSON object."];
                }
            }
        }

        $row = [
            'driver' => $name,
            'sender_id' => $sender !== '' ? $sender : null,
            'credentials' => $creds ? MailConfigService::encryptSecret(json_encode($creds, JSON_UNESCAPED_UNICODE)) : null,
            'enabled' => $enabled,
            'updated_by_user_id' => $byUserId,
            'updated_at' => now(),
        ];
        if ($existing) {
            DB::table('comm_provider_configs')->where('id', $existing->id)->update($row);
        } else {
            DB::table('comm_provider_configs')->insert($row + ['university_id' => $universityId, 'channel' => 'sms', 'created_at' => now()]);
        }

        return ['ok' => true, 'error' => null];
    }

    public function remove(?int $universityId): void
    {
        DB::table('comm_provider_configs')->where('channel', 'sms')
            ->when($universityId, fn ($q) => $q->where('university_id', $universityId), fn ($q) => $q->whereNull('university_id'))
            ->delete();
    }
}
