<?php

use App\Http\Controllers\Api\DeenQuranController;
use Illuminate\Support\Facades\Route;

/**
 * قسم الدين — F1. بيتحمّل من routes/api.php (فبيورث prefix /api). كله قراءة من ملفات ثابتة (صفر استعلام داتا بيز في المحتوى).
 * المسارات تحت v1/deen → مربوطة بميزة 'deen' في config/tenant_features.php.
 */
Route::prefix('v1/deen')->middleware(['uip.auth', 'uip.can:deen.use'])->group(function () {
    Route::get('/meta', [DeenQuranController::class, 'meta'])->middleware('throttle:120,1');

    Route::prefix('quran')->group(function () {
        Route::get('/index', [DeenQuranController::class, 'index'])->middleware('throttle:240,1');
        Route::get('/surah/{n}', [DeenQuranController::class, 'surah'])->whereNumber('n')->middleware('throttle:300,1');
        Route::get('/page/{p}', [DeenQuranController::class, 'page'])->whereNumber('p')->middleware('throttle:300,1');
        Route::get('/search', [DeenQuranController::class, 'search'])->middleware('throttle:60,1');
        Route::get('/catalog', [DeenQuranController::class, 'catalog'])->middleware('throttle:120,1');
        Route::get('/translation/{code}/{n}', [DeenQuranController::class, 'translation'])
            ->where(['code' => '[A-Za-z0-9._-]{2,40}', 'n' => '[0-9]{1,3}'])->middleware('throttle:300,1');
        Route::get('/tafsir/{slug}/{n}', [DeenQuranController::class, 'tafsir'])
            ->where(['slug' => '[A-Za-z0-9._-]{2,40}', 'n' => '[0-9]{1,3}'])->middleware('throttle:300,1');
        Route::get('/bundle', [DeenQuranController::class, 'bundle'])->middleware('throttle:20,1');
    });
});
