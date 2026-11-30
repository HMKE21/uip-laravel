<?php

namespace App\Console\Commands;

use App\Services\Deen\DeenSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * php artisan deen:sync-prune — يشيل مستندات المزامنة المحذوفة (tombstones) الأقدم من DEEN_SYNC_TOMBSTONE_DAYS (الافتراضي 90 يوم).
 * يتجدول مرة في اليوم (مثلًا في routes/console.php:  Schedule::command('deen:sync-prune')->daily();).
 */
class DeenSyncPrune extends Command
{
    protected $signature = 'deen:sync-prune';
    protected $description = 'Deen: delete old sync tombstones.';

    public function handle(DeenSyncService $svc): int
    {
        if (!Schema::hasTable('deen_sync_docs')) {
            $this->error('Sync tables are missing. Run php artisan migrate first.');

            return self::FAILURE;
        }
        $this->info('Pruned ' . $svc->prune() . ' tombstone(s).');

        return self::SUCCESS;
    }
}
