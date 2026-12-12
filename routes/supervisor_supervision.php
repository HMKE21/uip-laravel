<?php

use App\Http\Controllers\Api\ProjectSupervisionTeamApiController;
use App\Http\Controllers\Api\SupervisorProjectSupervisionApiController;
use App\Http\Controllers\Api\SupervisorSupervisionApiController;
use App\Http\Controllers\Api\UniversitySupervisionApiController;
use Illuminate\Support\Facades\Route;

/**
 * إدارة الإشراف — مشرف مشارك + نقل الطلاب والمشاريع + الحد الأقصى للمشاريع (الدفعة 6).
 * بيتحمّل من آخر routes/supervisor_projects.php: require __DIR__ . '/supervisor_supervision.php';
 *
 * فحص الدور/النطاق/الصلاحيات (manage_supervision) جوّه الكنترولرز؛ القواعد في SupervisionTeamService /
 * SupervisionTransferService / SupervisionCapacityService.
 */

// -- المشرف: فريق الإشراف على مشروع بعينه ({id} = uuid المشروع)
Route::prefix('v1/supervisor/projects')->middleware(['uip.auth'])->group(function () {
    $uuid = ['id' => '[0-9a-fA-F-]{36}'];
    $aid  = $uuid + ['aid' => '[0-9]+'];

    Route::get('/{id}/supervision', [SupervisorProjectSupervisionApiController::class, 'show'])
        ->middleware('throttle:120,1')->where($uuid);
    Route::post('/{id}/supervision/co', [SupervisorProjectSupervisionApiController::class, 'addCo'])
        ->middleware('throttle:30,1')->where($uuid);
    Route::patch('/{id}/supervision/co/{aid}', [SupervisorProjectSupervisionApiController::class, 'updateCo'])
        ->middleware('throttle:30,1')->where($aid);
    Route::delete('/{id}/supervision/co/{aid}', [SupervisorProjectSupervisionApiController::class, 'removeCo'])
        ->middleware('throttle:30,1')->where($aid);
    Route::post('/{id}/supervision/leave', [SupervisorProjectSupervisionApiController::class, 'leave'])
        ->middleware('throttle:30,1')->where($uuid);
    Route::post('/{id}/supervision/transfer', [SupervisorProjectSupervisionApiController::class, 'requestTransfer'])
        ->middleware('throttle:20,1')->where($uuid);
});

// -- المشرف: حدّي + مشاريعي المشاركة + طلبات النقل
Route::prefix('v1/supervisor/supervision')->middleware(['uip.auth'])->group(function () {
    Route::get('/', [SupervisorSupervisionApiController::class, 'overview'])
        ->middleware('throttle:120,1');
    Route::get('/candidates', [SupervisorSupervisionApiController::class, 'candidates'])
        ->middleware('throttle:60,1');
    Route::get('/transfers', [SupervisorSupervisionApiController::class, 'listTransfers'])
        ->middleware('throttle:120,1');
    Route::post('/transfers', [SupervisorSupervisionApiController::class, 'requestStudentTransfer'])
        ->middleware('throttle:20,1');
    Route::post('/transfers/{id}/cancel', [SupervisorSupervisionApiController::class, 'cancel'])
        ->middleware('throttle:30,1')->where('id', '[0-9]+');
});

// -- الجامعة: السعة والحدود + فريق المشروع + النقل
Route::prefix('v1/university/supervision')->middleware(['uip.auth'])->group(function () {
    $uuid = ['uuid' => '[0-9a-fA-F-]{36}'];
    $aid  = $uuid + ['aid' => '[0-9]+'];

    Route::get('/overview', [UniversitySupervisionApiController::class, 'overview'])
        ->middleware('throttle:60,1');
    Route::patch('/supervisors/{id}/max-projects', [UniversitySupervisionApiController::class, 'setMaxProjects'])
        ->middleware('throttle:30,1')->where('id', '[0-9]+');

    Route::get('/projects/{uuid}', [UniversitySupervisionApiController::class, 'projectTeam'])
        ->middleware('throttle:120,1')->where($uuid);
    Route::post('/projects/{uuid}/co', [UniversitySupervisionApiController::class, 'addCo'])
        ->middleware('throttle:30,1')->where($uuid);
    Route::patch('/projects/{uuid}/co/{aid}', [UniversitySupervisionApiController::class, 'updateCo'])
        ->middleware('throttle:30,1')->where($aid);
    Route::delete('/projects/{uuid}/co/{aid}', [UniversitySupervisionApiController::class, 'removeCo'])
        ->middleware('throttle:30,1')->where($aid);

    Route::get('/transfers', [UniversitySupervisionApiController::class, 'listTransfers'])
        ->middleware('throttle:120,1');
    Route::post('/transfers', [UniversitySupervisionApiController::class, 'execute'])
        ->middleware('throttle:20,1');
    Route::post('/transfers/{id}/approve', [UniversitySupervisionApiController::class, 'approve'])
        ->middleware('throttle:30,1')->where('id', '[0-9]+');
    Route::post('/transfers/{id}/reject', [UniversitySupervisionApiController::class, 'reject'])
        ->middleware('throttle:30,1')->where('id', '[0-9]+');
});

// -- الفريق (مالك/عضو مقبول): مين المشرفين على المشروع
Route::prefix('v1/projects')->middleware(['uip.auth'])->group(function () {
    Route::get('/{id}/supervision-team', [ProjectSupervisionTeamApiController::class, 'show'])
        ->middleware('throttle:120,1')->where(['id' => '[0-9a-fA-F-]{36}']);
});
