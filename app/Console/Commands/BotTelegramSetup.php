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
    protected $signature = 'bot:telegram-setup {--url= : Base URL of the API (default APP_URL)} {--delete : Remove the webhook instead} {--bot=security : security (UIPE Security bot) or chat (UIPE Assistant bot)}';
    protected $description = 'Register the Telegram webhook and command list for the UIPE bot';

    public function handle(TelegramApi $securityApi): int
    {
        $chat = $this->option('bot') === 'chat';
        $api = $chat ? TelegramApi::forChat() : $securityApi;
        if (!$api->configured()) {
            $this->error($chat ? 'TELEGRAM_CHAT_BOT_TOKEN is missing/invalid.' : 'TELEGRAM_BOT_TOKEN is missing/invalid (or no active Telegram escalation channel).');

            return self::FAILURE;
        }
        $me = $api->call('getMe');
        $this->info('Bot: @' . ($me['result']['username'] ?? '?'));

        if ($this->option('delete')) {
            $r = $api->call('deleteWebhook');
            $this->line($r['ok'] ? 'Webhook removed.' : 'Failed: ' . $r['description']);

            return $r['ok'] ? self::SUCCESS : self::FAILURE;
        }

        $secret = (string) config($chat ? 'bot.chat_bot.webhook_secret' : 'bot.telegram.webhook_secret', '');
        if ($secret === '') {
            $name = $chat ? 'TELEGRAM_CHAT_WEBHOOK_SECRET' : 'TELEGRAM_WEBHOOK_SECRET';
            $this->error($name . ' is empty. Add this line to .env, then run again:');
            $this->line($name . '=' . Str::random(40));

            return self::FAILURE;
        }
        $url = rtrim((string) ($this->option('url') ?: config('app.url')), '/') . ($chat ? '/api/v1/bot/telegram/chat-webhook' : '/api/v1/bot/telegram/webhook');
        if (!str_starts_with($url, 'https://')) {
            $this->error("Telegram requires https. Got: {$url}");

            return self::FAILURE;
        }
        $r = $api->call('setWebhook', ['url' => $url, 'secret_token' => $secret, 'allowed_updates' => ['message', 'callback_query']]);
        $this->line(($r['ok'] ? 'Webhook set: ' . $url : 'setWebhook failed: ' . $r['description']));
        if (!$r['ok']) {
            return self::FAILURE;
        }
        BotAdminController::registerCommands($api, $chat ? \App\Services\Bot\TelegramChatBotService::COMMANDS : null);
        if ($chat) {
            BotAdminController::registerChatProfile($api);
        } else {
            BotAdminController::registerSecurityProfile($api);
        }
        $this->info('Command list registered (en + ar).');

        return self::SUCCESS;
    }
}
