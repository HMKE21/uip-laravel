<?php

namespace App\Services\Comms;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * UIPE Communication Gateway — البند 5: الأرقام الغلط / غير الواصلة.
 *
 * بنتعلم من نتيجة الإرسال ومن تقرير التسليم (DLR):
 *   • permanent    (رقم غير موجود / مش موبايل / خط أرضي)       → حظر طويل (config comms.monitoring.bad_number.permanent_block_days).
 *   • user_blocked (المستخدم عمل STOP / الشركة حاجبة الرسايل)  → حظر 30 يوم.
 *   • temporary    (التليفون مقفول / مفيش شبكة)                → بيتعدّ؛ بعد N فشل في الفترة دي بيتحظر ساعات (soft).
 *   • أي كود تاني (محتوى متفلتر، مشكلة مزوّد، رصيد…) مبيتعدّش على الرقم.
 * أي تسليم ناجح بيصفّر عدّاد الفشل المؤقت. الأدمن يقدر يضيف/يشيل رقم يدويًا. الأرقام مخزّنة hash + مقنّعة.
 *
 * كل الدوال آمنة: لو الجدول مش موجود (قبل migrate) → الرقم «سليم».
 */
class CommBadNumberService
{
    private const TWILIO_PERMANENT = ['21211', '21214', '21217', '21401', '21421', '21614', '30005', '30006'];
    private const TWILIO_USER_BLOCKED = ['21610', '30004'];
    private const TWILIO_TEMPORARY = ['30003'];
    private const VONAGE_PERMANENT = ['3', '9', '11'];
    private const VONAGE_USER_BLOCKED = ['4', '13', '14'];
    private const VONAGE_TEMPORARY = ['1', '2', '7', '8', '12'];

    /** @return 'permanent'|'user_blocked'|'temporary'|null null = مش متعلّق بالرقم. */
    public static function classify(?string $code): ?string
    {
        $c = strtolower(trim((string) $code));
        if ($c === '') {
            return null;
        }
        if ($c === 'invalid_phone') {
            return 'permanent';
        }
        if (preg_match('/^twilio_(\d+)$/', $c, $m)) {
            return in_array($m[1], self::TWILIO_PERMANENT, true) ? 'permanent'
                : (in_array($m[1], self::TWILIO_USER_BLOCKED, true) ? 'user_blocked'
                : (in_array($m[1], self::TWILIO_TEMPORARY, true) ? 'temporary' : null));
        }
        if (preg_match('/^vonage_dlr_(\d+)$/', $c, $m)) {
            return in_array($m[1], self::VONAGE_PERMANENT, true) ? 'permanent'
                : (in_array($m[1], self::VONAGE_USER_BLOCKED, true) ? 'user_blocked'
                : (in_array($m[1], self::VONAGE_TEMPORARY, true) ? 'temporary' : null));
        }
        return match ($c) {
            'brevo_hard_bounce', 'textbee_invalid_number', 'http_invalid_number', 'dlr_invalid_number' => 'permanent',
            'brevo_blocked', 'dlr_user_blocked' => 'user_blocked',
            'brevo_soft_bounce', 'dlr_unreachable' => 'temporary',
            default => null,
        };
    }

