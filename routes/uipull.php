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

    // بند 3 + 4: التحميل في الخلفية والسجل
    Route::get('/jobs', [UIPullApiController::class, 'jobs'])->middleware('throttle:120,1');
    Route::post('/jobs', [UIPullApiController::class, 'store'])->middleware('throttle:15,1');
    Route::delete('/jobs', [UIPullApiController::class, 'clear'])->middleware('throttle:20,1');
    Route::get('/jobs/{id}', [UIPullApiController::class, 'show'])->whereNumber('id')->middleware('throttle:240,1');
    Route::post('/jobs/{id}/cancel', [UIPullApiController::class, 'cancel'])->whereNumber('id')->middleware('throttle:30,1');
    Route::post('/jobs/{id}/retry', [UIPullApiController::class, 'retry'])->whereNumber('id')->middleware('throttle:15,1');
    Route::delete('/jobs/{id}', [UIPullApiController::class, 'destroy'])->whereNumber('id')->middleware('throttle:60,1');
});
