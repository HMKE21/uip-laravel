<?php

namespace App\Console\Commands;

use App\Services\Bot\BotAlertBroadcaster;
use Illuminate\Console\Command;

/** php artisan bot:telegram-push — يبعت التنبيهات الأمنية الجديدة + الحوادث المحلولة لأدمن Telegram. شغّله كل دقيقة (شوف BOT-README.md). */
class BotTelegramPush extends Command
{
    protected $signature = 'bot:telegram-push';
    protected $description = 'Push new security alerts / resolved incidents to linked Telegram admins';

    public function handle(BotAlertBroadcaster $b): int
    {
        $s = $b->pushNew();
        $this->line("alerts={$s['alerts']} resolved={$s['resolved']} messages_sent={$s['sent']}");

        return self::SUCCESS;
    }
}