    /** السبب لو الرقم محظور دلوقتي، وإلا null. */
    public function blockedReason(string $toHash): ?string
    {
        try {
            $r = DB::table('comm_bad_numbers')->where('to_hash', $toHash)->where('blocked_until', '>', now())->value('reason');

            return $r ? (string) $r : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** يسجّل فشل. @return string|null النوع اللي اتسجّل (أو null لو الكود مش بتاع رقم). */
    public function recordFailure(string $toHash, string $masked, ?string $country, ?string $code, ?int $universityId = null): ?string
    {
        $class = self::classify($code);
        if ($class === null) {
            return null;
        }
        try {
            $cfg = (array) config('comms.monitoring.bad_number', []);
            $now = now();
            $row = DB::table('comm_bad_numbers')->where('to_hash', $toHash)->first();
            if ($row && $row->manual && $row->blocked_until && $row->blocked_until > $now) {
                return 'manual';
            }

            $count = 1;
            if ($row && $row->last_seen_at && \Carbon\Carbon::parse($row->last_seen_at)->gt($now->copy()->subDays((int) ($cfg['soft_window_days'] ?? 7)))) {
                $count = (int) $row->fail_count + 1;
            }
            $until = null;
            $reason = 'unreachable';
            if ($class === 'permanent') {
                $until = $now->copy()->addDays((int) ($cfg['permanent_block_days'] ?? 365));
                $reason = 'invalid';
            } elseif ($class === 'user_blocked') {
                $until = $now->copy()->addDays(30);
                $reason = 'user_blocked';
            } elseif ($count >= (int) ($cfg['soft_fail_threshold'] ?? 3)) {
                $until = $now->copy()->addHours((int) ($cfg['soft_block_hours'] ?? 72));
            }

            $data = [
                'to_masked' => mb_substr($masked, 0, 64), 'country' => $country, 'reason' => $reason, 'fail_count' => $count,
                'last_error_code' => mb_substr((string) $code, 0, 48), 'blocked_until' => $until, 'last_seen_at' => $now,
                'university_id' => $universityId, 'updated_at' => $now,
            ];
            if ($row) {
                DB::table('comm_bad_numbers')->where('id', $row->id)->update($data);
            } else {
                DB::table('comm_bad_numbers')->insert($data + ['to_hash' => $toHash, 'manual' => false, 'first_seen_at' => $now, 'created_at' => $now]);
            }
            if ($until && (!$row || !$row->blocked_until || $row->blocked_until <= $now)) {
                app(CommSecurityEvents::class)->record('bad_number', "Number {$masked} blocked ({$reason}).", ['code' => $code, 'until' => $until->toDateTimeString()], 'info', $universityId);
            }

            return $class;
        } catch (Throwable $e) {
            Log::warning('CommBadNumberService::recordFailure failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** تسليم ناجح: يصفّر عدّاد الفشل المؤقت (ولا يلمس الحظر اليدوي أو الطويل الساري). */
    public function recordDelivered(string $toHash): void
    {
        try {
            DB::table('comm_bad_numbers')->where('to_hash', $toHash)->where('manual', false)
                ->where(fn ($q) => $q->whereNull('blocked_until')->orWhere('blocked_until', '<=', now()))->delete();
        } catch (Throwable) {
            // مش مشكلة.
        }
    }

    // ───────────────────────── الإدارة ─────────────────────────

    /** @return array{items:array<int,object>,total:int} */
    public function page(string $status, int $page, int $per): array
    {
        $q = DB::table('comm_bad_numbers');
        if ($status === 'active') {
            $q->where('blocked_until', '>', now());
        } elseif ($status === 'watching') {
            $q->where(fn ($w) => $w->whereNull('blocked_until')->orWhere('blocked_until', '<=', now()));
        }
        $total = (clone $q)->count();
        $items = $q->orderByDesc('last_seen_at')->forPage(max(1, $page), $per)
            ->get(['id', 'to_masked', 'country', 'reason', 'fail_count', 'last_error_code', 'manual', 'blocked_until', 'first_seen_at', 'last_seen_at', 'university_id'])->all();

        return ['items' => $items, 'total' => $total];
    }

    /** حظر يدوي لرقم (الأدمن). @return array{ok:bool,error:?string} */
    public function addManual(string $rawPhone, int $days, ?int $universityId = null): array
    {
        $e164 = PhoneNumber::normalize($rawPhone);
        if (!$e164) {
            return ['ok' => false, 'error' => 'Enter a valid mobile number.'];
        }
        if ($days < 1 || $days > 3650) {
            return ['ok' => false, 'error' => 'days must be between 1 and 3650.'];
        }
        $hash = PhoneNumber::hash($e164);
        $now = now();
        $data = [
            'to_masked' => PhoneNumber::mask($e164), 'country' => PhoneNumber::allowedCountry($e164, array_map(fn ($c) => (string) $c, (array) config('comms.allowed_countries', ['20']))),
            'reason' => 'manual', 'manual' => true, 'blocked_until' => $now->copy()->addDays($days), 'last_seen_at' => $now, 'university_id' => $universityId, 'updated_at' => $now,
        ];
        if (DB::table('comm_bad_numbers')->where('to_hash', $hash)->exists()) {
            DB::table('comm_bad_numbers')->where('to_hash', $hash)->update($data);
        } else {
            DB::table('comm_bad_numbers')->insert($data + ['to_hash' => $hash, 'fail_count' => 0, 'first_seen_at' => $now, 'created_at' => $now]);
        }

        return ['ok' => true, 'error' => null];
    }

    public function remove(int $id): bool
    {
        return DB::table('comm_bad_numbers')->where('id', $id)->delete() > 0;
    }
}
