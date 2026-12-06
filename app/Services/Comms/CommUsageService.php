<?php

namespace App\Services\Comms;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * UIPE Communication Gateway — البند 5: الاستهلاك والتكلفة + الاحتفاظ بالبيانات (retention).
 *
 *  • aggregateDay(): بيجمّع comm_messages ليوم في comm_usage_daily (دايم، بيفضل بعد مسح الرسايل القديمة). آمن للتكرار.
 *  • report(): تقرير فترة (يوم/مزوّد/دولة/قناة/حالة + التكلفة بالعملة). الأيام اللي لسه متجمّعتش بتتحسب لحظيًا.
 *  • purge(): بيجمّع الأيام الفايتة الأول، وبعدين يمسح الرسايل الأقدم من retention + نص الرسايل غير السرية + أحداث/أرقام/قواطع قديمة.
 * الحالة الفعّالة: delivered | sent | undelivered (اتبعتت بس تقرير المزوّد قال فشلت) | failed | blocked | queued.
 */
class CommUsageService
{
    /** @return array<int,array<string,mixed>> صفوف مجمّعة ليوم من comm_messages (من غير تخزين). */
    public function liveDay(string $day): array
    {
        $from = Carbon::parse($day)->startOfDay();
        $to = $from->copy()->addDay();
        $rows = DB::table('comm_messages')
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)
            ->selectRaw("COALESCE(university_id, 0) as university_id, channel, COALESCE(driver, '') as driver, COALESCE(country, '') as country, "
                . "CASE WHEN dlr_status = 'failed' THEN 'undelivered' ELSE status END as status, COALESCE(cost_currency, '') as currency, "
                . 'COUNT(*) as messages, COALESCE(SUM(segments), 0) as segments, COALESCE(SUM(cost_micro), 0) as cost_micro')
            ->groupByRaw("COALESCE(university_id, 0), channel, COALESCE(driver, ''), COALESCE(country, ''), CASE WHEN dlr_status = 'failed' THEN 'undelivered' ELSE status END, COALESCE(cost_currency, '')")
            ->get();

