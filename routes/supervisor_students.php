<?php

use App\Http\Controllers\Api\SupervisorStudentDetailApiController;
use App\Http\Controllers\Api\SupervisorStudentNotesApiController;
use Illuminate\Support\Facades\Route;

/**
 * المشرف — صفحة تفاصيل الطالب + الملاحظات الخاصة (الدفعة 3). بيتحمّل من آخر routes/api.php
 * (فبيورث prefix /api): require __DIR__ . '/supervisor_students.php';
 *
 * {id} = students.id (نفس id قايمة GET /api/v1/supervisor/students اللي في api.php).
 * مفيش تضارب مع Route::get('/') بتاع القايمة — هنا كله /{id} رقمي.
 * فحص الدور/النطاق/الصلاحيات كله جوّه الكنترولرز (ResolvesSupervisorStudent):
 * role=supervisor → مشرف نشط → الطالب في النطاق (404) → view_students (403) → view_student_details للملاحظات (403).
 */
Route::prefix('v1/supervisor/students')->middleware(['uip.auth'])->group(function () {
    Route::get('/{id}', [SupervisorStudentDetailApiController::class, 'show'])
        ->middleware('throttle:120,1')->where('id', '[0-9]+');

    Route::get('/{id}/notes', [SupervisorStudentNotesApiController::class, 'index'])
        ->middleware('throttle:120,1')->where('id', '[0-9]+');
    Route::post('/{id}/notes', [SupervisorStudentNotesApiController::class, 'store'])
        ->middleware('throttle:30,1')->where('id', '[0-9]+');
    Route::patch('/{id}/notes/{noteId}', [SupervisorStudentNotesApiController::class, 'update'])
        ->middleware('throttle:30,1')->where(['id' => '[0-9]+', 'noteId' => '[0-9]+']);
    Route::post('/{id}/notes/{noteId}/pin', [SupervisorStudentNotesApiController::class, 'pin'])
        ->middleware('throttle:30,1')->where(['id' => '[0-9]+', 'noteId' => '[0-9]+']);
    Route::post('/{id}/notes/{noteId}/unpin', [SupervisorStudentNotesApiController::class, 'unpin'])
        ->middleware('throttle:30,1')->where(['id' => '[0-9]+', 'noteId' => '[0-9]+']);
    Route::delete('/{id}/notes/{noteId}', [SupervisorStudentNotesApiController::class, 'destroy'])
        ->middleware('throttle:30,1')->where(['id' => '[0-9]+', 'noteId' => '[0-9]+']);
});
