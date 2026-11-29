<?php

namespace App\Console\Commands;

use App\Services\Bot\BotAlertBroadcaster;
use Illuminate\Console\Command;

/** php artisan bot:telegram-push — يبعت التنبيهات الأمنية الجديدة + حظر IP + الحوادث (جديدة/متأخرة/محلولة) لأدمن الأمان على Telegram. شغّله كل دقيقة (شوف routes/console.php). */
class BotTelegramPush extends Command
{
    protected $signature = 'bot:telegram-push';
    protected $description = 'Push new security alerts, IP blocks and incident updates to linked Telegram admins';

    public function handle(BotAlertBroadcaster $b): int
    {
        $s = $b->pushNew();
        $this->line("alerts={$s['alerts']} blocks={$s['blocks']} incidents={$s['incidents']} overdue={$s['overdue']} resolved={$s['resolved']} messages_sent={$s['sent']}");

        return self::SUCCESS;
    }
}
