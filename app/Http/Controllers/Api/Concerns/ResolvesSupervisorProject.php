<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Project;
use Illuminate\Http\Request;

/**
 * بوابة موحّدة لكل كنترولرز المشرف اللي شغالة على مشروع بالـ uuid — الدفعة 2.
 *
 * الترتيب ثابت (نفس decide() وSupervisorProjectGradeApiController):
 *   1) role='supervisor' من التوكن → 403.
 *   2) مشرف نشط → وإلا 404.
 *   3) المشروع داخل نطاق المشرف (scopedProjects + projectInScope) → وإلا 404
 *      من غير ما نكشف إن المشروع موجود.
 * الصلاحيات الدقيقة (comment_projects/view_project_files/...) بتتفحص بعد كده
 * في كل ميثود عن طريق SupervisorAccessService::canOnProject().
 *
 * الكلاس اللي بيستخدم الـ trait لازم يكون عنده الخصائص:
 *   $this->supervisors (SupervisorRepository)، $this->assignments (SupervisorAssignmentRepository).
 */
trait ResolvesSupervisorProject
{
    protected function supervisorUserId(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    /**
     * @return array{0:mixed,1:mixed,2:mixed,3:?Project} [errorResponse|null, supervisor|null, scopedRow|null, project|null]
     */
    protected function requireScopedProject(Request $request, string $uuid, string $notFoundMessage = 'Project not found.'): array
    {
        if ($request->attributes->get('uip_role') !== 'supervisor') {
            return [$this->apiError('Only supervisor accounts can access this page.', null, 403), null, null, null];
        }

        $supervisor = $this->supervisors->findActiveByUserId($this->supervisorUserId($request));
        if (!$supervisor) {
            return [$this->apiError($notFoundMessage, null, 404), null, null, null];
        }

        $row = null;
        foreach ($this->assignments->scopedProjects($supervisor->id, $supervisor->university_id) as $candidate) {
            if (($candidate->uuid ?? null) === $uuid) {
                $row = $candidate;
                break;
            }
        }

        if (!$row || !$this->assignments->projectInScope($supervisor->id, $supervisor->university_id, (int) $row->id)) {
            return [$this->apiError($notFoundMessage, null, 404), null, null, null];
        }

        $project = Project::find((int) $row->id);
        if (!$project) {
            return [$this->apiError($notFoundMessage, null, 404), null, null, null];
        }

        return [null, $supervisor, $row, $project];
    }
}
