<?php

namespace App\Services\Bot;

use App\Services\AuditChainService;
use App\Services\GeoIpService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * بيانات الأمان الحقيقية لأوامر البوت (/status /threats /alerts /ipcheck /reports /activity /protection) والملخص اليومي.
 * كل رقم بيتسحب من قاعدة البيانات لحظة الطلب — مفيش قيم ثابتة. أي استعلام بيفشل بيرجّع null (والبوت يكتب "غير متاح")
 * بدل ما يخترع رقم. بتتنادي بس بعد ما الجلسة تتأكد إنها أدمن أمان (شوف TelegramBotService::authorized()).
 */
class SecurityBotData
{
    private const SEV_RANK = ['critical' => 4, 'high' => 3, 'medium' => 2, 'warning' => 2, 'low' => 1, 'info' => 0];

    public function __construct(private GeoIpService $geo, private AuditChainService $chain)
    {
    }

    public static function rank(?string $sev): int
    {
        return self::SEV_RANK[strtolower((string) $sev)] ?? 0;
    }

    private function safe(callable $f): mixed
    {
        try {
            return $f();
        } catch (\Throwable $e) {
            Log::notice('bot security query failed', ['e' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        $now = now();

        return [
            'as_of'              => $now,
            'open_alerts'        => $this->safe(fn () => DB::table('security_alerts')->whereIn('status', ['open', 'escalated'])->count()),
            'critical_alerts'    => $this->safe(fn () => DB::table('security_alerts')->whereIn('status', ['open', 'escalated'])->where('severity', 'critical')->count()),
            'alerts_24h'         => $this->safe(fn () => DB::table('security_alerts')->where('created_at', '>=', $now->copy()->subDay())->count()),
            'open_incidents'     => $this->safe(fn () => DB::table('security_incidents')->whereNotIn('status', ['resolved', 'closed'])->count()),
            'critical_incidents' => $this->safe(fn () => DB::table('security_incidents')->whereNotIn('status', ['resolved', 'closed'])->where('severity', 'critical')->count()),
            'high_incidents'     => $this->safe(fn () => DB::table('security_incidents')->whereNotIn('status', ['resolved', 'closed'])->where('severity', 'high')->count()),
            'open_vulns'         => $this->safe(fn () => DB::table('vulnerabilities')->whereNull('resolved_at')->whereNull('fixed_at')->count()),
            'blocked_ips'        => $this->activeBlockedCount(),
            'suspicious_ips_24h' => $this->safe(fn () => DB::table('security_alerts')->where('created_at', '>=', $now->copy()->subDay())->whereNotNull('source_ip')->distinct()->count('source_ip')),
            'failed_logins_24h'  => $this->safe(fn () => DB::table('security_alerts')->where('created_at', '>=', $now->copy()->subDay())->where('type', 'failed_login')->count()),
            'audit_chain'        => $this->auditChain(),
        ];
    }

    private function activeBlockedCount(): ?int
    {
        return $this->safe(fn () => DB::table('blocked_ips')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count());
    }

    /** @return array{ok:?bool,checked_at:?string,sealed:?int}|null */
    private function auditChain(): ?array
    {
        return $this->safe(function () {
            $s = $this->chain->status();
            $v = $s['last_verification'] ?? null;

            return [
                'ok'         => $v ? (($v['status'] ?? '') === 'ok') : null,
                'checked_at' => $s['last_ok_at'] ?? ($v['created_at'] ?? null),
                'sealed'     => $s['sealed_rows'] ?? null,
            ];
        });
    }

    /** @return list<object> */
    public function threats(int $limit = 6): array
    {
        $rows = $this->safe(fn () => DB::table('security_incidents')->whereNotIn('status', ['resolved', 'closed'])->orderByDesc('detected_at')->limit(40)
            ->get(['reference_code', 'title', 'category', 'severity', 'status', 'source_ip', 'detected_at', 'sla_due_at'])->all());
        $rows = $rows ?? [];
        usort($rows, fn ($a, $b) => [self::rank($b->severity), (string) $b->detected_at] <=> [self::rank($a->severity), (string) $a->detected_at]);

        return array_slice($rows, 0, $limit);
    }

    /** @return list<object>|null */
    public function alerts(int $limit = 6): ?array
    {
        return $this->safe(fn () => DB::table('security_alerts')->orderByDesc('id')->limit($limit)
            ->get(['id', 'type', 'severity', 'title', 'source_ip', 'status', 'created_at'])->all());
    }

    /** @return array<string,mixed> */
    public function ipInfo(string $ip): array
    {
        $info = ['ip' => $ip, 'valid' => (bool) filter_var($ip, FILTER_VALIDATE_IP)];
        if (!$info['valid']) {
            return $info;
        }
        $info['public'] = (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        $info['blocked'] = $this->safe(fn () => DB::table('blocked_ips')->where('ip_address', $ip)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->first(['reason', 'expires_at', 'source']));
        $info['alerts_30d'] = $this->safe(fn () => DB::table('security_alerts')->where('source_ip', $ip)->where('created_at', '>=', now()->subDays(30))->count());
        $info['alerts_by_type'] = $this->safe(fn () => DB::table('security_alerts')->where('source_ip', $ip)->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('type, count(*) as c')->groupBy('type')->orderByDesc('c')->limit(4)->pluck('c', 'type')->all());
        $info['incidents'] = $this->safe(fn () => DB::table('security_incidents')->where('source_ip', $ip)->count());
        $info['last_seen'] = $this->safe(fn () => DB::table('security_alerts')->where('source_ip', $ip)->max('created_at'));
        $info['geo'] = $info['public'] ? $this->safe(fn () => $this->geo->resolve($ip, true)) : null;

        $score = 0;
        $score += $info['blocked'] ? 50 : 0;
        $score += min(30, (int) ($info['alerts_30d'] ?? 0) * 3);
        $score += min(20, (int) ($info['incidents'] ?? 0) * 10);
        $geo = $info['geo'] ?? [];
        $score += (!empty($geo['proxy']) ? 10 : 0) + (!empty($geo['hosting']) ? 5 : 0);
        $info['risk_score'] = min(100, $score);
        $info['risk_label'] = $score >= 70 ? 'high' : ($score >= 35 ? 'medium' : ($score > 0 ? 'low' : 'clean'));

        return $info;
    }

    /** @return array{files:list<object>|null,open_incidents:?int,resolved_30d:?int} */
    public function reports(): array
    {
        return [
            'files'          => $this->safe(fn () => DB::table('security_report_files')->where('is_archived', 0)->orderByDesc('id')->limit(5)->get(['title', 'file_extension', 'created_at'])->all()),
            'open_incidents' => $this->safe(fn () => DB::table('security_incidents')->whereNotIn('status', ['resolved', 'closed'])->count()),
            'resolved_30d'   => $this->safe(fn () => DB::table('security_incidents')->whereIn('status', ['resolved', 'closed'])->where('resolved_at', '>=', now()->subDays(30))->count()),
        ];
    }

    /** @return list<object>|null */
    public function activity(int $limit = 8): ?array
    {
        return $this->safe(fn () => DB::table('audit_logs')->orderByDesc('id')->limit($limit)->get(['action', 'ip_address', 'created_at'])->all());
    }

    /** @return array<string,mixed> */
    public function protection(): array
    {
        return [
            'blocked_ips'       => $this->activeBlockedCount(),
            'blocked_24h'       => $this->safe(fn () => DB::table('blocked_ips')->where('created_at', '>=', now()->subDay())->count()),
            'audit_chain'       => $this->auditChain(),
            'open_vulns'        => $this->safe(fn () => DB::table('vulnerabilities')->whereNull('resolved_at')->whereNull('fixed_at')->count()),
            'critical_vulns'    => $this->safe(fn () => DB::table('vulnerabilities')->whereNull('resolved_at')->whereNull('fixed_at')->where('severity', 'critical')->count()),
        ];
    }

    /** @return array<string,mixed> ملخص يومي (24 ساعة) — نفس periodSummary(1). */
    public function dailySummary(): array
    {
        return $this->periodSummary(1);
    }

    /** تنبيهات الأمان الحقيقية (من غير تنبيهات صحة السيرفر health_*). */
    private function secAlerts(): \Illuminate\Database\Query\Builder
    {
        return DB::table('security_alerts')->where('type', 'not like', \App\Services\SecurityHealthService::ALERT_PREFIX . '%');
    }

    /**
     * ملخص/تقرير دوري لآخر $days يوم (1 = يومي، 7 = أسبوعي): أعداد حسب مستوى الخطورة، أكتر أنواع التهديد وأكتر مصادر الهجمات، الحوادث، الحظر.
     *
     * @return array<string,mixed>
     */
    public function periodSummary(int $days = 1): array
    {
        $days = max(1, min(31, $days));
        $since = now()->subDays($days);
        $bySev = $this->safe(fn () => $this->secAlerts()->where('created_at', '>=', $since)->selectRaw('severity, count(*) as c')->groupBy('severity')->pluck('c', 'severity')->all());
        $level = ['critical' => null, 'high' => null, 'medium' => null, 'low' => null];
        if (is_array($bySev)) {
            $level = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0];
            foreach ($bySev as $sev => $c) {
                $level[self::level((string) $sev)] += (int) $c;
            }
        }

        return [
            'days'            => $days,
            'since'           => $since,
            'alerts_total'    => $this->safe(fn () => $this->secAlerts()->where('created_at', '>=', $since)->count()),
            'alerts_critical' => $level['critical'],
            'alerts_high'     => $level['high'],
            'alerts_medium'   => $level['medium'],
            'alerts_low'      => $level['low'],
            'top_types'       => $this->safe(fn () => $this->secAlerts()->where('created_at', '>=', $since)->selectRaw('type, count(*) as c')->groupBy('type')->orderByDesc('c')->limit(3)->pluck('c', 'type')->all()),
            'top_sources'     => $this->safe(fn () => $this->secAlerts()->where('created_at', '>=', $since)->whereNotNull('source_ip')->selectRaw('source_ip, count(*) as c')->groupBy('source_ip')->orderByDesc('c')->limit(3)->pluck('c', 'source_ip')->all()),
            'incidents_new'   => $this->safe(fn () => DB::table('security_incidents')->where('detected_at', '>=', $since)->count()),
            'incidents_resolved' => $this->safe(fn () => DB::table('security_incidents')->where('resolved_at', '>=', $since)->count()),
            'incidents_open'  => $this->safe(fn () => DB::table('security_incidents')->whereNotIn('status', ['resolved', 'closed'])->count()),
            'blocked_new'     => $this->safe(fn () => DB::table('blocked_ips')->where('created_at', '>=', $since)->count()),
            'failed_logins'   => $this->safe(fn () => $this->secAlerts()->where('created_at', '>=', $since)->where('type', 'failed_login')->count()),
            'vulns_open'      => $this->safe(fn () => DB::table('vulnerabilities')->whereNull('resolved_at')->whereNull('fixed_at')->count()),
            'audit_chain'     => $this->auditChain(),
        ];
    }

    /** أحدث عناوين IP اتحظرت. @return list<object>|null */
    public function recentBlocks(int $limit = 8): ?array
    {
        return $this->safe(fn () => DB::table('blocked_ips')->orderByDesc('id')->limit($limit)->get()->all());
    }

    /** مستوى الخطورة المبسّط اللي بيظهر في البوت: low | medium | high | critical. */
    public static function level(?string $sev): string
    {
        return match (strtolower((string) $sev)) {
            'critical' => 'critical',
            'high' => 'high',
            'medium', 'warning' => 'medium',
            default => 'low',
        };
    }

    /** التنبيه محتاج تدخل المسؤول: خطورة مرتفعة/حرجة ولسه مفتوح/متصعّد ومفيش حظر تلقائي للمصدر. */
    public function alertNeedsIntervention(object $alert): bool
    {
        return self::rank($alert->severity ?? null) >= 3
            && in_array((string) ($alert->status ?? 'open'), ['open', 'escalated'], true)
            && $this->actionFor($alert) !== 'ip_blocked';
    }

    /** إجراء حقيقي اتاخد على الـ IP/التنبيه (مش نص مخترع). */
    public function actionFor(object $alert): string
    {
        if (!empty($alert->source_ip)) {
            $b = $this->safe(fn () => DB::table('blocked_ips')->where('ip_address', $alert->source_ip)->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists());
            if ($b) {
                return 'ip_blocked';
            }
        }

        return match ($alert->status ?? 'open') {
            'acknowledged' => 'acknowledged',
            'resolved'     => 'resolved',
            'escalated'    => 'escalated',
            default        => 'awaiting_review',
        };
    }

    public function country(?string $ip): ?string
    {
        if (!$ip || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }
        $g = $this->safe(fn () => $this->geo->resolve($ip));

        return $g && ($g['status'] ?? '') === 'ok' ? (string) ($g['name'] ?? $g['code'] ?? '') ?: null : null;
    }
}
