<?php

namespace App\Services\Comms;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * UIPE Communication Gateway — البند 5: تقارير التسليم (Delivery receipts / DLR).
 *
 * المزوّد بيبعت لنا (webhook) إن الرسالة وصلت أو فشلت. الرابط بيتوقّع بـ HMAC عشان محدش يزوّر تقارير:
 *   POST|GET {APP_URL}/api/v1/comms/dlr/{driver}/{scope}/{sig}     scope = g (مزوّد المنصة) | u{id} (مزوّد الجامعة)
 *
 *  • Twilio  : بيتبعت تلقائيًا (StatusCallback في كل رسالة) — وممكن نتحقق كمان من X-Twilio-Signature.
 *  • Vonage  : حط الرابط في Dashboard ← Settings ← SMS settings ← Delivery receipts (Webhook URL).
 *  • Brevo   : حط الرابط في Transactional ← Settings ← Webhooks (SMS events).
 *  • TextBee : حط الرابط في Webhooks في لوحة TextBee (MESSAGE_DELIVERED / MESSAGE_FAILED).
 *  • HTTP عام: المزوّد يبعت {message_id|reference, status: delivered|failed, code?: invalid_number|user_blocked|unreachable}.
 *
 * النتيجة على الرسالة: delivered → status=delivered + dlr_status=delivered. فشل → dlr_status=failed + dlr_code
 * (الـ status بيفضل sent عشان حدود الإرسال تفضل بتعدّها، ومفيش استرداد رصيد لأن المزوّد غالبًا حاسبها).
 * الرقم بيتغذّى على CommBadNumberService، ورفض شركات المحمول (anti-spam) بيتسجّل في الأحداث.
 */
class CommDeliveryService
{
    public const DRIVERS = ['twilio', 'vonage', 'brevo', 'textbee', 'http'];

    /** أكواد رفض شركات المحمول بسبب المحتوى/السبام. */
    private const ANTI_SPAM = ['twilio_30007', 'vonage_dlr_6'];

    public function __construct(private CommBadNumberService $badNumbers, private CommSecurityEvents $events)
    {
    }

    // ───────────────────────── الروابط والتوقيع ─────────────────────────

    public static function scopeToken(?int $universityId, string $cfgScope): string
    {
        return ($cfgScope === 'university' && $universityId) ? 'u' . $universityId : 'g';
    }

    public static function sign(string $driver, string $scope): string
    {
        $secret = (string) (config('comms.monitoring.dlr.secret') ?: config('app.key'));

        return substr(hash_hmac('sha256', "dlr:{$driver}:{$scope}", $secret), 0, 32);
    }

    public static function verifySig(string $driver, string $scope, string $sig): bool
    {
        return in_array($driver, self::DRIVERS, true)
            && preg_match('/^(g|u\d{1,10})$/', $scope) === 1
            && hash_equals(self::sign($driver, $scope), $sig);
    }

