<?php

namespace App\Services\Comms;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * UIPE Communication Gateway — البند 5: سجل أحداث الحماية (audit) + تنبيه أدمن المنصة.
 *
 * record() آمن دايمًا (مبيرميش استثناء). notify=true بيبعت إشعار داخلي لأدمن المنصة، بحد: نفس النوع/النطاق مرة كل 30 دقيقة.
 * الأحداث ما بتخزنش أرقام ولا IP صريحة (بس hash مختصر/مقنّع).
 */
class CommSecurityEvents
{
    public const KINDS = [
        'circuit_open', 'circuit_close', 'rate_ip', 'low_conversion', 'spike', 'prefix_blocked',
        'bad_number', 'webhook_invalid', 'dlr_anti_spam', 'config_change', 'purge',
    ];

    /** @param array<string,mixed> $detail */
    public function record(string $kind, string $summary, array $detail = [], string $severity = 'info', ?int $universityId = null, ?int $byUserId = null, bool $notify = false): void
    {
        try {
            DB::table('comm_security_events')->insert([
                'kind' => mb_substr($kind, 0, 32),
                'severity' => in_array($severity, ['info', 'warning', 'high'], true) ? $severity : 'info',
                'university_id' => $universityId,
                'summary' => mb_substr($summary, 0, 240),
                'detail' => $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null,
                'by_user_id' => $byUserId,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('CommSecurityEvents::record failed', ['error' => $e->getMessage(), 'kind' => $kind]);
        }
        if ($severity !== 'info') {
            Log::warning('comms.security ' . $kind, ['summary' => $summary, 'university_id' => $universityId] + $detail);
        }
        if ($notify) {
            $this->notifyAdmins($kind, $summary, $universityId);
        }
    }

    /** نفس النوع/النطاق مرة كل 30 دقيقة كحد أقصى. */
    private function notifyAdmins(string $kind, string $summary, ?int $universityId): void
    {
        try {
            if (!Cache::add('comm_evt_notify:' . $kind . ':' . ($universityId ?: 0), 1, now()->addMinutes(30))) {
                return;
            }
            $ids = DB::table('users as u')->join('user_roles as ur', 'ur.user_id', '=', 'u.id')->join('roles as r', 'r.id', '=', 'ur.role_id')
                ->whereIn('r.slug', ['security_admin', 'admin'])->where('u.status', 'active')->whereNull('u.deleted_at')
                ->distinct()->limit(25)->pluck('u.id');
            $svc = app(\App\Services\NotificationService::class);
            foreach ($ids as $id) {
                $svc->notify((int) $id, 'system_comms_security', 'تنبيه حماية بوابة الرسائل', $summary, null, 'urgent');
            }
        } catch (Throwable $e) {
            Log::warning('CommSecurityEvents::notifyAdmins failed', ['error' => $e->getMessage()]);
        }
    }

    /** @return array{items:array<int,array<string,mixed>>,total:int} */
    public function page(?string $kind, ?string $severity, ?int $universityId, int $page, int $per): array
    {
        $q = DB::table('comm_security_events')
            ->when($kind, fn ($w) => $w->where('kind', $kind))
            ->when($severity, fn ($w) => $w->where('severity', $severity))
            ->when($universityId, fn ($w) => $w->where('university_id', $universityId));
        $total = (clone $q)->count();
        $items = $q->orderByDesc('id')->forPage(max(1, $page), $per)->get()->map(function ($r) {
            $r = (array) $r;
            $r['detail'] = is_string($r['detail'] ?? null) ? json_decode($r['detail'], true) : ($r['detail'] ?? null);

            return $r;
        })->all();

        return ['items' => $items, 'total' => $total];
    }
}
