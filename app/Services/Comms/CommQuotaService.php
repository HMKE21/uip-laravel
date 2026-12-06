<?php

namespace App\Services\Comms;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * UIPE Communication Gateway — البند 4: حصص وأرصدة الـ SMS لكل جامعة (بوحدة «شريحة» SMS).
 *
 *  • الحصة الشهرية (monthly_limit): أقصى عدد شرايح في الشهر الميلادي الحالي. null = بلا حد.
 *  • الرصيد المدفوع مسبقًا (credits_enabled + credit_balance): كل SMS بيخصم شرايحه قبل الإرسال؛ لو الرصيد مش كفاية الرسالة بتتحجب.
 *  • hard_stop=false: تحذير بس (الرسالة بتتبعت حتى لو عدّت الحصة/الرصيد خلص) — للمراقبة من غير قطع الخدمة.
 *  • رسالة فشلت نهائيًا بتتسترد شرايحها تلقائيًا (credits_charged في comm_messages = مرجع الاسترداد، فمفيش استرداد مرتين).
 *  • أكواد الحجب: quota_month | no_credit.
 *
 * بدون صف في comm_quotas (أو بدون جامعة = النطاق العام) → مفيش حصة ولا رصيد (زي السلوك القديم).
 * كل دوال القراءة/الفحص آمنة: لو الجدول مش موجود بترجّع «مسموح».
 */
class CommQuotaService
{
    /** الحالات اللي بتتعدّ في الاستهلاك (نفس منطق CommLimiter). */
    private const COUNTED = ['queued', 'sent', 'delivered'];

