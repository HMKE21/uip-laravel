<?php

use App\Http\Controllers\Api\BotAdminController;
use App\Http\Controllers\Api\BotChatController;
use App\Http\Controllers\Api\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| UIPE Bot — شات الموقع + Telegram + إدارة قاعدة المعرفة
|--------------------------------------------------------------------------
| يتحمّل من routes/api.php بسطر واحد:  require __DIR__ . '/bot.php';
*/
Route::prefix('v1')->group(function () {
    // شات الموقع (زوار + مسجّلين)
    Route::prefix('bot')->middleware('uip.auth.optional')->group(function () {
        Route::get('/welcome', [BotChatController::class, 'welcome']);
        Route::post('/chat', [BotChatController::class, 'chat']);
        Route::get('/history', [BotChatController::class, 'history']);
        Route::post('/feedback', [BotChatController::class, 'feedback']);
        Route::post('/reset', [BotChatController::class, 'reset']);
    });

    // Telegram webhook (مفيش auth عادي — بيتأمّن بالسر في الهيدر)
    Route::post('/bot/telegram/webhook', [TelegramWebhookController::class, 'handle']);

    // إدارة (أدمن المنصة)
    Route::prefix('admin/bot')->middleware(['uip.auth', 'uip.admin'])->group(function () {
        Route::get('/stats', [BotAdminController::class, 'stats']);
        Route::get('/unmatched', [BotAdminController::class, 'unmatched']);
        Route::post('/test', [BotAdminController::class, 'test']);
        Route::get('/telegram', [BotAdminController::class, 'telegramStatus']);
        Route::post('/telegram/setup', [BotAdminController::class, 'telegramSetup']);
        Route::get('/knowledge', [BotAdminController::class, 'index']);
        Route::post('/knowledge', [BotAdminController::class, 'store']);
        Route::get('/knowledge/{id}', [BotAdminController::class, 'show'])->whereNumber('id');
        Route::put('/knowledge/{id}', [BotAdminController::class, 'update'])->whereNumber('id');
        Route::delete('/knowledge/{id}', [BotAdminController::class, 'destroy'])->whereNumber('id');
        Route::post('/knowledge/{id}/active', [BotAdminController::class, 'setActive'])->whereNumber('id');
    });

    // فريق الأمان: كود ربط Telegram (الدور بيتأكد منه جوّه الكنترولر)
    Route::post('/security/bot/link-code', [BotAdminController::class, 'linkCode'])->middleware('uip.auth');
});
