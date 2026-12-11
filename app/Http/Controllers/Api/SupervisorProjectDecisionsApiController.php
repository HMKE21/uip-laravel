<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesSupervisorProject;
use App\Http\Controllers\Controller;
use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use App\Services\ProjectDecisionLogService;
use Illuminate\Http\Request;

/**
 * GET /api/v1/supervisor/projects/{id}/decisions — سجل قرارات المشروع (الدفعة 2).
 * {id} هو uuid المشروع.
 *
 * قراءة بس، متاحة لأي مشرف نشط في النطاق (من غير صلاحية خاصة — نفس منطق عرض
 * الدرجة/التفاصيل). فلاتر اختيارية:
 *   ?types=approval,grade,change_request   (أنواع الأحداث)
 *   ?round=2                               (دورة تقديم معيّنة — بيشمل قرارات الاعتماد بس)
 * المصادر والترتيب في ProjectDecisionLogService.
 */
class SupervisorProjectDecisionsApiController extends Controller
{
    use ResolvesSupervisorProject;

    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments,
        private ProjectDecisionLogService $log
    ) {
    }

    public function index(Request $request, string $id)
    {
        [$err, , , $project] = $this->requireScopedProject($request, $id);
        if ($err) {
            return $err;
        }

        $types = array_values(array_filter(array_map('trim', explode(',', (string) $request->query('types', '')))));
        $round = $request->query('round');

        $result = $this->log->forProject((int) $project->id, true, [
            'types' => $types ?: null,
            'round' => ($round !== null && $round !== '' && is_numeric($round)) ? (int) $round : null,
        ]);

        return $this->apiSuccess([
            'items'         => $result['items'],
            'counts'        => $result['counts'],
            'current_round' => (int) ($project->review_round ?? 0),
        ], 'Decision log retrieved successfully.');
    }
}
