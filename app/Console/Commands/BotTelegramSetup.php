<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\BotAdminController;
use App\Services\Bot\TelegramApi;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * php artisan bot:telegram-setup [--url=https://api.example.com] [--delete]
 * بيسجّل webhook البوت + قايمة الأوامر (إنجليزي + عربي) على Telegram. محتاج TELEGRAM_BOT_TOKEN و TELEGRAM_WEBHOOK_SECRET في .env.
 */
class BotTelegramSetup extends Command
{
    protected $signature = 'bot:telegram-setup {--url= : Base URL of the API (default APP_URL)} {--delete : Remove the webhook instead}';
    protected $description = 'Register the Telegram webhook and command list for the UIPE bot';

    public function handle(TelegramApi $api): int
    {
        if (!$api->configured()) {
            $this->error('TELEGRAM_BOT_TOKEN is missing/invalid (or no active Telegram escalation channel).');

            return self::FAILURE;
        }
        $me = $api->call('getMe');
        $this->info('Bot: @' . ($me['result']['username'] ?? '?'));

        if ($this->option('delete')) {
            $r = $api->call('deleteWebhook');
            $this->line($r['ok'] ? 'Webhook removed.' : 'Failed: ' . $r['description']);

            return $r['ok'] ? self::SUCCESS : self::FAILURE;
        }

        $secret = (string) config('bot.telegram.webhook_secret', '');
        if ($secret === '') {
            $this->error('TELEGRAM_WEBHOOK_SECRET is empty. Add this line to .env, then run again:');
            $this->line('TELEGRAM_WEBHOOK_SECRET=' . Str::random(40));

            return self::FAILURE;
        }
        $url = rtrim((string) ($this->option('url') ?: config('app.url')), '/') . '/api/v1/bot/telegram/webhook';
        if (!str_starts_with($url, 'https://')) {
            $this->error("Telegram requires https. Got: {$url}");

            return self::FAILURE;
        }
        $r = $api->call('setWebhook', ['url' => $url, 'secret_token' => $secret, 'allowed_updates' => ['message', 'callback_query']]);
        $this->line(($r['ok'] ? 'Webhook set: ' . $url : 'setWebhook failed: ' . $r['description']));
        if (!$r['ok']) {
            return self::FAILURE;
        }
        BotAdminController::registerCommands($api);
        $this->info('Command list registered (en + ar).');

        return self::SUCCESS;
    }
}
