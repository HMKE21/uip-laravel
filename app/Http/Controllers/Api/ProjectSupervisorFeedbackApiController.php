<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\ProjectPermissionService;
use App\Services\ResearchProjectService;
use App\Services\SupervisorCommentService;
use Illuminate\Http\Request;

/**
 * جهة الفريق من قناة تعليقات المشرف — /api/v1/projects/{id}/supervisor-feedback* (الدفعة 2).
 * {id} هو uuid المشروع. المالك أو عضو فريق مقبول بس (ResearchProjectService::findAccessible).
 *
 *   GET    /{id}/supervisor-feedback                       التعليقات الظاهرة للفريق (visibility=team بس — ملاحظات المشرفين الخاصة عمرها ما بتترجع هنا).
 *   POST   /{id}/supervisor-feedback                       رد أو تعليق من الفريق: body + parent_id? (kind/visibility بيتجاهلوا — دايمًا comment/team).
 *   PATCH  /{id}/supervisor-feedback/{commentId}           تعديل تعليقه هو بس.
 *   DELETE /{id}/supervisor-feedback/{commentId}           مسح تعليقه هو بس.
 *   POST   /{id}/supervisor-feedback/{commentId}/resolve   |  /reopen
 *
 * الكتابة محتاجة صلاحية 'comment' على المشروع (ProjectPermissionService) — المالك عنده كل
 * الصلاحيات، والعضو بحسب دوره/تخصيصه. القراءة لأي مالك/عضو مقبول.
 * القواعد والإشعارات والـ audit في SupervisorCommentService.
 */
class ProjectSupervisorFeedbackApiController extends Controller
{
    public function __construct(
        private ResearchProjectService $projects,
        private ProjectPermissionService $perm,
        private SupervisorCommentService $comments
    ) {
    }

    public function index(Request $request, string $id)
    {
        $project = $this->accessible($request, $id);
        if (!$project instanceof Project) {
            return $project;
        }

        $userId = $this->userId($request);

        return $this->apiSuccess([
            'threads'     => $this->comments->threads((int) $project->id, false),
            'can_comment' => $this->perm->can($project, $userId, 'comment'),
            'viewer_id'   => $userId,
        ], 'Supervisor feedback retrieved successfully.');
    }

    public function store(Request $request, string $id)
    {
        $project = $this->writable($request, $id);
        if (!$project instanceof Project) {
            return $project;
        }

        try {
            $comment = $this->comments->post(
                $project,
                $this->userId($request),
                'team',
                (string) $request->input('body', ''),
                'comment',
                'team',
                $request->filled('parent_id') ? (int) $request->input('parent_id') : null
            );
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($comment, 'Comment posted.', 201);
    }

    public function update(Request $request, string $id, int $commentId)
    {
        $project = $this->writable($request, $id);
        if (!$project instanceof Project) {
            return $project;
        }

        try {
            $comment = $this->comments->edit($project, $this->userId($request), $commentId, (string) $request->input('body', ''), false);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($comment, 'Comment updated.');
    }

    public function destroy(Request $request, string $id, int $commentId)
    {
        $project = $this->writable($request, $id);
        if (!$project instanceof Project) {
            return $project;
        }

        try {
            $this->comments->delete($project, $this->userId($request), $commentId, false);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess(null, 'Comment deleted.');
    }

    public function resolve(Request $request, string $id, int $commentId)
    {
        return $this->toggleResolved($request, $id, $commentId, true, 'Comment marked as resolved.');
    }

    public function reopen(Request $request, string $id, int $commentId)
    {
        return $this->toggleResolved($request, $id, $commentId, false, 'Comment reopened.');
    }

    private function toggleResolved(Request $request, string $id, int $commentId, bool $resolved, string $message)
    {
        $project = $this->writable($request, $id);
        if (!$project instanceof Project) {
            return $project;
        }

        try {
            $comment = $this->comments->setResolved($project, $this->userId($request), $commentId, $resolved, false);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($comment, $message);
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

    /** مالك/عضو مقبول + صلاحية comment. @return Project|\Illuminate\Http\JsonResponse */
    private function writable(Request $request, string $uuid)
    {
        $project = $this->accessible($request, $uuid);
        if (!$project instanceof Project) {
            return $project;
        }
        if (!$this->perm->can($project, $this->userId($request), 'comment')) {
            return $this->apiError('You do not have permission to comment on this project.', null, 403);
        }

        return $project;
    }

    private function fail(\RuntimeException $e)
    {
        $status = in_array($e->getCode(), [403, 404, 422], true) ? $e->getCode() : 422;

        return $this->apiError($e->getMessage(), null, $status);
    }
}
