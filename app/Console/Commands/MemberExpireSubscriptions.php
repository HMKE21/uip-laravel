<?php

namespace App\Console\Commands;

use App\Services\MemberBillingService;
use Illuminate\Console\Command;

class MemberExpireSubscriptions extends Command
{
    protected $signature = 'member:expire-subscriptions';
    protected $description = 'Mark expired member subscriptions as expired (closing the service) and send expiry reminders.';

    public function handle(MemberBillingService $billing): int
    {
        $r = $billing->expireDue();
        $this->info("Expired {$r['expired']} subscription(s), reminded {$r['reminded']}.");
        return self::SUCCESS;
    }
}