    public function row(?int $uni): ?object
    {
        if (!$uni) {
            return null;
        }
        try {
            return DB::table('comm_quotas')->where('university_id', $uni)->first() ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    /** شرايح الشهر الحالي المستهلكة (queued/sent/delivered). */
    public function usedThisMonth(int $uni): int
    {
        try {
            return (int) DB::table('comm_messages')->where('channel', 'sms')->where('university_id', $uni)
                ->whereIn('status', self::COUNTED)->where('created_at', '>=', now()->startOfMonth())->sum('segments');
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * فحص قبل الإرسال. null = مسموح، أو كود السبب (quota_month | no_credit).
     */
    public function check(?int $uni, int $segments): ?string
    {
        $q = $this->row($uni);
        if (!$q || !$q->hard_stop) {
            return null;
        }
        if ($q->monthly_limit !== null && $this->usedThisMonth((int) $uni) + $segments > (int) $q->monthly_limit) {
            return 'quota_month';
        }
        if ($q->credits_enabled && (int) $q->credit_balance < $segments) {
            return 'no_credit';
        }

        return null;
    }

    /**
     * يخصم شرايح رسالة من الرصيد (لو الجامعة بنظام الرصيد). بيرجّع false لو الرصيد مش كفاية (ومتخصمش حاجة).
     * hard_stop=false: بيخصم لحد الصفر بس (الرصيد مبينزلش تحت الصفر) وبيرجّع true.
     */
    public function charge(int $messageId, ?int $uni, int $segments): bool
    {
        $q = $this->row($uni);
        if (!$q || !$q->credits_enabled || $segments <= 0) {
            return true;
        }
        try {
            $notify = false;
            $ok = DB::transaction(function () use ($messageId, $uni, $segments, $q, &$notify) {
                $cur = DB::table('comm_quotas')->where('university_id', $uni)->lockForUpdate()->first();
                $bal = (int) $cur->credit_balance;
                if ($bal < $segments && $q->hard_stop) {
                    return false;
                }
                $take = min($segments, max(0, $bal));
                if ($take > 0) {
                    DB::table('comm_quotas')->where('university_id', $uni)->update(['credit_balance' => $bal - $take, 'updated_at' => now()]);
                    $this->ledger((int) $uni, -$take, $bal - $take, 'charge', $messageId, null, null);
                    DB::table('comm_messages')->where('id', $messageId)->update(['credits_charged' => $take]);
                }
                $newBal = $bal - $take;
                $notify = $cur->low_notified_at === null && (int) $cur->low_threshold > 0 && $newBal <= (int) $cur->low_threshold;
                if ($notify) {
                    DB::table('comm_quotas')->where('university_id', $uni)->update(['low_notified_at' => now()]);
                }

                return true;
            });
            if ($ok && $notify) {
                $this->notifyLow((int) $uni);
            }

            return (bool) $ok;
        } catch (Throwable $e) {
            Log::warning('CommQuotaService::charge failed', ['error' => $e->getMessage(), 'message_id' => $messageId]);

            return true; // عطل في الدفتر مايوقفش رسالة (الفحص المسبق بيحمي الرصيد)
        }
    }

    /** يسترد شرايح رسالة فشلت نهائيًا. آمن للتكرار (بيصفّر credits_charged). */
    public function refund(int $messageId): void
    {
        try {
            DB::transaction(function () use ($messageId) {
                $m = DB::table('comm_messages')->where('id', $messageId)->lockForUpdate()->first(['id', 'university_id', 'credits_charged']);
                if (!$m || (int) $m->credits_charged <= 0 || !$m->university_id) {
                    return;
                }
                $n = (int) $m->credits_charged;
                DB::table('comm_messages')->where('id', $messageId)->update(['credits_charged' => 0]);
                $q = DB::table('comm_quotas')->where('university_id', $m->university_id)->lockForUpdate()->first();
                if (!$q) {
                    return;
                }
                $bal = (int) $q->credit_balance + $n;
                DB::table('comm_quotas')->where('university_id', $m->university_id)->update(['credit_balance' => $bal, 'updated_at' => now()]);
                $this->ledger((int) $m->university_id, $n, $bal, 'refund', $messageId, null, null);
            });
        } catch (Throwable $e) {
            Log::warning('CommQuotaService::refund failed', ['error' => $e->getMessage(), 'message_id' => $messageId]);
        }
    }

    /** @param int[] $messageIds */
    public function refundMany(array $messageIds): void
    {
        foreach ($messageIds as $id) {
            $this->refund((int) $id);
        }
    }

    private function ledger(int $uni, int $delta, int $balanceAfter, string $reason, ?int $messageId, ?string $note, ?int $byUserId): void
    {
        DB::table('comm_credit_ledger')->insert([
            'university_id' => $uni, 'delta' => $delta, 'balance_after' => $balanceAfter, 'reason' => $reason,
            'message_id' => $messageId, 'note' => $note !== null ? mb_substr($note, 0, 190) : null, 'by_user_id' => $byUserId, 'created_at' => now(),
        ]);
    }

    /** إشعار داخلي لحساب الجامعة إن الرصيد قرّب يخلص (مرة واحدة لحد الشحن). */
    private function notifyLow(int $uni): void
    {
        try {
            $userId = DB::table('universities')->where('id', $uni)->value('user_id');
            if ($userId) {
                app(\App\Services\NotificationService::class)->notify(
                    (int) $userId, 'system_sms_credit_low',
                    'رصيد الرسائل النصية قرّب يخلص',
                    'رصيد الـ SMS في جامعتكم وصل لحد التنبيه. اطلبوا شحن رصيد لتفادي توقف الرسائل.',
                    null, 'high'
                );
            }
        } catch (Throwable $e) {
            Log::warning('CommQuotaService::notifyLow failed', ['error' => $e->getMessage()]);
        }
    }

    // ───────────────────────── الإدارة ─────────────────────────

    /**
     * يضبط إعدادات الحصة (من غير ما يلمس الرصيد).
     *
     * @param array<string,mixed> $in monthly_limit (int|null) · credits_enabled · low_threshold · hard_stop
     * @return array{ok:bool,error:?string}
     */
    public function configure(int $uni, array $in, ?int $byUserId): array
    {
        $row = [];
        if (array_key_exists('monthly_limit', $in)) {
            $v = $in['monthly_limit'];
            if ($v === null || $v === '') {
                $row['monthly_limit'] = null;
            } elseif (!is_numeric($v) || (int) $v < 0 || (int) $v > 100000000) {
                return ['ok' => false, 'error' => 'monthly_limit must be a number between 0 and 100000000 (or null for no limit).'];
            } else {
                $row['monthly_limit'] = (int) $v;
            }
        }
        if (array_key_exists('low_threshold', $in)) {
            if (!is_numeric($in['low_threshold']) || (int) $in['low_threshold'] < 0 || (int) $in['low_threshold'] > 100000000) {
                return ['ok' => false, 'error' => 'low_threshold must be a non-negative number.'];
            }
            $row['low_threshold'] = (int) $in['low_threshold'];
        }
        foreach (['credits_enabled', 'hard_stop'] as $f) {
            if (array_key_exists($f, $in)) {
                $row[$f] = filter_var($in[$f], FILTER_VALIDATE_BOOLEAN);
            }
        }
        $row['updated_by_user_id'] = $byUserId;
        $row['updated_at'] = now();

        if (DB::table('comm_quotas')->where('university_id', $uni)->exists()) {
            DB::table('comm_quotas')->where('university_id', $uni)->update($row);
        } else {
            DB::table('comm_quotas')->insert($row + [
                'university_id' => $uni, 'credits_enabled' => false, 'credit_balance' => 0, 'low_threshold' => 0, 'hard_stop' => true, 'created_at' => now(),
            ]);
        }

        return ['ok' => true, 'error' => null];
    }

    /**
     * شحن (موجب) أو تسوية (سالب) للرصيد، مسجّلة في الدفتر. الرصيد مبينزلش تحت الصفر.
     *
     * @return array{ok:bool,error:?string,balance?:int}
     */
    public function adjustCredits(int $uni, int $delta, string $reason, ?string $note, ?int $byUserId): array
    {
        if ($delta === 0 || abs($delta) > 100000000) {
            return ['ok' => false, 'error' => 'delta must be a non-zero number up to 100000000.'];
        }
        $reason = $delta > 0 && $reason === 'topup' ? 'topup' : 'adjust';

        try {
            return DB::transaction(function () use ($uni, $delta, $reason, $note, $byUserId) {
                if (!DB::table('comm_quotas')->where('university_id', $uni)->exists()) {
                    DB::table('comm_quotas')->insert([
                        'university_id' => $uni, 'credits_enabled' => false, 'credit_balance' => 0, 'low_threshold' => 0, 'hard_stop' => true,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $q = DB::table('comm_quotas')->where('university_id', $uni)->lockForUpdate()->first();
                $bal = (int) $q->credit_balance + $delta;
                if ($bal < 0) {
                    return ['ok' => false, 'error' => 'The balance cannot go below zero.'];
                }
                DB::table('comm_quotas')->where('university_id', $uni)->update([
                    'credit_balance' => $bal, 'updated_by_user_id' => $byUserId, 'updated_at' => now(),
                    // شحنة بتعيد تفعيل تنبيه الرصيد المنخفض لو الرصيد فوق الحد.
                    'low_notified_at' => $bal > (int) $q->low_threshold ? null : $q->low_notified_at,
                ]);
                $this->ledger($uni, $delta, $bal, $reason, null, $note, $byUserId);

                return ['ok' => true, 'error' => null, 'balance' => $bal];
            });
        } catch (Throwable $e) {
            Log::warning('CommQuotaService::adjustCredits failed', ['error' => $e->getMessage()]);

            return ['ok' => false, 'error' => 'Could not update the balance.'];
        }
    }

    /** ملخص للواجهة: الإعدادات + الاستهلاك + حالة التحذير. */
    public function summary(?int $uni): array
    {
        $q = $this->row($uni);
        $used = $uni ? $this->usedThisMonth($uni) : 0;
        $limit = $q && $q->monthly_limit !== null ? (int) $q->monthly_limit : null;
        $bal = $q ? (int) $q->credit_balance : 0;
        $credits = $q ? (bool) $q->credits_enabled : false;
        $low = $q && $credits && (int) $q->low_threshold > 0 && $bal <= (int) $q->low_threshold;

        return [
            'university_id' => $uni,
            'configured' => (bool) $q,
            'monthly_limit' => $limit,
            'used_this_month' => $used,
            'remaining_this_month' => $limit !== null ? max(0, $limit - $used) : null,
            'credits_enabled' => $credits,
            'credit_balance' => $bal,
            'low_threshold' => $q ? (int) $q->low_threshold : 0,
            'low' => (bool) $low,
            'hard_stop' => $q ? (bool) $q->hard_stop : true,
            'exhausted' => $q && $q->hard_stop && (($limit !== null && $used >= $limit) || ($credits && $bal <= 0)),
            'updated_at' => $q->updated_at ?? null,
        ];
    }

    /** @return array{items:array<int,object>,total:int} */
    public function ledgerPage(int $uni, int $page, int $per): array
    {
        $q = DB::table('comm_credit_ledger')->where('university_id', $uni);
        $total = (clone $q)->count();
        $items = $q->orderByDesc('id')->forPage(max(1, $page), $per)
            ->get(['id', 'delta', 'balance_after', 'reason', 'message_id', 'note', 'by_user_id', 'created_at'])->all();

        return ['items' => $items, 'total' => $total];
    }
}
