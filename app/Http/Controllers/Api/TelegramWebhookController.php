<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Bot\TelegramBotService;
use App\Services\Bot\TelegramChatBotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/v1/bot/telegram/webhook       — بوت الأمان (UIPE Security)
 * POST /api/v1/bot/telegram/chat-webhook  — بوت المحادثة العام (UIPE Assistant)
 * التحقق: هيدر X-Telegram-Bot-Api-Secret-Token لازم يساوي سر البوت (مقارنة ثابتة الزمن). من غيره = 403.
 * بنرجّع 200 بسرعة والمعالجة بتتم بعد الرد (أو فورًا لو TELEGRAM_SYNC=true على استضافة مش بتدعم after-response).
 */
class TelegramWebhookController extends Controller
{
    public function handle(Request $request, TelegramBotService $bot)
    {
        return $this->process(
            $request, (bool) config('bot.telegram.enabled', true), (string) config('bot.telegram.webhook_secret', ''),
            'uipe_bot:tg_update:', fn (array $u) => $bot->handleUpdate($u)
        );
    }

    public function handleChat(Request $request, TelegramChatBotService $bot)
    {
        $enabled = (bool) config('bot.enabled', true) && (bool) config('bot.chat_bot.enabled', true);

        return $this->process(
            $request, $enabled, (string) config('bot.chat_bot.webhook_secret', ''),
            'uipe_bot:tgc_update:', fn (array $u) => $bot->handleUpdate($u)
        );
    }

    private function process(Request $request, bool $enabled, string $secret, string $dedupePrefix, \Closure $handler)
    {
        if (!$enabled || $secret === '') {
            return response()->json(['ok' => false], 503);
        }
        if (!hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token', ''))) {
            return response()->json(['ok' => false], 403);
        }
        $update = $request->json()->all();
        $uid = $update['update_id'] ?? null;
        if (!is_array($update) || $uid === null) {
            return response()->json(['ok' => true]);
        }
        // Telegram بيعيد الإرسال لو التأخير زاد — ماتعالجش نفس التحديث مرتين.
        try {
            if (!Cache::add($dedupePrefix . $uid, 1, now()->addMinutes(10))) {
                return response()->json(['ok' => true]);
            }
        } catch (\Throwable $e) {
            // الكاش وقع؟ كمّل من غير منع تكرار بدل ما الـ webhook يرجّع 500 وتليجرام يفضل يعيد الإرسال.
            Log::notice('telegram dedupe cache failed', ['e' => mb_substr($e->getMessage(), 0, 200)]);
        }

        $run = function () use ($handler, $update) {
            try {
                $handler($update);
            } catch (\Throwable $e) {
                Log::warning('telegram update failed', ['e' => mb_substr($e->getMessage(), 0, 300), 'at' => $e->getFile() . ':' . $e->getLine()]);
            }
        };
        if (config('bot.telegram.sync', false)) {
            $run();
        } else {
            dispatch($run)->afterResponse();
        }

        return response()->json(['ok' => true]);
    }
}