    /** رابط الـ callback (أو null لو APP_URL مش https عام — المزوّدين مبيبعتوش على localhost). */
    public static function callbackUrl(string $driver, string $scope): ?string
    {
        $base = rtrim((string) config('app.url'), '/');
        $host = (string) parse_url($base, PHP_URL_HOST);
        if (!str_starts_with($base, 'https://') || $host === '' || $host === 'localhost' || str_ends_with($host, '.local') || filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        return $base . '/api/v1/comms/dlr/' . $driver . '/' . $scope . '/' . self::sign($driver, $scope);
    }

    // ───────────────────────── توحيد صيغ المزوّدين ─────────────────────────

    /**
     * @param array<string,mixed> $in بيانات الطلب (body/query) من المزوّد
     * @return array<int,array{provider_id:?string,reference:?string,delivered:bool,code:?string}> أحداث نهائية بس (وصلت/فشلت)
     */
    public static function parse(string $driver, array $in): array
    {
        $s = fn (string $k) => isset($in[$k]) && is_scalar($in[$k]) ? trim((string) $in[$k]) : null;
        $ev = fn (?string $id, ?string $ref, bool $ok, ?string $code) => [['provider_id' => $id, 'reference' => $ref, 'delivered' => $ok, 'code' => $code]];

        switch ($driver) {
            case 'twilio':
                $st = strtolower((string) $s('MessageStatus'));
                $id = $s('MessageSid') ?? $s('SmsSid');
                if ($st === 'delivered') {
                    return $ev($id, null, true, null);
                }
                if ($st === 'undelivered' || $st === 'failed') {
                    $c = $s('ErrorCode');

                    return $ev($id, null, false, $c ? 'twilio_' . (int) $c : 'dlr_failed');
                }

                return [];

            case 'vonage':
                $st = strtolower((string) $s('status'));
                $id = $s('messageId') ?? $s('message-id');
                if ($st === 'delivered') {
                    return $ev($id, null, true, null);
                }
                if (in_array($st, ['failed', 'rejected', 'expired'], true)) {
                    $c = $s('err-code') ?? $s('err_code');

                    return $ev($id, null, false, ($c !== null && $c !== '' && $c !== '0') ? 'vonage_dlr_' . (int) $c : ($st === 'expired' ? 'dlr_unreachable' : 'dlr_failed'));
                }

                return [];

            case 'brevo':
                $e = strtolower(str_replace(['_', '-'], '', (string) ($s('event') ?? $s('type'))));
                $id = $s('messageId') ?? $s('id');
                if ($e === 'delivered') {
                    return $ev($id, null, true, null);
                }
                $map = ['hardbounces' => 'brevo_hard_bounce', 'hardbounce' => 'brevo_hard_bounce', 'softbounces' => 'brevo_soft_bounce', 'softbounce' => 'brevo_soft_bounce', 'blocked' => 'brevo_blocked', 'rejected' => 'dlr_failed'];
                if (isset($map[$e])) {
                    return $ev($id, null, false, $map[$e]);
                }

                return [];

            case 'textbee':
                $e = strtoupper((string) ($s('webhookEvent') ?? $s('event')));
                $id = $s('smsBatchId') ?? $s('smsId');
                if ($e === 'MESSAGE_DELIVERED') {
                    return $ev($id, null, true, null);
                }
                if ($e === 'MESSAGE_FAILED') {
                    $msg = (string) ($s('errorMessage') ?? $s('error') ?? '');
                    // عطل في التليفون/الشريحة مبيتحسبش على الرقم؛ بس لو الرد صريح إن الرقم غلط.
                    return $ev($id, null, false, preg_match('/invalid|not a valid|malformed/i', $msg) ? 'dlr_invalid_number' : 'dlr_failed');
                }

                return [];

            default: // http
                $st = strtolower((string) $s('status'));
                $id = $s('message_id') ?? $s('id');
                $ref = $s('reference') ?? $s('ref');
                if (in_array($st, ['delivered', 'success', 'ok'], true)) {
                    return $ev($id, $ref, true, null);
                }
                if (in_array($st, ['failed', 'undelivered', 'rejected', 'error', 'expired'], true)) {
                    $code = match (strtolower((string) $s('code'))) {
                        'invalid_number' => 'dlr_invalid_number',
                        'user_blocked' => 'dlr_user_blocked',
                        'unreachable' => 'dlr_unreachable',
                        default => 'dlr_failed',
                    };

                    return $ev($id, $ref, false, $code);
                }

                return [];
        }
    }

    /** تحقق اختياري من توقيع Twilio (X-Twilio-Signature): HMAC-SHA1 للرابط + البارامترز مرتبة. */
    public static function twilioSignatureOk(string $url, array $params, string $authToken, string $header): bool
    {
        ksort($params);
        $data = $url;
        foreach ($params as $k => $v) {
            $data .= $k . (is_scalar($v) ? (string) $v : '');
        }

        return hash_equals(base64_encode(hash_hmac('sha1', $data, $authToken, true)), $header);
    }

    // ───────────────────────── التطبيق على الرسايل ─────────────────────────

    /**
     * يطبّق أحداث التسليم. $scope = g | u{id} (من الرابط الموقّع).
     *
     * @param array<int,array{provider_id:?string,reference:?string,delivered:bool,code:?string}> $events
     * @return int عدد الرسايل اللي اتحدّثت
     */
    public function apply(string $driver, string $scope, array $events): int
    {
        $uniScope = str_starts_with($scope, 'u') ? (int) substr($scope, 1) : null;
        $updated = 0;
        foreach ($events as $e) {
            try {
                $row = $this->findRow($driver, $uniScope, $e['provider_id'], $e['reference']);
                if (!$row) {
                    continue;
                }
                $updated += $this->applyOne($row, $e['delivered'], $e['code']) ? 1 : 0;
            } catch (Throwable $ex) {
                Log::warning('CommDeliveryService::apply failed', ['driver' => $driver, 'error' => $ex->getMessage()]);
            }
        }

        return $updated;
    }

    private function findRow(string $driver, ?int $uniScope, ?string $providerId, ?string $reference): ?object
    {
        $q = DB::table('comm_messages')->where('channel', 'sms')->where('driver', $driver)
            ->when($uniScope, fn ($w) => $w->where('university_id', $uniScope));
        if ($providerId) {
            $row = (clone $q)->where('provider_message_id', $providerId)->first();
            if ($row) {
                return $row;
            }
        }
        if ($reference && preg_match('/^[0-9a-f-]{36}$/i', $reference)) {
            return (clone $q)->where('uuid', $reference)->first();
        }

        return null;
    }

    private function applyOne(object $row, bool $delivered, ?string $code): bool
    {
        $now = now();
        if ($delivered) {
            DB::table('comm_messages')->where('id', $row->id)->update([
                'status' => 'delivered', 'delivered_at' => $now, 'dlr_status' => 'delivered', 'dlr_code' => null, 'dlr_at' => $now, 'updated_at' => $now,
            ]);
            $this->badNumbers->recordDelivered((string) $row->to_hash);
            \App\Services\Developer\DevSmsService::notify((int) $row->id);

            return true;
        }
        if (($row->dlr_status ?? null) === 'delivered') {
            return false; // وصلت فعلًا؛ تقرير فشل متأخر/مكرر مبيغيّرش حاجة.
        }
        DB::table('comm_messages')->where('id', $row->id)->update([
            'dlr_status' => 'failed', 'dlr_code' => mb_substr((string) $code, 0, 48), 'dlr_at' => $now, 'updated_at' => $now,
        ]);
        $this->badNumbers->recordFailure((string) $row->to_hash, (string) $row->to_masked, $row->country ?? null, $code, $row->university_id ? (int) $row->university_id : null);
        \App\Services\Developer\DevSmsService::notify((int) $row->id);
        if ($code !== null && in_array($code, self::ANTI_SPAM, true)) {
            $this->noteAntiSpam($row->university_id ? (int) $row->university_id : null, $code);
        }

        return true;
    }

    /** رفض شركات المحمول للمحتوى: بيتسجّل، ولو اتكرر كتير في الساعة تنبيه عاجل (غالبًا نص الرسالة أو Sender ID محتاج مراجعة). */
    private function noteAntiSpam(?int $universityId, string $code): void
    {
        $key = 'comm_antispam:' . ($universityId ?: 0) . ':' . now()->format('YmdH');
        Cache::add($key, 0, now()->addHours(2));
        $n = (int) Cache::increment($key);
        $limit = max(1, (int) config('comms.monitoring.dlr.anti_spam_alert_per_hour', 10));
        if ($n === 1 || $n === $limit) {
            $this->events->record('dlr_anti_spam', "Carrier filtered a message ({$code}). Count this hour: {$n}.", ['code' => $code, 'count' => $n], $n >= $limit ? 'high' : 'warning', $universityId, null, $n >= $limit);
        }
    }

    // ───────────────────────── للواجهة ─────────────────────────

    /**
     * روابط الـ callback اللي الأدمن يلصقها في لوحة المزوّد (Twilio بتتحط تلقائيًا).
     *
     * @return array<int,array{driver:string,url:?string,auto:bool,where_en:string,where_ar:string}>
     */
    public static function info(string $scope): array
    {
        $where = [
            'twilio' => ['auto' => true, 'ar' => 'بيتبعت تلقائيًا مع كل رسالة (مفيش إعداد).', 'en' => 'Sent automatically with every message (no setup).'],
            'vonage' => ['auto' => false, 'ar' => 'Vonage Dashboard ← Settings ← SMS settings ← Delivery receipts (Webhook URL، POST-JSON أو GET).', 'en' => 'Vonage Dashboard → Settings → SMS settings → Delivery receipts (Webhook URL).'],
            'brevo' => ['auto' => false, 'ar' => 'Brevo ← Transactional ← Settings ← Webhooks ← Add (SMS events: delivered, bounces, blocked).', 'en' => 'Brevo → Transactional → Settings → Webhooks (SMS events: delivered, bounces, blocked).'],
            'textbee' => ['auto' => false, 'ar' => 'لوحة TextBee ← Webhooks ← أضف الرابط (MESSAGE_DELIVERED وMESSAGE_FAILED).', 'en' => 'TextBee dashboard → Webhooks (MESSAGE_DELIVERED, MESSAGE_FAILED).'],
            'http' => ['auto' => false, 'ar' => 'خلّي المزوّد يبعت JSON/Form: message_id (أو reference) + status (delivered|failed) + code اختياري.', 'en' => 'Have the provider send JSON/form: message_id (or reference) + status (delivered|failed) + optional code.'],
        ];
        $out = [];
        foreach (self::DRIVERS as $d) {
            $out[] = ['driver' => $d, 'url' => self::callbackUrl($d, $scope), 'auto' => $where[$d]['auto'], 'where_ar' => $where[$d]['ar'], 'where_en' => $where[$d]['en']];
        }

        return $out;
    }
}
