<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesSupervisorProject;
use App\Http\Controllers\Controller;
use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use App\Services\SupervisorAccessService;
use App\Services\SupervisorCommentService;
use Illuminate\Http\Request;

/**
 * تعليقات/feedback المشرف على مشروع — /api/v1/supervisor/projects/{id}/comments* (الدفعة 2).
 * {id} هو uuid المشروع.
 *
 *   GET    /{id}/comments                       القراءة: أي مشرف نشط في النطاق (بما فيها ملاحظات المشرفين الخاصة).
 *   POST   /{id}/comments                       body, kind(comment|feedback|change_request), visibility(team|supervisors), parent_id?
 *   PATCH  /{id}/comments/{commentId}           تعديل تعليقه هو بس.
 *   DELETE /{id}/comments/{commentId}           مسح تعليقه هو بس (مع ردوده).
 *   POST   /{id}/comments/{commentId}/resolve   قفل تعليق رئيسي.
 *   POST   /{id}/comments/{commentId}/reopen    إعادة فتحه.
 *
 * كل الكتابة محتاجة صلاحية comment_projects على المشروع نفسه (الدفعة 1) بعد فحص النطاق.
 * منطق المحتوى/الإشعارات/الـ audit كله في SupervisorCommentService.
 */
class SupervisorProjectCommentsApiController extends Controller
{
    use ResolvesSupervisorProject;

    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments,
        private SupervisorAccessService $access,
        private SupervisorCommentService $comments
    ) {
    }

    /** GET /api/v1/supervisor/projects/{id}/comments */
    public function index(Request $request, string $id)
    {
        [$err, , , $project] = $this->requireScopedProject($request, $id);
        if ($err) {
            return $err;
        }

        $userId = $this->supervisorUserId($request);

        return $this->apiSuccess([
            'threads' => $this->comments->threads((int) $project->id, true),
            'can_comment' => $this->access->canOnProject($userId, 'comment_projects', (int) $project->id),
            'viewer_id' => $userId,
        ], 'Comments retrieved successfully.');
    }

    /** POST /api/v1/supervisor/projects/{id}/comments */
    public function store(Request $request, string $id)
    {
        [$err, , , $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $comment = $this->comments->post(
                $project,
                $userId,
                'supervisor',
                (string) $request->input('body', ''),
                (string) $request->input('kind', 'comment'),
                (string) $request->input('visibility', 'team'),
                $request->filled('parent_id') ? (int) $request->input('parent_id') : null
            );
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($comment, 'Comment posted.', 201);
    }

    /** PATCH /api/v1/supervisor/projects/{id}/comments/{commentId} */
    public function update(Request $request, string $id, int $commentId)
    {
        [$err, , , $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $comment = $this->comments->edit($project, $userId, $commentId, (string) $request->input('body', ''), true);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($comment, 'Comment updated.');
    }

    /** DELETE /api/v1/supervisor/projects/{id}/comments/{commentId} */
    public function destroy(Request $request, string $id, int $commentId)
    {
        [$err, , , $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $this->comments->delete($project, $userId, $commentId, true);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess(null, 'Comment deleted.');
    }

    /** POST /api/v1/supervisor/projects/{id}/comments/{commentId}/resolve */
    public function resolve(Request $request, string $id, int $commentId)
    {
        return $this->toggleResolved($request, $id, $commentId, true, 'Comment marked as resolved.');
    }

    /** POST /api/v1/supervisor/projects/{id}/comments/{commentId}/reopen */
    public function reopen(Request $request, string $id, int $commentId)
    {
        return $this->toggleResolved($request, $id, $commentId, false, 'Comment reopened.');
    }

    private function toggleResolved(Request $request, string $id, int $commentId, bool $resolved, string $message)
    {
        [$err, , , $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $comment = $this->comments->setResolved($project, $userId, $commentId, $resolved, true);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($comment, $message);
    }

    /**
     * نطاق + صلاحية comment_projects على المشروع.
     * @return array{0:mixed,1:mixed,2:mixed,3:mixed,4:int}
     */
    private function writeGate(Request $request, string $uuid): array
    {
        [$err, $supervisor, $row, $project] = $this->requireScopedProject($request, $uuid);
        $userId = $this->supervisorUserId($request);
        if ($err) {
            return [$err, null, null, null, $userId];
        }
        if (!$this->access->canOnProject($userId, 'comment_projects', (int) $project->id)) {
            return [$this->apiError('You do not have permission to comment on this project.', null, 403), null, null, null, $userId];
        }

        return [null, $supervisor, $row, $project, $userId];
    }

    private function fail(\RuntimeException $e)
    {
        $status = in_array($e->getCode(), [403, 404, 422], true) ? $e->getCode() : 422;

        return $this->apiError($e->getMessage(), null, $status);
    }
}
