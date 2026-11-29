<?php

namespace App\Console\Commands;

use App\Services\AnonymizerDetectionService;
use Illuminate\Console\Command;

class AnonymizerRefreshTor extends Command
{
    protected $signature = 'anonymizer:refresh-tor';
    protected $description = 'Download the official Tor exit-node list and cache it (used by the VPN/Tor/proxy block)';

    public function handle(AnonymizerDetectionService $detector): int
    {
        $count = count($detector->refreshTorList());
        if ($count === 0) {
            $this->warn('Tor exit list is empty (download failed or blocked). The previous copy, if any, stays in use.');

            return self::FAILURE;
        }
        $this->info("Cached {$count} Tor exit addresses.");

        return self::SUCCESS;
    }
}
