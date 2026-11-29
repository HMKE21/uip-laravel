<?php

namespace App\Console\Commands;

use App\Services\Bot\BotAlertBroadcaster;
use Illuminate\Console\Command;

/** php artisan bot:telegram-daily-summary — الملخص الأمني اليومي لأدمن Telegram. */
class BotTelegramDailySummary extends Command
{
    protected $signature = 'bot:telegram-daily-summary';
    protected $description = 'Send the daily security summary to linked Telegram admins';

    public function handle(BotAlertBroadcaster $b): int
    {
        $this->line('messages_sent=' . $b->sendPeriodicSummary(1));

        return self::SUCCESS;
    }
}
