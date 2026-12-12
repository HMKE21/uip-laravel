<?php

use App\Http\Controllers\Api\SupervisorReportsApiController;
use Illuminate\Support\Facades\Route;

/**
 * المشرف — التقارير والتصدير (الدفعة 5). بيتحمّل من آخر routes/api.php (فبيورث prefix /api):
 * require __DIR__ . '/supervisor_reports.php';
 *
 * الدوشبورد نفسها (GET /api/v1/supervisor/dashboard) لسه في api.php زي ما هي — اتغيّر الكنترولر بس.
 * مفيش تضارب مع prefix('supervisor/projects') ولا ('supervisor/students') — 'supervisor/reports' أول ظهور.
 * فحص الدور/المشرف النشط/الصلاحية (view_reports للمعاينة، export_data للتصدير) كله جوّه الكنترولر،
 * والنطاق والصلاحية على كل مشروع/طالب بالذات جوّه SupervisorReportService.
 */
Route::prefix('v1/supervisor/reports')->middleware(['uip.auth'])->group(function () {
    // الكتالوج: الداتاسيتس + الصيغ + can.preview / can.export
    Route::get('/', [SupervisorReportsApiController::class, 'catalog']);
    // معاينة JSON: overview|projects|students|milestones|meetings|decisions|grades|scopes
    Route::get('/{dataset}', [SupervisorReportsApiController::class, 'preview'])
        ->where('dataset', '[a-z_]+');
    // تنزيل ملف (pdf/docx/xlsx/csv/json/html/md/txt/xml) — dataset=all للتصدير المجمّع
    Route::get('/{dataset}/export', [SupervisorReportsApiController::class, 'export'])
        ->where('dataset', '[a-z_]+');
});
