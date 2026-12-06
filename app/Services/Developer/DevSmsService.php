<?php

namespace App\Services\Developer;

use App\Services\Comms\CommRequest;
use App\Services\Comms\Gateway;
use App\Services\Comms\PhoneNumber;
use App\Services\Comms\SmsText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * البند 7: إرسال SMS من الـ Developer API (scope sms.send) واستعلام الحالة (sms.read) + أحداث الـ webhooks.
 *  - live: بيعدّي على Gateway (نفس الحماية والحصص والتكلفة بتاعة جامعة المطوّر).
 *  - sandbox: مفيش إرسال حقيقي. الرقم اللي بينتهي بـ 0000 بيفشل (unreachable)، أي رقم تاني بيتسلّم.
 * أحداث: sms.message.sent / sms.message.delivered / sms.message.failed (من غير نص الرسالة؛ الرقم مقنّع).
 */
class DevSmsService
{
    public function __construct(private Gateway $gateway, private DevEventBus $events)
    {
    }

    private function fail(string $msg, string $code, int $status = 422): never
    {
        throw new DevSmsException($msg, $code, $status);
    }

    /** @return array<string,mixed> */
    public function send(array $ctx, array $in): array
    {
        $userId = (int) $ctx['user_id'];
        $mode = $ctx['mode'] === 'sandbox' ? 'sandbox' : 'live';
        $to = PhoneNumber::normalize((string) $in['to']);
        if (!$to) {
            $this->fail('Invalid mobile number. Use international format, e.g. +201001234567.', 'invalid_phone');
        }
        $text = trim((string) $in['text']);
        $m = SmsText::measure($text);
        if ($m['segments'] > (int) config('comms.sms.max_segments', 4)) {
            $this->fail('SMS text is too long.', 'too_long');
        }
        $this->throttle($ctx);
        $ref = isset($in['client_ref']) ? mb_substr((string) $in['client_ref'], 0, 64) : null;

        return $mode === 'sandbox' ? $this->sandboxSend($ctx, $userId, $to, $text, $m['segments'], $ref) : $this->liveSend($ctx, $userId, $to, $text, $in, $ref);
    }

    private function throttle(array $ctx): void
    {
        $k = 'dev:sms:' . $ctx['rate_key'];
        $perHour = max(1, (int) config('developer.sms.per_hour', 100));
        if (RateLimiter::tooManyAttempts($k, $perHour)) {
            $this->fail('SMS hourly limit reached for this credential.', 'rate_limited', 429);
        }
        RateLimiter::hit($k, 3600);
    }

    private function liveSend(array $ctx, int $userId, string $to, string $text, array $in, ?string $ref): array
    {
        $uni = DB::table('users')->where('id', $userId)->value('university_id');
        $req = new CommRequest(
            purpose: 'dev_api', mode: 'sms', phone: $to, smsText: $text,
            locale: ($in['locale'] ?? 'ar') === 'en' ? 'en' : 'ar',
            universityId: $uni ? (int) $uni : null, templateKey: null, ip: (string) request()->ip(),
        );
        $req->devUserId = $userId;
        $req->devAppId = $ctx['app_id'] ?? null;
        $req->clientRef = $ref;
        $res = $this->gateway->send($req);
        $row = $req->rowUuid ? DB::table('comm_messages')->where('uuid', $req->rowUuid)->first() : null;
        if (!$row) {
            $this->fail($res->firstError() ?: 'Message could not be created.', 'send_failed');
        }
        if ($row->status === 'blocked' || ($row->status === 'failed' && !$res->ok)) {
            $this->fail((string) ($row->error ?: 'Message was not sent.'), (string) ($row->error_code ?: 'send_failed'));
        }

        return $this->shapeLive($row);
    }

    private function sandboxSend(array $ctx, int $userId, string $to, string $text, int $segments, ?string $ref): array
    {
        $max = (int) config('developer.limits.sandbox_messages', 500);
        if (DB::table('dev_sms_sandbox')->where('user_id', $userId)->count() >= $max) {
            $this->fail('Sandbox SMS limit reached. Reset the sandbox to continue.', 'sandbox_full');
        }
        $failed = str_ends_with($to, '0000');
        $uuid = (string) Str::uuid();
        $now = now();
        DB::table('dev_sms_sandbox')->insert([
            'uuid' => $uuid, 'user_id' => $userId, 'app_id' => $ctx['app_id'] ?? null, 'to_masked' => PhoneNumber::mask($to), 'body' => mb_substr($text, 0, 1600),
            'segments' => $segments, 'status' => $failed ? 'failed' : 'delivered', 'error_code' => $failed ? 'unreachable' : null, 'client_ref' => $ref,
            'created_at' => $now, 'delivered_at' => $failed ? null : $now,
        ]);
        $row = DB::table('dev_sms_sandbox')->where('uuid', $uuid)->first();
        $this->events->emit('sms.message.sent', $userId, $this->payload($this->shapeSandbox($row)), null, 'sandbox', $ctx['app_id'] ?? null);
        $this->events->emit($failed ? 'sms.message.failed' : 'sms.message.delivered', $userId, $this->payload($this->shapeSandbox($row)), null, 'sandbox', $ctx['app_id'] ?? null);

        return $this->shapeSandbox($row);
    }

