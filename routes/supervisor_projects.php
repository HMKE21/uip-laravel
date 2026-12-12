<?php

use App\Http\Controllers\Api\ProjectSupervisorFeedbackApiController;
use App\Http\Controllers\Api\SupervisorProjectCommentsApiController;
use App\Http\Controllers\Api\SupervisorProjectDecisionsApiController;
use App\Http\Controllers\Api\SupervisorProjectDetailApiController;
use Illuminate\Support\Facades\Route;

/**
 * المشرف — صفحة تفاصيل المشروع + التعليقات + سجل القرارات (الدفعة 2).
 * بيتحمّل من آخر routes/api.php (فبيورث prefix /api): require __DIR__ . '/supervisor_projects.php';
 *
 * {id} = uuid المشروع. الروتس دي إضافة جنب approve/reject/request-changes/grade الموجودة
 * في api.php تحت prefix('supervisor/projects') — مفيش تضارب (GET /{id} مقابل GET /).
 * فحص الدور/النطاق/الصلاحيات جوّه الكنترولرز (ResolvesSupervisorProject).
 */
Route::prefix('v1/supervisor/projects')->middleware(['uip.auth'])->group(function () {
    $uuid = ['id' => '[0-9a-fA-F-]{36}'];

    Route::get('/{id}', [SupervisorProjectDetailApiController::class, 'show'])
        ->middleware('throttle:120,1')->where($uuid);

    Route::get('/{id}/decisions', [SupervisorProjectDecisionsApiController::class, 'index'])
        ->middleware('throttle:120,1')->where($uuid);

    Route::get('/{id}/comments', [SupervisorProjectCommentsApiController::class, 'index'])
        ->middleware('throttle:120,1')->where($uuid);
    Route::post('/{id}/comments', [SupervisorProjectCommentsApiController::class, 'store'])
        ->middleware('throttle:30,1')->where($uuid);
    Route::patch('/{id}/comments/{commentId}', [SupervisorProjectCommentsApiController::class, 'update'])
        ->middleware('throttle:30,1')->where($uuid + ['commentId' => '[0-9]+']);
    Route::delete('/{id}/comments/{commentId}', [SupervisorProjectCommentsApiController::class, 'destroy'])
        ->middleware('throttle:30,1')->where($uuid + ['commentId' => '[0-9]+']);
    Route::post('/{id}/comments/{commentId}/resolve', [SupervisorProjectCommentsApiController::class, 'resolve'])
        ->middleware('throttle:30,1')->where($uuid + ['commentId' => '[0-9]+']);
    Route::post('/{id}/comments/{commentId}/reopen', [SupervisorProjectCommentsApiController::class, 'reopen'])
        ->middleware('throttle:30,1')->where($uuid + ['commentId' => '[0-9]+']);
});

// جهة الفريق (مالك/عضو مقبول) من قناة تعليقات المشرف — /api/v1/projects/{id}/supervisor-feedback*
Route::prefix('v1/projects')->middleware(['uip.auth'])->group(function () {
    $uuid = ['id' => '[0-9a-fA-F-]{36}'];

    Route::get('/{id}/supervisor-feedback', [ProjectSupervisorFeedbackApiController::class, 'index'])
        ->middleware('throttle:120,1')->where($uuid);
    Route::post('/{id}/supervisor-feedback', [ProjectSupervisorFeedbackApiController::class, 'store'])
        ->middleware('throttle:30,1')->where($uuid);
    Route::patch('/{id}/supervisor-feedback/{commentId}', [ProjectSupervisorFeedbackApiController::class, 'update'])
        ->middleware('throttle:30,1')->where($uuid + ['commentId' => '[0-9]+']);
    Route::delete('/{id}/supervisor-feedback/{commentId}', [ProjectSupervisorFeedbackApiController::class, 'destroy'])
        ->middleware('throttle:30,1')->where($uuid + ['commentId' => '[0-9]+']);
    Route::post('/{id}/supervisor-feedback/{commentId}/resolve', [ProjectSupervisorFeedbackApiController::class, 'resolve'])
        ->middleware('throttle:30,1')->where($uuid + ['commentId' => '[0-9]+']);
    Route::post('/{id}/supervisor-feedback/{commentId}/reopen', [ProjectSupervisorFeedbackApiController::class, 'reopen'])
        ->middleware('throttle:30,1')->where($uuid + ['commentId' => '[0-9]+']);
});

// الدفعة 4 — مراحل المشروع + اجتماعات الإشراف.
require __DIR__ . '/supervisor_milestones_meetings.php';

// الدفعة 6 — مشرف مشارك + نقل الطلاب والمشاريع + الحد الأقصى للمشاريع.
require __DIR__ . '/supervisor_supervision.php';
