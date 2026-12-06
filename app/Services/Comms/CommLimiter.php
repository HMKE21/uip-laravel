<?php

namespace App\Services\Comms;

use Illuminate\Support\Facades\DB;

/**
 * حدود حماية الـ SMS ضد استنزاف الرصيد (SMS pumping): لكل رقم في الساعة/اليوم، ولكل نطاق (جامعة أو عام) في اليوم.
 * بيعدّ الرسايل اللي فعلًا اتحاولت (queued/sent/delivered) — المحجوبة والفاشلة مبتتعدّش. 0 = بلا حد.
 */
class CommLimiter
{
    /** @return string|null كود السبب لو الحد اتعدّى (rate_number_hour | rate_number_day | rate_scope_day) أو null لو تمام. */
    public function check(string $toHash, ?int $universityId, ?array $limits = null): ?string
    {
        // البند 4: الحدود الفعّالة للجامعة (العام + override الأدمن) بتتبعت من الـ Gateway.
        $lim = $limits ?? (array) config('comms.limits', []);
        $counted = ['queued', 'sent', 'delivered'];

        $perHour = (int) ($lim['per_number_hour'] ?? 0);
        if ($perHour > 0 && $this->numberCount($toHash, 1, $counted) >= $perHour) {
            return 'rate_number_hour';
        }
        $perDay = (int) ($lim['per_number_day'] ?? 0);
        if ($perDay > 0 && $this->numberCount($toHash, 24, $counted) >= $perDay) {
            return 'rate_number_day';
        }
        $scopeDay = (int) ($lim['per_scope_day'] ?? 0);
        if ($scopeDay > 0) {
            $n = DB::table('comm_messages')->where('channel', 'sms')->whereIn('status', $counted)
                ->where('created_at', '>=', now()->subDay())
                ->when($universityId, fn ($q) => $q->where('university_id', $universityId), fn ($q) => $q->whereNull('university_id'))
                ->count();
            if ($n >= $scopeDay) {
                return 'rate_scope_day';
            }
        }

        return null;
    }

    private function numberCount(string $toHash, int $hours, array $statuses): int
    {
        return DB::table('comm_messages')->where('channel', 'sms')->where('to_hash', $toHash)
            ->whereIn('status', $statuses)->where('created_at', '>=', now()->subHours($hours))->count();
    }
}
