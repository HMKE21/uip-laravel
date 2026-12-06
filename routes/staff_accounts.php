<?php

use App\Http\Controllers\Api\StaffAccountApiController;
use Illuminate\Support\Facades\Route;

/**
 * حسابات الموظفين (المرحلة A). بيتحمّل من آخر routes/api.php (فبيورث prefix /api).
 *
 * إدارة الحسابات: admin / security_admin / university / faculty بيعدّوا من uip.staff زي ما هم، وجوّه الكنترولر بيتحدد نطاق كل واحد.
 * الموظف المفوَّض (role=employee) محتاج staff.view للقراءة و staff.manage للكتابة.
 * حساب الموظف نفسه (/staff/me): بيشتغل حتى قبل ما يغيّر الباسورد المؤقت (@pending_ok) — ده الوحيد المسموح له وقتها.
 */
Route::prefix('v1/staff-accounts')->middleware(['uip.auth'])->group(function () {
    Route::get('/catalog', [StaffAccountApiController::class, 'catalog'])->middleware(['uip.staff:staff.view', 'throttle:60,1']);
    Route::get('/scope-options', [StaffAccountApiController::class, 'scopeOptions'])->middleware(['uip.staff:staff.view', 'throttle:60,1']);
    Route::get('/jobs', [StaffAccountApiController::class, 'jobs'])->middleware(['uip.staff:staff.view', 'throttle:60,1']);
    Route::post('/jobs', [StaffAccountApiController::class, 'jobStore'])->middleware(['uip.staff:staff.manage', 'throttle:20,1']);
    Route::patch('/jobs/{id}', [StaffAccountApiController::class, 'jobUpdate'])->middleware(['uip.staff:staff.manage', 'throttle:30,1'])->where('id', '[0-9]+');
    Route::delete('/jobs/{id}', [StaffAccountApiController::class, 'jobDestroy'])->middleware(['uip.staff:staff.manage', 'throttle:20,1'])->where('id', '[0-9]+');

    Route::post('/import', [StaffAccountApiController::class, 'import'])->middleware(['uip.staff:staff.manage', 'throttle:10,1']);
    Route::get('/', [StaffAccountApiController::class, 'index'])->middleware(['uip.staff:staff.view', 'throttle:90,1']);
    Route::post('/', [StaffAccountApiController::class, 'store'])->middleware(['uip.staff:staff.manage', 'throttle:30,1']);
    Route::get('/{id}', [StaffAccountApiController::class, 'show'])->middleware(['uip.staff:staff.view', 'throttle:90,1'])->where('id', '[0-9]+');
    Route::patch('/{id}', [StaffAccountApiController::class, 'update'])->middleware(['uip.staff:staff.manage', 'throttle:30,1'])->where('id', '[0-9]+');
    Route::post('/{id}/status', [StaffAccountApiController::class, 'status'])->middleware(['uip.staff:staff.manage', 'throttle:30,1'])->where('id', '[0-9]+');
    Route::post('/{id}/reset-password', [StaffAccountApiController::class, 'resetPassword'])->middleware(['uip.staff:staff.manage', 'throttle:20,1'])->where('id', '[0-9]+');
});

Route::prefix('v1/staff')->middleware(['uip.auth', 'uip.staff:@pending_ok'])->group(function () {
    Route::get('/me', [StaffAccountApiController::class, 'me'])->middleware('throttle:120,1');
    Route::post('/me/password', [StaffAccountApiController::class, 'changePassword'])->middleware('throttle:10,1');
});
