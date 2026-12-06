<?php

namespace App\Services\Comms;

use App\Repositories\SettingRepository;
use App\Services\MailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * UIPE Communication Gateway — الواجهة الموحدة للإرسال.
 *
 *   app(Gateway::class)->send(new CommRequest(purpose: 'otp', mode: 'auto', email: ..., phone: ..., smsText: ..., secret: true, ...));
 *
 * الأوضاع (mode):
 *   email | sms | both | email_then_sms (SMS لو الإيميل فشل/مفيش إيميل) | sms_then_email | auto (حسب الغرض)
 * auto: بيقرا مفتاح settings باسم comms_mode_{purpose} (الأدمن يغيّره)، وإلا config('comms.default_modes').
 *
 * - الـ SMS بيعدّي على: توحيد الرقم +20 → الدول المسموحة → حدود الرقم/النطاق → عدّ الشرايح → السواق.
 * - secret (OTP): فوري (مفيش طابور) ونص الرسالة مبيتخزنش في السجل أبدًا.
 * - غير الـ secret لما queue=true: بيتسجّل queued وبيتبعت في الخلفية (SendCommMessageJob) مع إعادة محاولة للفشل المؤقت.
 * - كل محاولة (إيميل أو SMS) ليها صف في comm_messages (الرقم/الإيميل مقنّع + hash).
 *
 * البند 5 (المراقبة والحماية) في مسار الـ SMS:
 *   بادئة محظورة ← رقم غلط/محظور ← (للـ OTP بس) قاطع الدايرة ← حد الـ IP ← حدود الرقم ← الحصة.
 *   وعند النجاح: تكلفة الرسالة بتتسجّل (comm_rates)، وعند الفشل النهائي الرقم بيتعلّم (CommBadNumberService)،
 *   والـ webhook بتاع المزوّد (DLR) بيحدّث التسليم (CommDeliveryService).
 */
class Gateway
{
    private const MODES = ['email', 'sms', 'both', 'email_then_sms', 'sms_then_email'];

    public function __construct(
        private CommConfigService $config,
        private CommLimiter $limiter,
        private SettingRepository $settings,
        private CommQuotaService $quota,
        private CommTenantService $tenants,
        private CommBadNumberService $badNumbers,
        private CommCircuitService $circuits,
        private CommCostService $costs,
    ) {
    }

    public function resolveMode(CommRequest $r): string
    {
        $mode = $r->mode;
        if ($mode === 'auto' || !in_array($mode, self::MODES, true)) {
            // البند 4: override الجامعة للغرض ده (لو موجود) الأول.
            if ($own = $this->tenants->modeFor($r->universityId, str_replace('.', '_', $r->purpose))) {
                return $own;
            }
            $stored = $this->settings->get('comms_mode_' . $r->purpose, 'global', null, null);
            $mode = in_array((string) $stored, self::MODES, true)
                ? (string) $stored
                : (string) (config('comms.default_modes.' . $r->purpose) ?? config('comms.default_modes.default', 'email'));
        }

        return in_array($mode, self::MODES, true) ? $mode : 'email';
    }

    public function send(CommRequest $r): CommResult
    {
        $mode = $this->resolveMode($r);
        $group = (string) Str::uuid();
        $attempts = [];

        // مفيش رقم/إيميل في الطلب → نجيبهم من حساب المستخدم.
        $this->hydrateContact($r);

        $steps = match ($mode) {
            'email' => [['email']],
            'sms' => [['sms']],
            'both' => [['email', 'sms']],
            'email_then_sms' => [['email'], ['sms']],
            default => [['sms'], ['email']], // sms_then_email
        };

        foreach ($steps as $i => $channels) {
            // الخطوة التانية (fallback) بتشتغل بس لو اللي قبلها كلها فشلت.
            if ($i > 0 && array_filter($attempts, fn ($a) => $a['ok'])) {
                break;
            }
            foreach ($channels as $channel) {
                $attempts[] = $channel === 'email' ? $this->sendEmail($r, $group) : $this->sendSms($r, $group);
            }
        }

        $ok = (bool) array_filter($attempts, fn ($a) => $a['ok']);
        if (!$ok) {
            Log::warning('comms.send failed on all channels', ['purpose' => $r->purpose, 'mode' => $mode, 'codes' => array_column($attempts, 'error_code')]);
        }

        return new CommResult($ok, $attempts);
    }

