<?php

namespace App\Console\Commands;

use App\Services\Comms\CommUsageService;
use Illuminate\Console\Command;

/**
 * UIPE Communication Gateway (البند 5) — الصيانة اليومية: تجميع الاستهلاك (comm_usage_daily) ثم الاحتفاظ بالبيانات (retention).
 *   --aggregate-only   تجميع بس من غير مسح.
 *   --day=YYYY-MM-DD   إعادة تجميع يوم معيّن.
 * مجدول يوميًا 03:20.
 */
class CommsMaintainCommand extends Command
{
    protected $signature = 'comms:maintain {--aggregate-only} {--day=}';

    protected $description = 'Aggregates daily SMS usage, then applies the retention policy (old messages, bodies, events).';

    public function handle(CommUsageService $usage): int
    {
        if ($day = trim((string) $this->option('day'))) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                $this->error('--day must be YYYY-MM-DD');

                return self::FAILURE;
            }
            $this->info("aggregated {$day}: " . $usage->aggregateDay($day) . ' rows');

            return self::SUCCESS;
        }
        if ($this->option('aggregate-only')) {
            $this->info('days aggregated: ' . $usage->aggregateMissing());

            return self::SUCCESS;
        }
        $r = $usage->purge();
        $this->info(collect($r)->map(fn ($v, $k) => "{$k}={$v}")->implode(' '));

        return self::SUCCESS;
    }
}
