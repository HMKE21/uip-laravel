<?php

namespace App\Console\Commands;

use App\Services\Realtime\FailoverEngine;
use App\Services\Realtime\FailoverStore;
use App\Services\Realtime\HealthMonitor;
use App\Services\Realtime\HealthProbe;
use App\Services\Realtime\HealthStore;
use App\Services\Realtime\RealtimeManager;
use App\Services\Realtime\RealtimeSettings;
use Illuminate\Console\Command;

/**
 * فحص صحة مزوّدي الـ Realtime (Reverb / Pusher) — خطة Pusher الاحتياطي، بند 5.
 * بيتشغّل من الـ scheduler كل دقيقة، وبيعيد الفحص جواه كل threshold.health_interval_seconds (الافتراضي 15)
 * لحد قرب نهاية الدقيقة — لأن cron مابينزلش تحت دقيقة (نفس فكرة sfu:health).
 *
 *   php artisan realtime:health          # الدورة الكاملة (للـ scheduler)
 *   php artisan realtime:health --once   # فحص واحد وبيطبع النتيجة + ملخص النافذة (للتجربة اليدوية)
 *
 * بيفحص بس المزوّد المجهّز بمفاتيحه الكاملة. وبيمسح العدّادات القديمة مرة في الساعة (retention_hours).
 *
 * بند 6: بعد كل دورة فحص بيتنادى FailoverEngine::evaluate() — محرك القرار اللي بيبدّل المزوّد النشط في وضع auto.
 */
class RealtimeHealthCheck extends Command
{
    protected $signature = 'realtime:health {--once : فحص واحد وبيطبع النتيجة}';

    protected $description = 'Probe the realtime providers (Reverb / Pusher) and record their health';

    public function handle(): int
    {
        $once = (bool) $this->option('once');
        $interval = max(5, RealtimeSettings::threshold('health_interval_seconds') ?: 15);
        $deadline = time() + 52; // نخلّص قبل الدقيقة الجاية عشان withoutOverlapping مايفوّتش دورة

        if ($once || (int) date('i') === 7) {
            $removed = HealthStore::prune((int) config('realtime.health.retention_hours', 48))
                + FailoverStore::pruneEvents((int) config('realtime.failover.events_keep_days', 90));
            if ($once && $removed > 0) {
                $this->line("pruned rows: {$removed}");
            }
        }

        do {
            foreach (RealtimeManager::PROVIDERS as $provider) {
                $r = HealthProbe::run($provider);
                if ($once) {
                    $this->printResult($provider, $r);
                }
            }
            $evaluation = FailoverEngine::evaluate();
            if ($once) {
                $this->printSummary();
                $this->printDecision($evaluation);
                break;
            }
            sleep($interval);
        } while (time() + $interval < $deadline);

        return self::SUCCESS;
    }

    /** @param array{ok:bool,latency_ms:?int,error:?string,meta:array<string,mixed>}|null $r */
    private function printResult(string $provider, ?array $r): void
    {
        if ($r === null) {
            $this->line($provider . ': skipped (keys not configured)');

            return;
        }
        $this->line($provider . ': ' . ($r['ok'] ? 'OK' : 'FAIL ' . $r['error'])
            . ' latency=' . ($r['latency_ms'] ?? '-') . 'ms'
            . ' channels=' . ($r['meta']['channels'] ?? '-')
            . ' connections=' . ($r['meta']['connections'] ?? '-')
            . ' queue=' . ($r['meta']['queue'] ?? '-')
            . ' load=' . ($r['meta']['load'] ?? '-'));
    }

    private function printSummary(): void
    {
        foreach (HealthMonitor::snapshot() as $provider => $s) {
            $this->line(sprintf(
                '[%s] publish ok/fail=%d/%d avg=%sms | probe ok/fail=%d/%d avg=%sms | clients=%d failed=%d | probe_fresh=%s',
                $provider,
                $s['publish']['ok'], $s['publish']['fail'], $s['publish']['avg_ms'] ?? '-',
                $s['probe']['ok'], $s['probe']['fail'], $s['probe']['avg_ms'] ?? '-',
                $s['clients']['reporters'], $s['clients']['failed'],
                $s['probe_fresh'] ? 'yes' : 'no'
            ));
        }
    }

    /** @param array{decision:?array<string,mixed>,switched:bool,state:?array<string,mixed>} $e */
    private function printDecision(array $e): void
    {
        $d = $e['decision'];
        if ($d === null) {
            $this->line('failover: no decision (storage unavailable)');

            return;
        }
        $this->line(sprintf(
            'failover: active=%s reason=%s%s | reverb=%s pusher=%s',
            $d['provider'], $d['reason'], $e['switched'] ? ' (SWITCHED)' : '',
            $d['assessments']['reverb']['status'], $d['assessments']['pusher']['status']
        ));
    }
}
