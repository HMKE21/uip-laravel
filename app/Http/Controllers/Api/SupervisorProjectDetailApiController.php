<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesSupervisorProject;
use App\Http\Controllers\Controller;
use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use App\Services\SupervisorAccessService;
use App\Services\SupervisorProjectDetailService;
use Illuminate\Http\Request;

/**
 * GET /api/v1/supervisor/projects/{id} — صفحة تفاصيل المشروع للمشرف (الدفعة 2).
 * {id} هو uuid المشروع، زي كل مسارات supervisor/projects.
 *
 * البوابة: role=supervisor + مشرف نشط + المشروع داخل النطاق (404 برا النطاق).
 * القراءة متاحة لأي مشرف نشط في النطاق؛ الملفات تحديدًا محتاجة view_project_files
 * على المشروع ده (من غيرها files_locked=true والقوايم فاضية). التفاصيل في
 * SupervisorProjectDetailService.
 */
class SupervisorProjectDetailApiController extends Controller
{
    use ResolvesSupervisorProject;

    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments,
        private SupervisorAccessService $access,
        private SupervisorProjectDetailService $detail
    ) {
    }

    public function show(Request $request, string $id)
    {
        [$err, $supervisor, $row, $project] = $this->requireScopedProject($request, $id);
        if ($err) {
            return $err;
        }

        $permissions = $this->access->forProject($this->supervisorUserId($request), (int) $project->id);

        return $this->apiSuccess(
            $this->detail->build($project, $row, $permissions, (int) $supervisor->id),
            'Project details retrieved successfully.'
        );
    }
}
