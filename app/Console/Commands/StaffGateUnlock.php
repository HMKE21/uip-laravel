<?php

namespace App\Console\Commands;

use App\Support\StaffGate;
use Illuminate\Console\Command;

/**
 * Lifts a staff-gate lock-out from the server console (the lock is deliberately long and escalating, so staff
 * who locked themselves out need a way back that does not depend on the gate itself):
 *   php artisan staff-gate:unlock 41.65.10.20
 *   php artisan staff-gate:unlock --global      (also lifts the pause that hits every device)
 */
class StaffGateUnlock extends Command
{
    protected $signature = 'staff-gate:unlock {ip? : the network address of the locked device} {--global : also lift the global pause}';

    protected $description = 'Lift a staff access-code lock-out for one network address (and optionally the global pause)';

    public function handle(): int
    {
        $ip = (string) ($this->argument('ip') ?? '');
        $global = (bool) $this->option('global');
        if ($ip === '' && !$global) {
            $this->error('Give an IP address, or use --global.');

            return self::FAILURE;
        }
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $this->error('That is not a valid IP address.');

            return self::FAILURE;
        }
        StaffGate::unlockNetwork($ip !== '' ? $ip : '0.0.0.0', $global);
        $this->info('Done.' . ($ip !== '' ? " Lock for {$ip} lifted." : ''));

        return self::SUCCESS;
    }
}