    /** يكمّل رقم/إيميل ناقصين من جدول users (الرقم بيتوحّد بعدين في sendSms). */
    private function hydrateContact(CommRequest $r): void
    {
        if (!$r->userId || ($r->email && $r->phone)) {
            return;
        }
        try {
            $u = DB::table('users')->where('id', $r->userId)->first(['email', 'phone', 'full_name']);
            if ($u) {
                $r->email = $r->email ?: ($u->email ?: null);
                $r->phone = $r->phone ?: ($u->phone ?: null);
                $r->name = $r->name ?: ($u->full_name ?: null);
            }
        } catch (Throwable) {
            // مش مشكلة: نكمّل بالمتاح.
        }
    }

    // ───────────────────────── Email ─────────────────────────

    private function sendEmail(CommRequest $r, string $group): array
    {
        $to = trim((string) $r->email);
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return $this->recordBlocked($r, $group, 'email', $to !== '' ? self::maskEmail($to) : '-', $to, 'no_email', 'No valid email address.');
        }

        $id = $this->insertRow($r, $group, 'email', self::maskEmail($to), PhoneNumber::hash($to), 'queued', null, 1);

        try {
            if ($r->emailSender) {
                $ok = (bool) ($r->emailSender)();
                $err = $ok ? null : 'Email sender reported failure.';
            } else {
                $mail = app(MailService::class);
                $title = $r->emailTitle ?: ($r->locale === 'ar' ? 'إشعار جديد' : 'New notification');
                $ok = $mail->sendNotificationEmail($to, (string) ($r->name ?? ''), $title, $r->emailBody ?? $r->smsText, $r->emailLink, $r->locale);
                $err = $ok ? null : ($mail->getLastError() ?: 'Email send failed.');
            }
        } catch (Throwable $e) {
            $ok = false;
            $err = $e->getMessage();
        }

        DB::table('comm_messages')->where('id', $id)->update($ok
            ? ['status' => 'sent', 'sent_at' => now(), 'driver' => 'mail', 'attempts' => 1, 'updated_at' => now()]
            : ['status' => 'failed', 'driver' => 'mail', 'error_code' => 'email_failed', 'error' => mb_substr((string) $err, 0, 480), 'attempts' => 1, 'updated_at' => now()]);