    public function show(array $ctx, string $id): array
    {
        $userId = (int) $ctx['user_id'];
        if ($ctx['mode'] === 'sandbox') {
            $row = DB::table('dev_sms_sandbox')->where('user_id', $userId)->where('uuid', $id)->first();

            return $row ? $this->shapeSandbox($row) : $this->fail('Message not found.', 'not_found', 404);
        }
        $row = DB::table('comm_messages')->where('dev_user_id', $userId)->where('uuid', $id)->first();

        return $row ? $this->shapeLive($row) : $this->fail('Message not found.', 'not_found', 404);
    }

    /** @return array{items:array,total:int,page:int,per_page:int} */
    public function list(array $ctx, array $f): array
    {
        $userId = (int) $ctx['user_id'];
        $per = max(1, min(50, (int) ($f['per_page'] ?? 25)));
        $page = max(1, (int) ($f['page'] ?? 1));
        if ($ctx['mode'] === 'sandbox') {
            $q = DB::table('dev_sms_sandbox')->where('user_id', $userId)
                ->when(!empty($f['status']), fn ($w) => $w->where('status', $f['status']))
                ->when(!empty($f['client_ref']), fn ($w) => $w->where('client_ref', $f['client_ref']));
            $total = (clone $q)->count();
            $items = $q->orderByDesc('id')->forPage($page, $per)->get()->map(fn ($r) => $this->shapeSandbox($r))->all();
        } else {
            $q = DB::table('comm_messages')->where('dev_user_id', $userId)
                ->when(!empty($f['status']), fn ($w) => $w->where('status', $f['status']))
                ->when(!empty($f['client_ref']), fn ($w) => $w->where('client_ref', $f['client_ref']));
            $total = (clone $q)->count();
            $items = $q->orderByDesc('id')->forPage($page, $per)->get()->map(fn ($r) => $this->shapeLive($r))->all();
        }

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $per];
    }

    public function resetSandbox(int $userId): void
    {
        DB::table('dev_sms_sandbox')->where('user_id', $userId)->delete();
    }

    private static function iso($t): ?string
    {
        return $t ? \Carbon\Carbon::parse($t)->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }

    private function shapeLive(object $r): array
    {
        $status = $r->status;
        if (($r->dlr_status ?? null) === 'failed') {
            $status = 'failed';
        }

        return [
            'id' => $r->uuid, 'to' => $r->to_masked, 'status' => $status, 'segments' => (int) $r->segments, 'client_ref' => $r->client_ref ?? null,
            'error_code' => $r->error_code ?: ($r->dlr_code ?? null), 'created_at' => self::iso($r->created_at), 'sent_at' => self::iso($r->sent_at),
            'delivered_at' => self::iso($r->delivered_at), 'sandbox' => false,
        ];
    }

    private function shapeSandbox(object $r): array
    {
        return [
            'id' => $r->uuid, 'to' => $r->to_masked, 'status' => $r->status, 'segments' => (int) $r->segments, 'client_ref' => $r->client_ref, 'error_code' => $r->error_code,
            'created_at' => self::iso($r->created_at), 'sent_at' => self::iso($r->created_at), 'delivered_at' => self::iso($r->delivered_at), 'sandbox' => true,
        ];
    }

    private function payload(array $m): array
    {
        return ['id' => $m['id'], 'to' => $m['to'], 'status' => $m['status'], 'segments' => $m['segments'], 'client_ref' => $m['client_ref'], 'error_code' => $m['error_code'], 'sandbox' => $m['sandbox']];
    }

    /**
     * بيتنده من البوابة/الـ DLR بعد أي تغيّر حالة لرسالة أصلها Developer API: بيطلق الحدث المناسب. أي فشل هنا مبيكسرش الإرسال.
     */
    public static function notify(int $rowId): void
    {
        try {
            $r = DB::table('comm_messages')->where('id', $rowId)->first();
            if (!$r || empty($r->dev_user_id)) {
                return;
            }
            $self = app(self::class);
            $shape = $self->shapeLive($r);
            $event = match (true) {
                $shape['status'] === 'delivered' => 'sms.message.delivered',
                $shape['status'] === 'failed' || $shape['status'] === 'blocked' => 'sms.message.failed',
                $shape['status'] === 'sent' => 'sms.message.sent',
                default => null,
            };
            if ($event) {
                $self->events->emit($event, (int) $r->dev_user_id, $self->payload($shape), null, 'live', $r->dev_app_id ? (int) $r->dev_app_id : null);
            }
        } catch (\Throwable $e) {
            Log::warning('DevSmsService::notify failed', ['error' => $e->getMessage()]);
        }
    }
}