        return $rows->map(fn ($r) => [
            'day' => $from->toDateString(), 'university_id' => (int) $r->university_id, 'channel' => (string) $r->channel, 'driver' => (string) $r->driver,
            'country' => (string) $r->country, 'status' => (string) $r->status, 'currency' => (string) $r->currency,
            'messages' => (int) $r->messages, 'segments' => (int) $r->segments, 'cost_micro' => (int) $r->cost_micro,
        ])->all();
    }

    /** يجمّع يوم ويخزّنه (يمسح تجميع اليوم القديم ويكتبه من جديد). @return int عدد الصفوف */
    public function aggregateDay(string $day): int
    {
        $rows = $this->liveDay($day);
        $d = Carbon::parse($day)->toDateString();
        DB::transaction(function () use ($rows, $d) {
            DB::table('comm_usage_daily')->where('day', $d)->delete();
            $now = now();
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('comm_usage_daily')->insert(array_map(fn ($r) => $r + ['created_at' => $now, 'updated_at' => $now], $chunk));
            }
        });

        return count($rows);
    }

    /** يجمّع كل الأيام الفايتة (قبل النهارده) اللي لسه ملهاش تجميع وفيها رسايل. @return int عدد الأيام */
    public function aggregateMissing(int $maxDays = 120): int
    {
        $first = DB::table('comm_messages')->min('created_at');
        if (!$first) {
            return 0;
        }
        $have = DB::table('comm_usage_daily')->distinct()->pluck('day')->map(fn ($d) => Carbon::parse((string) $d)->toDateString())->flip()->all();
        $n = 0;
        $cur = Carbon::parse((string) $first)->startOfDay();
        $end = now()->startOfDay();
        while ($cur->lt($end) && $n < $maxDays) {
            if (!isset($have[$cur->toDateString()])) {
                $this->aggregateDay($cur->toDateString());
                $n++;
            }
            $cur->addDay();
        }

        return $n;
    }

    /**
     * تقرير استهلاك.
     *
     * @return array<string,mixed>
     */
    public function report(string $from, string $to, ?int $universityId = null): array
    {
        $a = Carbon::parse($from)->startOfDay();
        $b = Carbon::parse($to)->startOfDay();
        if ($b->lt($a)) {
            [$a, $b] = [$b, $a];
        }
        if ($a->diffInDays($b) > 366) {
            $a = $b->copy()->subDays(366);
        }

        $stored = DB::table('comm_usage_daily')->where('day', '>=', $a->toDateString())->where('day', '<=', $b->toDateString())
            ->when($universityId, fn ($q) => $q->where('university_id', $universityId))->get();
        $haveDays = [];
        $rows = [];
        foreach ($stored as $r) {
            $day = Carbon::parse((string) $r->day)->toDateString();
            $haveDays[$day] = true;
            $rows[] = ['day' => $day, 'university_id' => (int) $r->university_id, 'channel' => $r->channel, 'driver' => $r->driver, 'country' => $r->country,
                'status' => $r->status, 'currency' => $r->currency, 'messages' => (int) $r->messages, 'segments' => (int) $r->segments, 'cost_micro' => (int) $r->cost_micro];
        }
        // اليوم الحالي وأي يوم لسه متجمّعش (والرسايل موجودة) → حساب لحظي.
        for ($d = $a->copy(); $d->lte($b); $d->addDay()) {
            $k = $d->toDateString();
            if (!isset($haveDays[$k]) && ($d->isToday() || $d->lt(now()->startOfDay()))) {
                foreach ($this->liveDay($k) as $r) {
                    if (!$universityId || $r['university_id'] === $universityId) {
                        $rows[] = $r;
                    }
                }
            }
        }

        return $this->summarize($rows, $a->toDateString(), $b->toDateString());
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private function summarize(array $rows, string $from, string $to): array
    {
        $tot = ['messages' => 0, 'segments' => 0];
        $cost = [];
        $by = ['day' => [], 'driver' => [], 'country' => [], 'channel' => [], 'status' => []];
        foreach ($rows as $r) {
            $tot['messages'] += $r['messages'];
            $tot['segments'] += $r['segments'];
            if ($r['currency'] !== '') {
                $cost[$r['currency']] = ($cost[$r['currency']] ?? 0) + $r['cost_micro'];
            }
            foreach (['day', 'driver', 'country', 'channel', 'status'] as $dim) {
                $k = (string) $r[$dim] !== '' ? (string) $r[$dim] : '-';
                $by[$dim][$k] ??= ['key' => $k, 'messages' => 0, 'segments' => 0, 'cost_micro' => []];
                $by[$dim][$k]['messages'] += $r['messages'];
                $by[$dim][$k]['segments'] += $r['segments'];
                if ($r['currency'] !== '') {
                    $by[$dim][$k]['cost_micro'][$r['currency']] = ($by[$dim][$k]['cost_micro'][$r['currency']] ?? 0) + $r['cost_micro'];
                }
            }
        }
        $fmt = function (array $m) {
            $m['cost'] = array_map(fn ($c, $micro) => ['currency' => $c, 'amount' => CommCostService::fromMicro((int) $micro)], array_keys($m['cost_micro']), array_values($m['cost_micro']));
            unset($m['cost_micro']);

            return $m;
        };
        ksort($by['day']);
        $okMsgs = ($by['status']['delivered']['messages'] ?? 0) + ($by['status']['sent']['messages'] ?? 0);
        $sms = $by['channel']['sms']['messages'] ?? 0;

        return [
            'from' => $from, 'to' => $to,
            'totals' => ['messages' => $tot['messages'], 'segments' => $tot['segments'], 'cost' => array_map(fn ($c, $micro) => ['currency' => $c, 'amount' => CommCostService::fromMicro((int) $micro)], array_keys($cost), array_values($cost))],
            'sms_messages' => $sms,
            'accepted_messages' => $okMsgs,
            'by_day' => array_values(array_map($fmt, $by['day'])),
            'by_driver' => array_values(array_map($fmt, $by['driver'])),
            'by_country' => array_values(array_map($fmt, $by['country'])),
            'by_channel' => array_values(array_map($fmt, $by['channel'])),
            'by_status' => array_values(array_map($fmt, $by['status'])),
            'note' => 'Costs are platform estimates from comm_rates, not the provider invoice.',
        ];
    }

    // ───────────────────────── الاحتفاظ بالبيانات ─────────────────────────

    /**
     * @return array<string,int> اللي اتمسح/اتجمّع.
     */
    public function purge(): array
    {
        $cfg = (array) config('comms.monitoring.retention', []);
        $msgDays = max(7, (int) ($cfg['messages_days'] ?? 90));
        $bodyDays = max(1, (int) ($cfg['body_days'] ?? 30));
        $evtDays = max(30, (int) ($cfg['events_days'] ?? 365));
        $out = ['days_aggregated' => 0, 'messages' => 0, 'bodies' => 0, 'events' => 0, 'bad_numbers' => 0, 'circuits' => 0];

        // أمّن التجميع قبل أي مسح (ومحدّث أمس عشان آخر رسايله تتحسب).
        $out['days_aggregated'] = $this->aggregateMissing();
        $this->aggregateDay(now()->subDay()->toDateString());

        $cut = now()->subDays($msgDays);
        do {
            $ids = DB::table('comm_messages')->where('created_at', '<', $cut)->limit(5000)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            $out['messages'] += DB::table('comm_messages')->whereIn('id', $ids)->delete();
        } while ($ids->count() === 5000);

        $out['bodies'] = DB::table('comm_messages')->whereNotNull('body')->where('created_at', '<', now()->subDays($bodyDays))->update(['body' => null]);
        $out['events'] = DB::table('comm_security_events')->where('created_at', '<', now()->subDays($evtDays))->delete();
        $out['bad_numbers'] = DB::table('comm_bad_numbers')->where('manual', false)
            ->where(fn ($q) => $q->whereNull('blocked_until')->orWhere('blocked_until', '<', now()->subDays(30)))
            ->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subDays(30)))->delete();
        $out['circuits'] = DB::table('comm_circuits')->where('until', '<', now()->subDays(7))->delete();

        if ($out['messages'] + $out['bodies'] + $out['events'] + $out['bad_numbers'] + $out['circuits'] > 0) {
            try {
                app(CommSecurityEvents::class)->record('purge', 'Retention cleanup: ' . $out['messages'] . ' messages, ' . $out['events'] . ' events removed.', $out);
            } catch (Throwable) {
                // مش مشكلة.
            }
        }

        return $out;
    }
}
