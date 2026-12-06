<?php

namespace App\Services\Comms;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * UIPE Communication Gateway — البند 5: المراقب (watchdog) ضد SMS pumping.
 *
 *  • مقياس التحويل: أكواد SMS اتبعتت ← اتدخلت فعلًا (verified_at). نسبة واطية جدًا على عيّنة كفاية = حد بيستنزف الرصيد
 *    من غير ما يكمّل → فتح القاطع (CommCircuitService) وإيقاف أكواد الـ SMS مؤقتًا + تنبيه أدمن المنصة.
 *  • الارتفاع المفاجئ: عدد الأكواد في آخر N دقيقة أكبر بكتير من المعتاد (متوسط آخر 24 ساعة لنفس المدة).
 * بيتقيّم المنصة كلها (قاطع g) وكل جامعة لوحدها (قاطع u:{id}). الأرقام من config('comms.monitoring').
 *
 * markVerified(): بيتنادي من OtpService لما الكود يتدخل صح، فبيعلّم آخر رسالة SMS للمستخدم/الغرض (مقياس التحويل).
 */
class CommWatchService
{
    public function __construct(private CommCircuitService $circuits, private CommSecurityEvents $events)
    {
    }

    /** يعلّم آخر SMS كود اتبعت للمستخدم لنفس الغرض (آخر 15 دقيقة) إنه اتدخل. آمن دايمًا. */
    public static function markVerified(string $purpose, int $userId): void
    {
        try {
            $id = DB::table('comm_messages')->where('user_id', $userId)->where('channel', 'sms')->where('is_secret', true)
                ->where('purpose', 'otp.' . $purpose)->whereIn('status', ['sent', 'delivered'])->whereNull('verified_at')
                ->where('created_at', '>=', now()->subMinutes(15))->orderByDesc('id')->value('id');
            if ($id) {
                DB::table('comm_messages')->where('id', $id)->update(['verified_at' => now()]);
            }
        } catch (Throwable) {
            // الجدول/العمود لسه مش موجود (قبل migrate) — مش مشكلة.
        }
    }

    /** @return array<string,mixed> ملخص اللي اتعمل (للأمر والتقارير). */
    public function run(): array
    {
        $summary = ['opened' => [], 'checked' => 0];
        try {
            $scopes = [null]; // المنصة كلها
            $unis = DB::table('comm_messages')->where('channel', 'sms')->where('is_secret', true)->whereNotNull('university_id')
                ->where('created_at', '>=', now()->subDay())->distinct()->pluck('university_id')->all();
            foreach ($unis as $u) {
                $scopes[] = (int) $u;
            }
            foreach ($scopes as $uni) {
                $summary['checked']++;
                if ($r = $this->checkConversion($uni)) {
                    $summary['opened'][] = $r;
                }
                if ($r = $this->checkSpike($uni)) {
                    $summary['opened'][] = $r;
                }
            }
        } catch (Throwable $e) {
            Log::warning('CommWatchService::run failed', ['error' => $e->getMessage()]);
        }

        return $summary;
    }

    private function otpQuery(?int $uni)
    {
        return DB::table('comm_messages')->where('channel', 'sms')->where('is_secret', true)
            ->when($uni, fn ($q) => $q->where('university_id', $uni));
    }

    /** @return string|null وصف القاطع اللي اتفتح. */
    private function checkConversion(?int $uni): ?string
    {
        $c = (array) config('comms.monitoring.conversion', []);
        $window = max(5, (int) ($c['window_minutes'] ?? 30));
        $grace = max(0, (int) ($c['grace_minutes'] ?? 3));
        $min = max(5, (int) ($c['min_sample'] ?? 30));
        $rate = (float) ($c['min_rate'] ?? 0.15);
        $key = CommCircuitService::scopeKey($uni);
        if ($this->circuits->blocking($uni) && ($this->circuits->blocking($uni)['scope'] ?? '') === $key) {
            return null; // مفتوح أصلًا.
        }

        $q = $this->otpQuery($uni)->whereIn('status', ['sent', 'delivered'])
            ->where('created_at', '>=', now()->subMinutes($window))->where('created_at', '<=', now()->subMinutes($grace));
        $n = (clone $q)->count();
        if ($n < $min) {
            return null;
        }
        $ok = (clone $q)->whereNotNull('verified_at')->count();
        $conv = $ok / $n;
        if ($conv >= $rate) {
            return null;
        }
        $pause = max(5, (int) ($c['pause_minutes'] ?? 60));
        $pct = round($conv * 100, 1);
        $this->events->record('low_conversion', "Only {$pct}% of {$n} OTP SMS were used in {$window} min ({$key}).", ['sample' => $n, 'verified' => $ok, 'rate' => round($conv, 4), 'window_min' => $window], 'high', $uni, null, false);
        $this->circuits->open($key, 'low_conversion', $pause, ['sample' => $n, 'verified' => $ok, 'rate' => round($conv, 4)]);

        return "{$key}: low_conversion";
    }

