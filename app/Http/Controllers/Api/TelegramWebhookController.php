<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Bot\TelegramBotService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/v1/bot/telegram/webhook — Telegram بيبعت التحديثات هنا.
 * التحقق: هيدر X-Telegram-Bot-Api-Secret-Token لازم يساوي TELEGRAM_WEBHOOK_SECRET (مقارنة ثابتة الزمن). من غيره = 403.
 * بنرجّع 200 بسرعة والمعالجة بتتم بعد الرد (أو فورًا لو TELEGRAM_SYNC=true على استضافة مش بتدعم after-response).
 */
class TelegramWebhookController extends Controller
{
    public function handle(Request $request, TelegramBotService $bot)
    {
        $secret = (string) config('bot.telegram.webhook_secret', '');
        if (!config('bot.telegram.enabled', true) || $secret === '') {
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
        if (!Cache::add('uipe_bot:tg_update:' . $uid, 1, now()->addMinutes(10))) {
            return response()->json(['ok' => true]);
        }

        $run = function () use ($bot, $update) {
            try {
                $bot->handleUpdate($update);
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
