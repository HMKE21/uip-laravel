<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesSupervisorProject;
use App\Http\Controllers\Controller;
use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use App\Services\ProjectMilestoneService;
use App\Services\SupervisorAccessService;
use Illuminate\Http\Request;

/**
 * مراحل المشروع من ناحية المشرف — /api/v1/supervisor/projects/{id}/milestones* (الدفعة 4).
 * {id} هو uuid المشروع.
 *
 *   GET    /{id}/milestones                        القراءة: أي مشرف نشط في النطاق (milestones + progress + can_manage).
 *   POST   /{id}/milestones                        title, description?, due_at?, weight?(0-100).
 *   PATCH  /{id}/milestones/{mid}                  تعديل (مرحلة معتمدة لازم تتفتح الأول).
 *   DELETE /{id}/milestones/{mid}
 *   POST   /{id}/milestones/reorder                order: [milestoneId, ...]
 *   POST   /{id}/milestones/{mid}/approve          note?
 *   POST   /{id}/milestones/{mid}/rework           note (مطلوبة)
 *   POST   /{id}/milestones/{mid}/reopen           note? — مرحلة معتمدة ترجع للتعديل.
 *
 * الكتابة كلها محتاجة صلاحية manage_milestones على المشروع نفسه بعد فحص النطاق (الدفعة 1).
 * القواعد والإشعارات والـ audit في ProjectMilestoneService.
 */
class SupervisorProjectMilestonesApiController extends Controller
{
    use ResolvesSupervisorProject;

    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments,
        private SupervisorAccessService $access,
        private ProjectMilestoneService $milestones
    ) {
    }

    /** GET /api/v1/supervisor/projects/{id}/milestones */
    public function index(Request $request, string $id)
    {
        [$err, , , $project] = $this->requireScopedProject($request, $id);
        if ($err) {
            return $err;
        }

        return $this->apiSuccess($this->milestones->overview((int) $project->id) + [
            'can_manage' => $this->access->canOnProject($this->supervisorUserId($request), 'manage_milestones', (int) $project->id),
        ], 'Milestones retrieved successfully.');
    }

    /** POST /api/v1/supervisor/projects/{id}/milestones */
    public function store(Request $request, string $id)
    {
        [$err, $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $milestone = $this->milestones->create($project, $userId, $request->only(['title', 'description', 'due_at', 'weight']));
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($milestone, 'Milestone created.', 201);
    }

    /** PATCH /api/v1/supervisor/projects/{id}/milestones/{mid} */
    public function update(Request $request, string $id, int $mid)
    {
        [$err, $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $milestone = $this->milestones->update($project, $userId, $mid, $request->only(['title', 'description', 'due_at', 'weight']));
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($milestone, 'Milestone updated.');
    }

    /** DELETE /api/v1/supervisor/projects/{id}/milestones/{mid} */
    public function destroy(Request $request, string $id, int $mid)
    {
        [$err, $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $this->milestones->delete($project, $userId, $mid);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess(null, 'Milestone deleted.');
    }

    /** POST /api/v1/supervisor/projects/{id}/milestones/reorder */
    public function reorder(Request $request, string $id)
    {
        [$err, $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $data = $this->milestones->reorder($project, $userId, (array) $request->input('order', []));
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($data, 'Milestones reordered.');
    }

    /** POST /api/v1/supervisor/projects/{id}/milestones/{mid}/approve */
    public function approve(Request $request, string $id, int $mid)
    {
        return $this->review($request, $id, $mid, 'approve', 'Milestone approved.');
    }

    /** POST /api/v1/supervisor/projects/{id}/milestones/{mid}/rework */
    public function rework(Request $request, string $id, int $mid)
    {
        return $this->review($request, $id, $mid, 'rework', 'Milestone sent back for rework.');
    }

    /** POST /api/v1/supervisor/projects/{id}/milestones/{mid}/reopen */
    public function reopen(Request $request, string $id, int $mid)
    {
        [$err, $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $milestone = $this->milestones->reopen($project, $userId, $mid, $request->filled('note') ? (string) $request->input('note') : null);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($milestone, 'Milestone reopened.');
    }

    private function review(Request $request, string $id, int $mid, string $decision, string $message)
    {
        [$err, $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $milestone = $this->milestones->review($project, $userId, $mid, $decision, $request->filled('note') ? (string) $request->input('note') : null);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($milestone, $message);
    }

    /**
     * نطاق + صلاحية manage_milestones على المشروع.
     * @return array{0:mixed,1:mixed,2:int} [errorResponse|null, project|null, userId]
     */
    private function writeGate(Request $request, string $uuid): array
    {
        [$err, , , $project] = $this->requireScopedProject($request, $uuid);
        $userId = $this->supervisorUserId($request);
        if ($err) {
            return [$err, null, $userId];
        }
        if (!$this->access->canOnProject($userId, 'manage_milestones', (int) $project->id)) {
            return [$this->apiError('You do not have permission to manage milestones on this project.', null, 403), null, $userId];
        }

        return [null, $project, $userId];
    }

    private function fail(\RuntimeException $e)
    {
        $status = in_array($e->getCode(), [403, 404, 422], true) ? $e->getCode() : 422;

        return $this->apiError($e->getMessage(), null, $status);
    }
}
