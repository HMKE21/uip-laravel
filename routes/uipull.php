<?php

use App\Http\Controllers\Api\AdminUIPullControlApiController;
use App\Http\Controllers\Api\AdminUIPullLoginsApiController;
use App\Http\Controllers\Api\UIPullAccountsApiController;
use App\Http\Controllers\Api\UIPullApiController;
use Illuminate\Support\Facades\Route;

/**
 * UIPull — تحميل فيديو/صوت/صورة من لينك إلى "جهازي". بيتحمّل من آخر routes/api.php (فبيورث prefix /api).
 * نفس حماية My PC: uip.auth + فحص DriveAdminSettings::denial جوّه الكنترولر، وبعده UIPullAdminSettings::denial (بند 7).
 */
Route::prefix('uipull')->middleware(['uip.auth'])->group(function () {
    Route::get('/config', [UIPullApiController::class, 'config'])->middleware('throttle:60,1');
    Route::post('/analyze', [UIPullApiController::class, 'analyze'])->middleware('throttle:20,1');

    // بند 3 + 4: التحميل في الخلفية والسجل
    Route::get('/jobs', [UIPullApiController::class, 'jobs'])->middleware('throttle:120,1');
    Route::post('/jobs', [UIPullApiController::class, 'store'])->middleware('throttle:15,1');
    // تحميل جماعي (قايمة تشغيل / عدة روابط): طلب واحد بيسجّل كل العناصر، فحدّه أقل بكتير من عدد العناصر.
    Route::post('/jobs/batch', [UIPullApiController::class, 'batch'])->middleware('throttle:6,1');
    Route::delete('/jobs', [UIPullApiController::class, 'clear'])->middleware('throttle:20,1');
    Route::get('/jobs/{id}', [UIPullApiController::class, 'show'])->whereNumber('id')->middleware('throttle:240,1');
    Route::post('/jobs/{id}/cancel', [UIPullApiController::class, 'cancel'])->whereNumber('id')->middleware('throttle:30,1');
    Route::post('/jobs/{id}/retry', [UIPullApiController::class, 'retry'])->whereNumber('id')->middleware('throttle:15,1');
    Route::delete('/jobs/{id}', [UIPullApiController::class, 'destroy'])->whereNumber('id')->middleware('throttle:60,1');

    // الحسابات المربوطة: المستخدم بيسجّل دخول بحسابه على المنصة جوه تطبيق الأندرويد وتحميلاته هو بس بتشتغل بيه (cookies مشفّرة، مبترجعش أبدًا)
    Route::get('/accounts', [UIPullAccountsApiController::class, 'index'])->middleware('throttle:60,1');
    Route::post('/accounts/{platform}', [UIPullAccountsApiController::class, 'store'])->where('platform', '[a-z]+')->middleware('throttle:10,1');
    Route::delete('/accounts/{platform}', [UIPullAccountsApiController::class, 'destroy'])->where('platform', '[a-z]+')->middleware('throttle:20,1');
});

// بند 7 — Admin → UIPull Control (إعدادات + حصص + منع + سجل). كل تغيير بيتسجّل في audit logs (admin.uipull.*).
Route::prefix('v1/admin/uipull/control')->middleware(['uip.auth', 'uip.admin'])->group(function () {
    $c = AdminUIPullControlApiController::class;
    Route::get('overview', [$c, 'overview'])->middleware('throttle:60,1');
    Route::get('settings', [$c, 'settings']);
    Route::put('settings', [$c, 'updateSettings'])->middleware('throttle:60,1');
    Route::delete('settings', [$c, 'resetSettings'])->middleware('throttle:10,1');

    Route::get('users', [$c, 'users'])->middleware('throttle:60,1');
    Route::prefix('users/{id}')->where(['id' => '[0-9]+'])->group(function () use ($c) {
        Route::get('/', [$c, 'user']);
        Route::put('limits', [$c, 'setLimits'])->middleware('throttle:60,1');
        Route::delete('limits', [$c, 'resetLimits'])->middleware('throttle:60,1');
    });

    Route::get('jobs', [$c, 'jobs'])->middleware('throttle:60,1');

    // تسجيل دخول حقيقي للمواقع اللي بتطلبه (cookies / حساب). الأسرار مشفّرة ومبترجعش في أي response.
    $l = AdminUIPullLoginsApiController::class;
    Route::get('logins', [$l, 'index'])->middleware('throttle:60,1');
    Route::post('logins', [$l, 'store'])->middleware('throttle:30,1');
    Route::prefix('logins/{id}')->where(['id' => '[0-9]+'])->group(function () use ($l) {
        Route::put('/', [$l, 'update'])->middleware('throttle:30,1');
        Route::delete('/', [$l, 'destroy'])->middleware('throttle:30,1');
        Route::post('test', [$l, 'test'])->middleware('throttle:10,1');
    });
});
