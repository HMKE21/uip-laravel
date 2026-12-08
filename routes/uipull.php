<?php

use App\Http\Controllers\Api\UIPullApiController;
use Illuminate\Support\Facades\Route;

/**
 * UIPull — تحميل فيديو/صوت/صورة من لينك إلى "جهازي". بيتحمّل من آخر routes/api.php (فبيورث prefix /api).
 * نفس حماية My PC: uip.auth + فحص DriveAdminSettings::denial جوّه الكنترولر.
 */
Route::prefix('uipull')->middleware(['uip.auth'])->group(function () {
    Route::get('/config', [UIPullApiController::class, 'config'])->middleware('throttle:60,1');
    Route::post('/analyze', [UIPullApiController::class, 'analyze'])->middleware('throttle:20,1');
});