        return $this->attempt('email', $ok, $ok ? 'sent' : 'failed', $ok ? null : 'email_failed', $err, null);
    }

    // ───────────────────────── SMS ─────────────────────────

    private function sendSms(CommRequest $r, string $group): array
    {
        $raw = trim((string) $r->phone);
        $e164 = PhoneNumber::normalize($raw);
        if (!$e164) {
            return $this->recordBlocked($r, $group, 'sms', $raw !== '' ? PhoneNumber::mask($raw) : '-', $raw, 'invalid_phone', 'Invalid or missing mobile number.');
        }
        $masked = PhoneNumber::mask($e164);
        $hash = PhoneNumber::hash($e164);

        $text = trim((string) ($r->smsText ?? ''));
        if ($text === '') {
            return $this->recordBlocked($r, $group, 'sms', $masked, $e164, 'no_text', 'No SMS text provided.', $hash);
        }

        // البند 4: الأدمن قدر يوقف الـ SMS لجامعة بعينها.
        if (!$this->tenants->smsEnabled($r->universityId)) {
            return $this->recordBlocked($r, $group, 'sms', $masked, $e164, 'sms_disabled', 'SMS is disabled for this university.', $hash);
        }

        $cfg = $this->config->resolve($r->universityId);
        if (!$cfg) {
            return $this->recordBlocked($r, $group, 'sms', $masked, $e164, 'not_configured', 'SMS provider is not configured.', $hash);
        }

        $country = PhoneNumber::allowedCountry($e164, $this->tenants->allowedCountries($r->universityId));
        if (!$country) {
            return $this->recordBlocked($r, $group, 'sms', $masked, $e164, 'country_blocked', 'Sending to this country is not allowed.', $hash);
        }

        // البند 5: بادئة محظورة / رقم غلط أو محظور.
        if ($prefix = $this->circuits->matchedPrefix($e164)) {
            $this->circuits->noteBlockedPrefix($prefix, $r->universityId);

            return $this->recordBlocked($r, $group, 'sms', $masked, $e164, 'prefix_blocked', 'Sending to this number prefix is blocked.', $hash, $country);
        }
        if ($this->badNumbers->blockedReason($hash) !== null) {
            return $this->recordBlocked($r, $group, 'sms', $masked, $e164, 'bad_number', 'This number is blocked (invalid or unreachable).', $hash, $country);
        }

        // البند 5: حماية أكواد الـ OTP من SMS pumping — قاطع الدايرة + حد الـ IP (الـ IP بيتخزّن hash بس).
        $ipHash = null;
        if ($r->secret) {
            if ($this->circuits->blocking($r->universityId)) {
                return $this->recordBlocked($r, $group, 'sms', $masked, $e164, 'circuit_open', 'OTP SMS is temporarily paused (suspicious activity).', $hash, $country);
            }
            $ip = $r->ip ?: (app()->runningInConsole() ? null : (string) request()->ip());
            if ($ip) {
                $ipHash = PhoneNumber::hash($ip);
                if ($this->circuits->checkIp($ipHash, $hash) !== null) {
                    $this->circuits->noteIpBlocked($ipHash, $r->universityId);

                    return $this->recordBlocked($r, $group, 'sms', $masked, $e164, 'rate_ip', 'Too many requests from this network.', $hash, $country, $ipHash);
                }
            }
        }

        $m = SmsText::measure($text);
        if ($m['segments'] > (int) config('comms.sms.max_segments', 4)) {
            return $this->recordBlocked($r, $group, 'sms', $masked, $e164, 'too_long', 'SMS text is too long.', $hash);
        }

        if ($why = $this->limiter->check($hash, $r->universityId, $this->tenants->limits($r->universityId))) {
            return $this->recordBlocked($r, $group, 'sms', $masked, $e164, $why, 'Sending limit reached.', $hash);
        }

        // البند 4: الحصة الشهرية / الرصيد المدفوع مسبقًا للجامعة.
        if ($why = $this->quota->check($r->universityId, $m['segments'])) {
            return $this->recordBlocked($r, $group, 'sms', $masked, $e164, $why, $why === 'no_credit' ? 'SMS credit balance is empty.' : 'Monthly SMS quota reached.', $hash);
        }

        $id = $this->insertRow($r, $group, 'sms', $masked, $hash, 'queued', $cfg['driver'], $m['segments'], $r->secret ? null : $text, null, null, $country, $ipHash);

        if (!$this->quota->charge($id, $r->universityId, $m['segments'])) {
            // سباق: الرصيد خلص بين الفحص والخصم.
            DB::table('comm_messages')->where('id', $id)->update(['status' => 'blocked', 'error_code' => 'no_credit', 'error' => 'SMS credit balance is empty.', 'updated_at' => now()]);

            return $this->attempt('sms', false, 'blocked', 'no_credit', 'SMS credit balance is empty.', null);
        }

        // نسخة مفكوكة من الرقم مش بتتخزن؛ الطابور بيعيد حسابه من users أو من الطلب → عشان كده الطابور للـ non-secret بس ومعاه الرقم في الـ payload.
        if ($r->queue && !$r->secret) {
            \App\Jobs\SendCommMessageJob::dispatchAfterResponse($id, $e164, $text, $r->universityId);

            return $this->attempt('sms', true, 'queued', null, null, null);
        }

        return $this->deliver($id, $e164, $text, $r->secret, $r->universityId);
    }

    /**
     * يبعت صف SMS موجود (فوري أو من الـ job) ويحدّث حالته.
     *
     * @return array{channel:string,ok:bool,status:string,error_code:?string,error:?string,message_id:?string}
     */
    public function deliver(int $rowId, string $e164, string $text, bool $secret, ?int $universityId): array
    {
        $row = DB::table('comm_messages')->where('id', $rowId)->first();
        if (!$row) {
            return $this->attempt('sms', false, 'failed', 'row_missing', 'Message row not found.', null);
        }
        $cfg = $this->config->resolve($universityId);
        $driver = $cfg ? $this->config->driver($cfg['driver']) : null;
        if (!$cfg || !$driver) {
            $this->finish($rowId, false, null, 'not_configured', 'SMS provider is not configured.', false, $row);

            return $this->attempt('sms', false, 'failed', 'not_configured', 'SMS provider is not configured.', null);
        }

        try {
            $cb = CommDeliveryService::callbackUrl((string) $cfg['driver'], CommDeliveryService::scopeToken($universityId, (string) $cfg['scope']));
            $res = $driver->send(new SmsMessage($e164, $text, $cfg['sender_id'], $secret, (string) $row->uuid, $cb), $cfg);
        } catch (Throwable $e) {
            $res = SmsResult::fail('driver_error', $e->getMessage());
        }

        $this->finish($rowId, $res->ok, $res->providerId, $res->errorCode, $res->error, $res->retryable, $row);

        return $this->attempt('sms', $res->ok, $res->ok ? 'sent' : ($res->retryable ? 'retry' : 'failed'), $res->errorCode, $res->error, $res->providerId);
    }

    private function finish(int $rowId, bool $ok, ?string $providerId, ?string $code, ?string $error, bool $retryable, ?object $row = null): void
    {
        // البند 5: التكلفة بتتسجّل لما المزوّد يقبل الرسالة (عدد الشرايح × سعر الشريحة من comm_rates).
        $cost = [];
        if ($ok && $row && self::monitoringColumns()) {
            $est = $this->costs->estimate($row->driver ?? null, $row->country ?? null, (int) $row->segments);
            if ($est['micro'] > 0) {
                $cost = ['cost_micro' => $est['micro'], 'cost_currency' => $est['currency']];
            }
        }
        DB::table('comm_messages')->where('id', $rowId)->update($cost + [
            'status' => $ok ? 'sent' : ($retryable ? 'queued' : 'failed'),
            'provider_message_id' => $providerId,
            'error_code' => $ok ? null : $code,
            'error' => $ok ? null : mb_substr((string) $error, 0, 480),
            'attempts' => DB::raw('attempts + 1'),
            'sent_at' => $ok ? now() : null,
            'updated_at' => now(),
        ]);
        if ($ok || !$retryable) {
            \App\Services\Developer\DevSmsService::notify($rowId);
        }
        if (!$ok && !$retryable) {
            $this->quota->refund($rowId); // البند 4: الفشل النهائي بيسترد شرايح الرسالة لرصيد الجامعة
            if ($row) {
                // البند 5: لو الكود بيقول إن الرقم نفسه غلط/محظور/مش واصل → اتعلّم (حظر طويل أو مؤقت حسب النوع).
                $this->badNumbers->recordFailure((string) $row->to_hash, (string) $row->to_masked, $row->country ?? null, $code, $row->university_id ? (int) $row->university_id : null);
            }
        }
    }

    /** الـ job بيعلّم الصف فشل نهائي بعد آخر محاولة. */
    public function markFailed(int $rowId, string $code, string $error): void
    {
        DB::table('comm_messages')->where('id', $rowId)->where('status', '!=', 'sent')->update([
            'status' => 'failed', 'error_code' => $code, 'error' => mb_substr($error, 0, 480), 'updated_at' => now(),
        ]);
        $this->quota->refund($rowId);
        \App\Services\Developer\DevSmsService::notify($rowId);
    }

    // ───────────────────────── helpers ─────────────────────────

    private static ?bool $hasTemplateKey = null;
    private static ?bool $hasMonitoring = null;
    private static ?bool $hasDev = null;

    /** أعمدة البند 5 (country/ip_hash/cost_*) — بنتأكد منها مرة عشان الإرسال ميقعش لو الـ migrate لسه متعملش. */
    private static function monitoringColumns(): bool
    {
        return self::$hasMonitoring ??= (Schema::hasColumn('comm_messages', 'ip_hash') && Schema::hasColumn('comm_messages', 'cost_micro'));
    }

    private function insertRow(CommRequest $r, string $group, string $channel, string $masked, string $hash, string $status, ?string $driver, int $segments, ?string $body = null, ?string $code = null, ?string $error = null, ?string $country = null, ?string $ipHash = null): int
    {
        // عمود template_key بييجي مع migration البند 4 — نتأكد منه مرة واحدة عشان الإرسال ميقعش لو الـ migrate لسه متعملش.
        self::$hasTemplateKey ??= Schema::hasColumn('comm_messages', 'template_key');
        $extra = (self::$hasTemplateKey && $r->templateKey) ? ['template_key' => mb_substr($r->templateKey, 0, 64)] : [];
        if (self::monitoringColumns()) {
            $extra += ['country' => $country, 'ip_hash' => $ipHash];
        }

        // البند 7: ربط الرسالة بطلب Developer API (لو الأعمدة موجودة).
        self::$hasDev ??= Schema::hasColumn('comm_messages', 'dev_user_id');
        $uuid = (string) Str::uuid();
        if ($channel === 'sms') {
            $r->rowUuid = $uuid;
        }
        if (self::$hasDev && $r->devUserId) {
            $extra += ['dev_user_id' => $r->devUserId, 'dev_app_id' => $r->devAppId, 'client_ref' => $r->clientRef];
        }

        $rowId = (int) DB::table('comm_messages')->insertGetId($extra + [
            'uuid' => $uuid,
            'group_uuid' => $group,
            'university_id' => $r->universityId,
            'user_id' => $r->userId,
            'channel' => $channel,
            'purpose' => mb_substr($r->purpose, 0, 48),
            'driver' => $driver,
            'to_masked' => $masked,
            'to_hash' => $hash,
            'locale' => $r->locale === 'en' ? 'en' : 'ar',
            'is_secret' => $r->secret,
            'body' => $r->secret ? null : $body,
            'status' => $status,
            'error_code' => $code,
            'error' => $error,
            'segments' => max(1, min(255, $segments)),
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($status === 'blocked' && $r->devUserId) {
            \App\Services\Developer\DevSmsService::notify($rowId);
        }

        return $rowId;
    }

    private function recordBlocked(CommRequest $r, string $group, string $channel, string $masked, string $rawTo, string $code, string $error, ?string $hash = null, ?string $country = null, ?string $ipHash = null): array
    {
        $this->insertRow($r, $group, $channel, $masked, $hash ?? PhoneNumber::hash($rawTo !== '' ? $rawTo : 'none'), 'blocked', null, 1, null, $code, $error, $country, $ipHash);

        return $this->attempt($channel, false, 'blocked', $code, $error, null);
    }

    private function attempt(string $channel, bool $ok, string $status, ?string $code, ?string $error, ?string $messageId): array
    {
        return ['channel' => $channel, 'ok' => $ok, 'status' => $status, 'error_code' => $code, 'error' => $error, 'message_id' => $messageId];
    }

    public static function maskEmail(string $email): string
    {
        [$u, $d] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($u, 0, 1) . '***' . ($d !== '' ? '@' . $d : '');
    }
}
