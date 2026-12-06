<?php

use App\Http\Controllers\Api\CommsApiController;
use App\Http\Controllers\Api\CommsMonitoringApiController;
use App\Http\Controllers\Api\CommsPreferencesApiController;
use App\Http\Controllers\Api\CommsTemplatesApiController;
use App\Http\Controllers\Api\CommsTenantApiController;
use App\Http\Controllers\Api\CommsWebhookController;
use App\Http\Controllers\Api\PhoneVerificationApiController;
use Illuminate\Support\Facades\Route;

/** UIPE Communication Gateway — إدارة المزوّد/السجل (أدمن المنصة + الجامعة). بيتحمّل من آخر routes/api.php (فبيورث prefix /api). */
Route::prefix('v1/comms')->middleware(['uip.auth'])->group(function () {
    Route::get('/catalog', [CommsApiController::class, 'catalog'])->middleware('throttle:60,1');
    Route::get('/config', [CommsApiController::class, 'show'])->middleware('throttle:60,1');
    Route::put('/config', [CommsApiController::class, 'save'])->middleware('throttle:20,1');
    Route::delete('/config', [CommsApiController::class, 'destroy'])->middleware('throttle:20,1');
    Route::post('/test', [CommsApiController::class, 'test'])->middleware('throttle:5,1');
    Route::get('/messages', [CommsApiController::class, 'messages'])->middleware('throttle:60,1');
    Route::get('/modes', [CommsApiController::class, 'modes'])->middleware('throttle:60,1');
    Route::put('/modes', [CommsApiController::class, 'saveModes'])->middleware('throttle:20,1');

    // البند 4 — القوالب (عربي/إنجليزي لكل حدث): أدمن = العام (أو جامعة بـ ?university_id=)، جامعة = قوالبها.
    Route::get('/templates/catalog', [CommsTemplatesApiController::class, 'catalog'])->middleware('throttle:60,1');
    Route::post('/templates/preview', [CommsTemplatesApiController::class, 'preview'])->middleware('throttle:60,1');
    Route::get('/templates', [CommsTemplatesApiController::class, 'index'])->middleware('throttle:60,1');
    Route::put('/templates/{event}/{locale}', [CommsTemplatesApiController::class, 'save'])->middleware('throttle:30,1')->where('locale', 'ar|en');
    Route::delete('/templates/{event}/{locale}', [CommsTemplatesApiController::class, 'destroy'])->middleware('throttle:30,1')->where('locale', 'ar|en');

    // البند 4 — إعدادات كل جامعة (الاسم التجاري، Sender ID، اللغة، الأوضاع، الدول/الحدود/الإيقاف للأدمن) + الحصص والأرصدة.
    Route::get('/tenants', [CommsTenantApiController::class, 'overview'])->middleware('throttle:60,1');
    Route::get('/tenant', [CommsTenantApiController::class, 'show'])->middleware('throttle:60,1');
    Route::put('/tenant', [CommsTenantApiController::class, 'update'])->middleware('throttle:30,1');
    Route::get('/tenant/quota', [CommsTenantApiController::class, 'quota'])->middleware('throttle:60,1');
    Route::put('/tenant/quota', [CommsTenantApiController::class, 'saveQuota'])->middleware('throttle:30,1');
    Route::post('/tenant/credits', [CommsTenantApiController::class, 'credits'])->middleware('throttle:30,1');
    Route::get('/tenant/ledger', [CommsTenantApiController::class, 'ledger'])->middleware('throttle:60,1');

    // البند 5 — المراقبة والحماية: ملخص واستهلاك (أدمن/جامعة) · أحداث، قواطع، أرقام غلط، أسعار، بادئات، روابط DLR (أدمن).
    Route::get('/monitoring/overview', [CommsMonitoringApiController::class, 'overview'])->middleware('throttle:60,1');
    Route::get('/usage', [CommsMonitoringApiController::class, 'usage'])->middleware('throttle:30,1');
    Route::get('/events', [CommsMonitoringApiController::class, 'events'])->middleware('throttle:60,1');
    Route::get('/circuits', [CommsMonitoringApiController::class, 'circuits'])->middleware('throttle:60,1');
    Route::post('/circuits', [CommsMonitoringApiController::class, 'openCircuit'])->middleware('throttle:20,1');
    Route::delete('/circuits/{scope}', [CommsMonitoringApiController::class, 'closeCircuit'])->middleware('throttle:20,1')->where('scope', 'g|u:\d{1,10}');
    Route::get('/bad-numbers', [CommsMonitoringApiController::class, 'badNumbers'])->middleware('throttle:60,1');
    Route::post('/bad-numbers', [CommsMonitoringApiController::class, 'addBadNumber'])->middleware('throttle:30,1');
    Route::delete('/bad-numbers/{id}', [CommsMonitoringApiController::class, 'removeBadNumber'])->middleware('throttle:30,1')->whereNumber('id');
    Route::get('/rates', [CommsMonitoringApiController::class, 'rates'])->middleware('throttle:60,1');
    Route::put('/rates', [CommsMonitoringApiController::class, 'saveRate'])->middleware('throttle:30,1');
    Route::delete('/rates/{id}', [CommsMonitoringApiController::class, 'removeRate'])->middleware('throttle:30,1')->whereNumber('id');
    Route::get('/prefixes', [CommsMonitoringApiController::class, 'prefixes'])->middleware('throttle:60,1');
    Route::put('/prefixes', [CommsMonitoringApiController::class, 'savePrefixes'])->middleware('throttle:20,1');
    Route::get('/dlr-info', [CommsMonitoringApiController::class, 'dlrInfo'])->middleware('throttle:60,1');
});

/**
 * البند 5 — استقبال تقارير التسليم (DLR) من المزوّد. من غير تسجيل دخول: الرابط موقّع بـ HMAC (والتوقيع بيتفحص جوه الكنترولر).
 * GET و POST عشان Vonage بيبعت GET أحيانًا.
 */
Route::match(['get', 'post'], 'v1/comms/dlr/{driver}/{scope}/{sig}', [CommsWebhookController::class, 'receive'])
    ->middleware('throttle:600,1')
    ->where(['driver' => '[a-z]{2,12}', 'scope' => 'g|u\d{1,10}', 'sig' => '[0-9a-f]{32}']);

/** UIPE Communication Gateway — البند 2: توثيق رقم الموبايل (أي دور). */
Route::prefix('v1/account/phone')->middleware(['uip.auth'])->group(function () {
    Route::get('/status', [PhoneVerificationApiController::class, 'status'])->middleware('throttle:60,1');
    Route::post('/start', [PhoneVerificationApiController::class, 'start'])->middleware('throttle:5,1');
    Route::post('/confirm', [PhoneVerificationApiController::class, 'confirm'])->middleware('throttle:10,1');
    Route::delete('/', [PhoneVerificationApiController::class, 'destroy'])->middleware('throttle:10,1');
});

/** UIPE Communication Gateway — البند 3: تفضيلات الـ SMS للمستخدم (فئات، أولوية، ساعات هدوء) — أي دور. */
Route::prefix('v1/account/comms-preferences')->middleware(['uip.auth'])->group(function () {
    Route::get('/', [CommsPreferencesApiController::class, 'show'])->middleware('throttle:60,1');
    Route::put('/', [CommsPreferencesApiController::class, 'update'])->middleware('throttle:30,1');
});
