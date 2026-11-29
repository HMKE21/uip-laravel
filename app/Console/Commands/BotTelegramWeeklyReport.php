<?php

namespace App\Console\Commands;

use App\Services\Bot\BotAlertBroadcaster;
use Illuminate\Console\Command;

/** php artisan bot:telegram-weekly-report [--days=7] — التقرير الأمني الأسبوعي لأدمن Telegram. */
class BotTelegramWeeklyReport extends Command
{
    protected $signature = 'bot:telegram-weekly-report {--days=7 : Number of days to cover}';
    protected $description = 'Send the periodic (weekly) security report to linked Telegram admins';

    public function handle(BotAlertBroadcaster $b): int
    {
        $this->line('messages_sent=' . $b->sendPeriodicSummary(max(2, min(31, (int) $this->option('days')))));

        return self::SUCCESS;
    }
}
