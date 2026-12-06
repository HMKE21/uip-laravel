<?php

namespace App\Console\Commands;

use App\Services\Comms\CommWatchService;
use Illuminate\Console\Command;

/**
 * UIPE Communication Gateway (البند 5) — مراقب SMS pumping: نسبة تحويل أكواد الـ SMS + الارتفاع المفاجئ.
 * لو لقى شذوذ بيفتح قاطع الدايرة (إيقاف مؤقت لأكواد الـ SMS) ويسجّل حدث + تنبيه لأدمن المنصة. مجدول كل 5 دقايق.
 */
class CommsWatchCommand extends Command
{
    protected $signature = 'comms:watch';

    protected $description = 'Checks OTP SMS conversion and spikes and opens a circuit breaker when abuse is suspected.';

    public function handle(CommWatchService $watch): int
    {
        $r = $watch->run();
        $this->info('scopes=' . $r['checked'] . ' opened=' . ($r['opened'] ? implode(', ', $r['opened']) : 'none'));

        return self::SUCCESS;
    }
}
