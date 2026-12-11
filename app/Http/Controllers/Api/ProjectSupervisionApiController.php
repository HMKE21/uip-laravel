<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\ProjectMilestoneService;
use App\Services\ProjectPermissionService;
use App\Services\ResearchProjectService;
use App\Services\SupervisionMeetingService;
use Illuminate\Http\Request;

/**
 * جهة الفريق من مراحل واجتماعات الإشراف — /api/v1/projects/{id}/milestones* و /meetings* (الدفعة 4).
 * {id} هو uuid المشروع. المالك أو عضو فريق مقبول بس (ResearchProjectService::findAccessible).
 *
 *   GET  /{id}/milestones                       مراحل المشروع + نسبة التقدّم + can_submit.
 *   POST /{id}/milestones/{mid}/submit          note? — تسليم مرحلة pending/rework (صلاحية upload، مش هيئة تدريس).
 *   GET  /{id}/meetings                         اجتماعات الإشراف على المشروع (مع my_rsvp).
 *   POST /{id}/meetings/{mid}/rsvp              rsvp = accepted | declined — لأي مدعو من الفريق.
 *
 * الفريق مبيعدّلش ولا يعتمد ولا يجدول — ده كله للمشرف. القواعد والإشعارات والـ audit في الخدمات.
 */
class ProjectSupervisionApiController extends Controller
{
    public function __construct(
        private ResearchProjectService $projects,
        private ProjectPermissionService $perm,
        private ProjectMilestoneService $milestones,
        private SupervisionMeetingService $meetings
    ) {
    }

    /** GET /api/v1/projects/{id}/milestones */
    public function milestones(Request $request, string $id)
    {
        $project = $this->accessible($request, $id);
        if (!$project instanceof Project) {
            return $project;
        }

        return $this->apiSuccess($this->milestones->overview((int) $project->id) + [
            'can_submit' => $this->canSubmit($project, $this->userId($request)),
        ], 'Milestones retrieved successfully.');
    }

    /** POST /api/v1/projects/{id}/milestones/{mid}/submit */
    public function submit(Request $request, string $id, int $mid)
    {
        $project = $this->accessible($request, $id);
        if (!$project instanceof Project) {
            return $project;
        }
        $userId = $this->userId($request);
        if (!$this->canSubmit($project, $userId)) {
            return $this->apiError('You do not have permission to submit milestones for this project.', null, 403);
        }

        try {
            $milestone = $this->milestones->submit($project, $userId, $mid, $request->filled('note') ? (string) $request->input('note') : null);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($milestone, 'Milestone submitted.');
    }

    /** GET /api/v1/projects/{id}/meetings */
    public function meetings(Request $request, string $id)
    {
        $project = $this->accessible($request, $id);
        if (!$project instanceof Project) {
            return $project;
        }

        return $this->apiSuccess([
            'meetings' => $this->meetings->listForProject((int) $project->id, $this->userId($request)),
        ], 'Meetings retrieved successfully.');
    }

    /** POST /api/v1/projects/{id}/meetings/{mid}/rsvp */
    public function rsvp(Request $request, string $id, int $mid)
    {
        $project = $this->accessible($request, $id);
        if (!$project instanceof Project) {
            return $project;
        }

        try {
            $meeting = $this->meetings->rsvp($project, $this->userId($request), $mid, (string) $request->input('rsvp', ''));
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($meeting, 'Response saved.');
    }

    /** التسليم لصاحب صلاحية upload وبدور مش هيئة تدريس (المالك/طالب/متعاون). */
    private function canSubmit(Project $project, int $userId): bool
    {
        $f = $this->perm->forUser($project, $userId);

        return ($f['abilities']['upload'] ?? false) && !in_array($f['role'], ProjectPermissionService::STAFF_ROLES, true);
    }

    private function userId(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    /** @return Project|\Illuminate\Http\JsonResponse */
    private function accessible(Request $request, string $uuid)
    {
        $project = $this->projects->findAccessible($uuid, $this->userId($request));

        return $project ?? $this->apiError('Project not found.', null, 404);
    }

    private function fail(\RuntimeException $e)
    {
        $status = in_array($e->getCode(), [403, 404, 422], true) ? $e->getCode() : 422;

        return $this->apiError($e->getMessage(), null, $status);
    }
}