    /** @return string|null */
    private function checkSpike(?int $uni): ?string
    {
        $c = (array) config('comms.monitoring.spike', []);
        $window = max(2, (int) ($c['window_minutes'] ?? 10));
        $factor = max(2.0, (float) ($c['factor'] ?? 6));
        $minCount = max(10, (int) ($c['min_count'] ?? 60));
        $key = CommCircuitService::scopeKey($uni);
        if (($this->circuits->blocking($uni)['scope'] ?? '') === $key) {
            return null;
        }

        $counted = ['queued', 'sent', 'delivered'];
        $now = $this->otpQuery($uni)->whereIn('status', $counted)->where('created_at', '>=', now()->subMinutes($window))->count();
        if ($now < $minCount) {
            return null;
        }
        $prev = $this->otpQuery($uni)->whereIn('status', $counted)
            ->where('created_at', '>=', now()->subDay())->where('created_at', '<', now()->subMinutes($window))->count();
        $buckets = max(1.0, (24 * 60 - $window) / $window);
        $baseline = $prev / $buckets;
        $threshold = max($minCount, $baseline * $factor);
        if ($now <= $threshold) {
            return null;
        }
        $pause = max(5, (int) ($c['pause_minutes'] ?? 30));
        $this->events->record('spike', "OTP SMS spike: {$now} in {$window} min (usual ≈ " . round($baseline, 1) . ") ({$key}).", ['count' => $now, 'baseline' => round($baseline, 2), 'window_min' => $window], 'high', $uni, null, false);
        $this->circuits->open($key, 'spike', $pause, ['count' => $now, 'baseline' => round($baseline, 2)]);

        return "{$key}: spike";
    }

    /**
     * ملخص لحظي للواجهة (آخر $hours ساعة): إرسال/تسليم/تحويل/حظر/تكلفة.
     *
     * @return array<string,mixed>
     */
    public function overview(?int $uni, int $hours = 24): array
    {
        $hours = max(1, min(24 * 30, $hours));
        $since = now()->subHours($hours);
        $base = fn () => DB::table('comm_messages')->where('created_at', '>=', $since)->when($uni, fn ($q) => $q->where('university_id', $uni));

        $byStatus = $base()->where('channel', 'sms')->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
        $blocked = $base()->where('channel', 'sms')->where('status', 'blocked')->selectRaw('error_code, COUNT(*) as n')->groupBy('error_code')->pluck('n', 'error_code')->map(fn ($n) => (int) $n)->all();
        $accepted = (int) (($byStatus['sent'] ?? 0) + ($byStatus['delivered'] ?? 0));
        $delivered = $base()->where('channel', 'sms')->where('dlr_status', 'delivered')->count();
        $undelivered = $base()->where('channel', 'sms')->where('dlr_status', 'failed')->count();
        $otp = $base()->where('channel', 'sms')->where('is_secret', true)->whereIn('status', ['sent', 'delivered'])->where('created_at', '<=', now()->subMinutes(3));
        $otpN = (clone $otp)->count();
        $otpOk = (clone $otp)->whereNotNull('verified_at')->count();
        $cost = $base()->where('channel', 'sms')->where('cost_micro', '>', 0)->selectRaw('cost_currency, SUM(cost_micro) as micro')->groupBy('cost_currency')->get()
            ->map(fn ($r) => ['currency' => (string) $r->cost_currency, 'amount' => CommCostService::fromMicro((int) $r->micro)])->all();

        return [
            'hours' => $hours,
            'sms' => [
                'by_status' => $byStatus, 'accepted' => $accepted, 'blocked_by_reason' => $blocked,
                'delivered_confirmed' => $delivered, 'undelivered' => $undelivered,
                'delivery_rate' => $accepted > 0 ? round($delivered / $accepted, 4) : null,
            ],
            'otp' => ['sent' => $otpN, 'verified' => $otpOk, 'conversion' => $otpN > 0 ? round($otpOk / $otpN, 4) : null],
            'cost' => $cost,
            'open_circuits' => $this->circuits->list($uni, true),
        ];
    }
}
