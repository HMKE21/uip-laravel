<?php

namespace App\Console\Commands;

use App\Services\AdminRequestService;
use Illuminate\Console\Command;

class AdminRequestsMaintain extends Command
{
    protected $signature = 'admin-requests:maintain';
    protected $description = 'Admin requests: confirm paid claims, expire unpaid ones, send payment reminders and SLA alerts';

    public function handle(AdminRequestService $svc): int
    {
        $r = $svc->runMaintenance();
        $this->info("synced={$r['synced']} reminded={$r['reminded']} sla_alerts={$r['sla_alerts']}");

        return self::SUCCESS;
    }
}
