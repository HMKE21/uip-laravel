<?php

use App\Http\Controllers\Api\StaffAccessRequestApiController;
use App\Http\Controllers\Api\StaffAccountApiController;
use App\Http\Controllers\Api\StaffGovernanceApiController;
use App\Http\Controllers\Api\StaffProfileApiController;
use App\Http\Controllers\Api\StaffServicesApiController;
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
    Route::get('/me/services', [StaffServicesApiController::class, 'myServices'])->middleware('throttle:120,1');
    // طلب صلاحية من جوّا الصفحة المقفولة + تفضيلاتي (الإعدادات).
    Route::get('/me/access-requests', [StaffAccessRequestApiController::class, 'mine'])->middleware('throttle:60,1');
    Route::post('/me/access-requests', [StaffAccessRequestApiController::class, 'create'])->middleware('throttle:10,1');
    Route::post('/me/access-requests/{id}/cancel', [StaffAccessRequestApiController::class, 'cancel'])->middleware('throttle:20,1')->where('id', '[0-9]+');
    // بروفايلي: بيانات الحساب + حقول أعدّلها بنفسي + الصورة.
    Route::get('/me/profile', [StaffProfileApiController::class, 'show'])->middleware('throttle:120,1');
    Route::put('/me/profile', [StaffProfileApiController::class, 'update'])->middleware('throttle:20,1');
    Route::post('/me/avatar', [StaffProfileApiController::class, 'uploadAvatar'])->middleware('throttle:10,1');
    Route::delete('/me/avatar', [StaffProfileApiController::class, 'removeAvatar'])->middleware('throttle:10,1');
    Route::get('/me/preferences', [StaffAccessRequestApiController::class, 'preferences'])->middleware('throttle:120,1');
    Route::put('/me/preferences', [StaffAccessRequestApiController::class, 'savePreferences'])->middleware('throttle:30,1');
});

// صندوق طلبات الصلاحية للجهة المسؤولة (جامعة/كلية/أمن/أدمن، والموظف المفوَّض بـ staff.manage).
Route::prefix('v1/staff-access-requests')->middleware(['uip.auth'])->group(function () {
    Route::get('/', [StaffAccessRequestApiController::class, 'inbox'])->middleware(['uip.staff:staff.view', 'throttle:60,1']);
    Route::post('/{id}/decision', [StaffAccessRequestApiController::class, 'decide'])->middleware(['uip.staff:staff.manage', 'throttle:30,1'])->where('id', '[0-9]+');
});

// داشبورد الموظف نفسه (المرحلة C): لازم يكون غيّر الباسورد المؤقت.
Route::get('v1/staff/me/dashboard', [StaffServicesApiController::class, 'myDashboard'])->middleware(['uip.auth', 'uip.staff', 'throttle:60,1']);

// سياسات الخدمات + داشبورد الفريق (المرحلة C). الجامعة/الكلية/الأدمن/الأمن بيعدّوا من uip.staff، والموظف المفوَّض محتاج staff.view / staff.manage.
Route::prefix('v1/staff-services')->middleware(['uip.auth'])->group(function () {
    Route::get('/{type}/{id}', [StaffServicesApiController::class, 'show'])->middleware(['uip.staff:staff.view', 'throttle:90,1'])->where(['type' => 'university|faculty|job|account', 'id' => '[0-9]+']);
    Route::put('/{type}/{id}', [StaffServicesApiController::class, 'set'])->middleware(['uip.staff:staff.manage', 'throttle:30,1'])->where(['type' => 'university|faculty|job|account', 'id' => '[0-9]+']);
});
Route::prefix('v1/staff-dashboard')->middleware(['uip.auth'])->group(function () {
    Route::get('/team', [StaffServicesApiController::class, 'team'])->middleware(['uip.staff:staff.view', 'throttle:60,1']);
    Route::get('/accounts/{id}', [StaffServicesApiController::class, 'account'])->middleware(['uip.staff:staff.view', 'throttle:60,1'])->where('id', '[0-9]+');
});

// الرقابة والحوكمة (المرحلة D). الجامعة/الكلية/الأدمن/الأمن بيعدّوا من uip.staff، والموظف المفوَّض محتاج الصلاحية المكتوبة؛ النطاق جوه الخدمات.
Route::prefix('v1/staff-audit')->middleware(['uip.auth'])->group(function () {
    Route::get('/log', [StaffGovernanceApiController::class, 'log'])->middleware(['uip.staff:staff.audit', 'throttle:60,1']);
    Route::get('/export', [StaffGovernanceApiController::class, 'export'])->middleware(['uip.staff:staff.audit', 'throttle:10,1']);
    Route::get('/sessions', [StaffGovernanceApiController::class, 'sessions'])->middleware(['uip.staff:staff.audit', 'throttle:60,1']);
    Route::get('/integrity', [StaffGovernanceApiController::class, 'integrity'])->middleware(['uip.staff:staff.audit', 'throttle:30,1']);
    Route::post('/sessions/{id}/revoke', [StaffGovernanceApiController::class, 'revokeSession'])->middleware(['uip.staff:staff.manage', 'throttle:30,1'])->where('id', '[0-9]+');
    Route::post('/accounts/{id}/revoke-sessions', [StaffGovernanceApiController::class, 'revokeAllSessions'])->middleware(['uip.staff:staff.manage', 'throttle:20,1'])->where('id', '[0-9]+');
});

Route::prefix('v1/staff-oversight')->middleware(['uip.auth'])->group(function () {
    Route::get('/', [StaffGovernanceApiController::class, 'oversightGrants'])->middleware(['uip.staff:staff.oversight', 'throttle:60,1']);
    Route::post('/', [StaffGovernanceApiController::class, 'oversightOpen'])->middleware(['uip.staff:staff.oversight', 'throttle:10,1']);
    Route::post('/{id}/close', [StaffGovernanceApiController::class, 'oversightClose'])->middleware(['uip.staff:staff.oversight', 'throttle:30,1'])->where('id', '[0-9]+');
    Route::get('/{id}/conversations', [StaffGovernanceApiController::class, 'oversightConversations'])->middleware(['uip.staff:staff.oversight', 'throttle:60,1'])->where('id', '[0-9]+');
    Route::get('/{id}/conversations/{cid}', [StaffGovernanceApiController::class, 'oversightThread'])->middleware(['uip.staff:staff.oversight', 'throttle:120,1'])->where(['id' => '[0-9]+', 'cid' => '[0-9]+']);
});

Route::prefix('v1/staff-governance')->middleware(['uip.auth'])->group(function () {
    Route::get('/settings', [StaffGovernanceApiController::class, 'settings'])->middleware(['uip.staff:staff.view', 'throttle:60,1']);
    Route::put('/settings', [StaffGovernanceApiController::class, 'saveSettings'])->middleware(['uip.staff:staff.manage', 'throttle:20,1']);
});

Route::prefix('v1/staff-delegations')->middleware(['uip.auth'])->group(function () {
    Route::get('/{accountId}', [StaffGovernanceApiController::class, 'delegations'])->middleware(['uip.staff:staff.view', 'throttle:60,1'])->where('accountId', '[0-9]+');
    Route::post('/{accountId}', [StaffGovernanceApiController::class, 'delegate'])->middleware(['uip.staff:staff.manage', 'throttle:20,1'])->where('accountId', '[0-9]+');
    Route::delete('/{accountId}', [StaffGovernanceApiController::class, 'undelegate'])->middleware(['uip.staff:staff.manage', 'throttle:20,1'])->where('accountId', '[0-9]+');
});
