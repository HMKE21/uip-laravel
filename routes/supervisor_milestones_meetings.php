<?php

use App\Http\Controllers\Api\ProjectSupervisionApiController;
use App\Http\Controllers\Api\SupervisorProjectMeetingsApiController;
use App\Http\Controllers\Api\SupervisorProjectMilestonesApiController;
use Illuminate\Support\Facades\Route;

/**
 * المشرف — مراحل المشروع ومواعيده + اجتماعات الإشراف (الدفعة 4).
 * بيتحمّل من آخر routes/supervisor_projects.php: require __DIR__ . '/supervisor_milestones_meetings.php';
 *
 * {id} = uuid المشروع. فحص الدور/النطاق + صلاحيتي manage_milestones / manage_meetings جوّه الكنترولرز.
 * 'reorder' بيتسجّل قبل '/{mid}' عشان مفيش تضارب (والـ mid مقيّد بأرقام برضه).
 */
Route::prefix('v1/supervisor/projects')->middleware(['uip.auth'])->group(function () {
    $uuid = ['id' => '[0-9a-fA-F-]{36}'];
    $mid  = $uuid + ['mid' => '[0-9]+'];

    // -- المراحل
    Route::get('/{id}/milestones', [SupervisorProjectMilestonesApiController::class, 'index'])
        ->middleware('throttle:120,1')->where($uuid);
    Route::post('/{id}/milestones', [SupervisorProjectMilestonesApiController::class, 'store'])
        ->middleware('throttle:30,1')->where($uuid);
    Route::post('/{id}/milestones/reorder', [SupervisorProjectMilestonesApiController::class, 'reorder'])
        ->middleware('throttle:30,1')->where($uuid);
    Route::patch('/{id}/milestones/{mid}', [SupervisorProjectMilestonesApiController::class, 'update'])
        ->middleware('throttle:30,1')->where($mid);
    Route::delete('/{id}/milestones/{mid}', [SupervisorProjectMilestonesApiController::class, 'destroy'])
        ->middleware('throttle:30,1')->where($mid);
    Route::post('/{id}/milestones/{mid}/approve', [SupervisorProjectMilestonesApiController::class, 'approve'])
        ->middleware('throttle:30,1')->where($mid);
    Route::post('/{id}/milestones/{mid}/rework', [SupervisorProjectMilestonesApiController::class, 'rework'])
        ->middleware('throttle:30,1')->where($mid);
    Route::post('/{id}/milestones/{mid}/reopen', [SupervisorProjectMilestonesApiController::class, 'reopen'])
        ->middleware('throttle:30,1')->where($mid);

    // -- اجتماعات الإشراف
    Route::get('/{id}/meetings', [SupervisorProjectMeetingsApiController::class, 'index'])
        ->middleware('throttle:120,1')->where($uuid);
    Route::post('/{id}/meetings', [SupervisorProjectMeetingsApiController::class, 'store'])
        ->middleware('throttle:30,1')->where($uuid);
    Route::patch('/{id}/meetings/{mid}', [SupervisorProjectMeetingsApiController::class, 'update'])
        ->middleware('throttle:30,1')->where($mid);
    Route::delete('/{id}/meetings/{mid}', [SupervisorProjectMeetingsApiController::class, 'destroy'])
        ->middleware('throttle:30,1')->where($mid);
    Route::post('/{id}/meetings/{mid}/cancel', [SupervisorProjectMeetingsApiController::class, 'cancel'])
        ->middleware('throttle:30,1')->where($mid);
    Route::post('/{id}/meetings/{mid}/complete', [SupervisorProjectMeetingsApiController::class, 'complete'])
        ->middleware('throttle:30,1')->where($mid);
    Route::patch('/{id}/meetings/{mid}/minutes', [SupervisorProjectMeetingsApiController::class, 'minutes'])
        ->middleware('throttle:30,1')->where($mid);
});

// جهة الفريق (مالك/عضو مقبول) — /api/v1/projects/{id}/milestones* و /meetings*
Route::prefix('v1/projects')->middleware(['uip.auth'])->group(function () {
    $uuid = ['id' => '[0-9a-fA-F-]{36}'];
    $mid  = $uuid + ['mid' => '[0-9]+'];

    Route::get('/{id}/milestones', [ProjectSupervisionApiController::class, 'milestones'])
        ->middleware('throttle:120,1')->where($uuid);
    Route::post('/{id}/milestones/{mid}/submit', [ProjectSupervisionApiController::class, 'submit'])
        ->middleware('throttle:30,1')->where($mid);
    Route::get('/{id}/meetings', [ProjectSupervisionApiController::class, 'meetings'])
        ->middleware('throttle:120,1')->where($uuid);
    Route::post('/{id}/meetings/{mid}/rsvp', [ProjectSupervisionApiController::class, 'rsvp'])
        ->middleware('throttle:30,1')->where($mid);
});
