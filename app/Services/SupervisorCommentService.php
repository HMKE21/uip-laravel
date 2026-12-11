<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectSupervisorComment;
use App\Repositories\ProjectSupervisorCommentRepository;
use App\Repositories\SupervisorAssignmentRepository;

/**
 * منطق تعليقات/feedback المشرف على المشروع — الدفعة 2.
 *
 * الكنترولر (مشرف أو فريق) بيفحص الصلاحية/النطاق قبل ما ينادي هنا؛ الخدمة بتفرض
 * قواعد المحتوى والملكية والظهور:
 *   - body: مطلوب، مش أطول من MAX_BODY.
 *   - الفريق: kind='comment' و visibility='team' دايمًا (مفيش ملاحظات خاصة ولا طلبات تعديل منهم).
 *   - الرد: على تعليق رئيسي بس (لو الأب نفسه رد، الرد بيتعلّق على جذره)، وبيورّث ظهور الأب.
 *     ومفيش رد على تعليق مش ظاهر لكاتب الرد (ملاحظة مشرفين ↔ فريق = 404).
 *   - التعديل والمسح: الكاتب نفسه بس.
 *   - القفل/إعادة الفتح: المشرف (بصلاحية comment_projects فحصها الكنترولر) أو الفريق، وعلى تعليق رئيسي بس.
 * الإشعارات: تعليق team من مشرف → الفريق كله؛ تعليق/رد من الفريق → المشرفين المشاركين
 * في الـ thread + مشرفين نطاق المالك. ملاحظات المشرفين الخاصة مفيهاش إشعار للفريق أبدًا.
 * كل إنشاء/قفل/مسح بيتسجّل في الـ audit.
 *
 * الأخطاء: \RuntimeException بكود HTTP (404/403/422) — الكنترولر بيحوّلها لـ apiError.
 */
class SupervisorCommentService
{
    public function __construct(
        private ProjectSupervisorCommentRepository $comments,
        private SupervisorAssignmentRepository $assignments,
        private ProjectNotifier $notifier,
        private NotificationService $notifications,
        private AuditLogService $audit
    ) {
    }

    /**
     * threads: كل تعليق رئيسي ومعاه replies (الأقدم الأول).
     * @return array<int,array<string,mixed>>
     */
    public function threads(int $projectId, bool $includeSupervisorOnly): array
    {
        $rows = $this->comments->forProject($projectId, $includeSupervisorOnly);

        $replies = [];
        foreach ($rows as $row) {
            if ($row['parent_id'] !== null) {
                $replies[(int) $row['parent_id']][] = $this->present($row);
            }
        }

        $threads = [];
        foreach ($rows as $row) {
            if ($row['parent_id'] === null) {
                $item = $this->present($row);
                $item['replies'] = $replies[(int) $row['id']] ?? [];
                $threads[] = $item;
            }
        }

        // الأحدث نشاطًا الأول: آخر رد أو التعليق نفسه.
        usort($threads, function ($a, $b) {
            $la = $a['replies'] ? end($a['replies'])['created_at'] : $a['created_at'];
            $lb = $b['replies'] ? end($b['replies'])['created_at'] : $b['created_at'];
            return strcmp((string) $lb, (string) $la);
        });

        return $threads;
    }

    /**
     * @param string $authorRole 'supervisor' أو 'team'
     * @return array<string,mixed>
     */
    public function post(Project $project, int $userId, string $authorRole, string $body, string $kind = 'comment', string $visibility = 'team', ?int $parentId = null): array
    {
        $body = trim($body);
        $this->assertBody($body);

        $isSupervisor = $authorRole === 'supervisor';
        if (!$isSupervisor) {
            $kind = 'comment';
            $visibility = 'team';
        }
        if (!in_array($kind, ProjectSupervisorComment::KINDS, true)) {
            throw new \RuntimeException('Invalid comment type.', 422);
        }
        if (!in_array($visibility, ProjectSupervisorComment::VISIBILITIES, true)) {
            throw new \RuntimeException('Invalid visibility.', 422);
        }

        $root = null;
        if ($parentId !== null) {
            $parent = $this->comments->findForProject($parentId, (int) $project->id);
            if (!$parent || (!$isSupervisor && $parent->visibility !== 'team')) {
                throw new \RuntimeException('Comment not found.', 404);
            }
            $root = $parent->parent_id !== null ? $this->comments->findForProject((int) $parent->parent_id, (int) $project->id) : $parent;
            if (!$root) {
                throw new \RuntimeException('Comment not found.', 404);
            }
            $visibility = $root->visibility;
            $kind = 'comment';
        }

        $comment = $this->comments->create([
            'project_id'  => (int) $project->id,
            'user_id'     => $userId,
            'parent_id'   => $root?->id,
            'author_role' => $authorRole,
            'kind'        => $kind,
            'visibility'  => $visibility,
            'body'        => $body,
        ]);

        $this->audit->record($userId, 'project.supervisor_comment.created', 'project', (int) $project->id, null, [
            'comment_id' => (int) $comment->id, 'kind' => $kind, 'visibility' => $visibility, 'reply' => $root !== null,
        ]);
        $this->notifyPosted($project, $comment, $userId, $isSupervisor, $root);

        return $this->presentModel($comment, $userId);
    }

    /** @return array<string,mixed> */
    public function edit(Project $project, int $userId, int $commentId, string $body, bool $includeSupervisorOnly): array
    {
        $comment = $this->visibleOrFail($project, $commentId, $includeSupervisorOnly);
        if ((int) $comment->user_id !== $userId) {
            throw new \RuntimeException('You can only edit your own comments.', 403);
        }
        $body = trim($body);
        $this->assertBody($body);

        $comment = $this->comments->updateBody($comment, $body);
        $this->audit->record($userId, 'project.supervisor_comment.edited', 'project', (int) $project->id, null, ['comment_id' => (int) $comment->id]);

        return $this->presentModel($comment, $userId);
    }

    public function delete(Project $project, int $userId, int $commentId, bool $includeSupervisorOnly): void
    {
        $comment = $this->visibleOrFail($project, $commentId, $includeSupervisorOnly);
        if ((int) $comment->user_id !== $userId) {
            throw new \RuntimeException('You can only delete your own comments.', 403);
        }

        $this->audit->record($userId, 'project.supervisor_comment.deleted', 'project', (int) $project->id, [
            'comment_id' => (int) $comment->id, 'kind' => $comment->kind, 'visibility' => $comment->visibility,
        ], null);
        $this->comments->deleteWithReplies($comment);
    }

    /** @return array<string,mixed> */
    public function setResolved(Project $project, int $userId, int $commentId, bool $resolved, bool $includeSupervisorOnly): array
    {
        $comment = $this->visibleOrFail($project, $commentId, $includeSupervisorOnly);
        if ($comment->parent_id !== null) {
            throw new \RuntimeException('Only top-level comments can be resolved.', 422);
        }

        $comment = $this->comments->setResolved($comment, $resolved ? $userId : null);
        $this->audit->record($userId, $resolved ? 'project.supervisor_comment.resolved' : 'project.supervisor_comment.reopened', 'project', (int) $project->id, null, [
            'comment_id' => (int) $comment->id,
        ]);

        return $this->presentModel($comment, $userId);
    }

    private function visibleOrFail(Project $project, int $commentId, bool $includeSupervisorOnly): ProjectSupervisorComment
    {
        $comment = $this->comments->findForProject($commentId, (int) $project->id);
        if (!$comment || (!$includeSupervisorOnly && $comment->visibility !== 'team')) {
            throw new \RuntimeException('Comment not found.', 404);
        }

        return $comment;
    }

    private function assertBody(string $body): void
    {
        if ($body === '') {
            throw new \RuntimeException('Comment cannot be empty.', 422);
        }
        if (mb_strlen($body) > ProjectSupervisorComment::MAX_BODY) {
            throw new \RuntimeException('Comment is too long (max ' . ProjectSupervisorComment::MAX_BODY . ' characters).', 422);
        }
    }

    private function notifyPosted(Project $project, ProjectSupervisorComment $comment, int $authorId, bool $isSupervisor, ?ProjectSupervisorComment $root): void
    {
        if ($comment->visibility !== 'team') {
            return; // ملاحظة خاصة بالمشرفين: مفيش إشعار للفريق.
        }

        $title = trim((string) ($project->title_en ?: $project->title_ar));
        $snippet = mb_substr((string) $comment->body, 0, 140);

        try {
            if ($isSupervisor) {
                $heading = match ($comment->kind) {
                    'change_request' => 'المشرف طلب تعديلًا على مشروعك',
                    'feedback'       => 'ملاحظات جديدة من المشرف على مشروعك',
                    default          => 'تعليق جديد من المشرف على مشروعك',
                };
                $this->notifier->notifyTeam($project, 'project_comment', $heading, "\"{$title}\": {$snippet}", '/student/projects/' . $project->uuid . '?tab=supervisor-feedback', $authorId);
                return;
            }

            $targets = $this->comments->threadParticipantIds((int) ($root?->id ?? 0));
            foreach ($this->assignments->supervisorsForStudent((int) $project->owner_id) as $s) {
                $targets[] = (int) $s->user_id;
            }
            foreach (array_unique($targets) as $uid) {
                if ($uid === $authorId) {
                    continue;
                }
                $this->notifications->notify($uid, 'project_comment', 'رد جديد من فريق المشروع', "\"{$title}\": {$snippet}", '/supervisor/projects/' . $project->uuid);
            }
        } catch (\Throwable $e) {
            // فشل الإشعار ميكسرش حفظ التعليق.
            \Illuminate\Support\Facades\Log::warning('Supervisor comment notification failed', ['error' => $e->getMessage()]);
        }
    }

    /** @return array<string,mixed> */
    private function present(array $row): array
    {
        return [
            'id'               => (int) $row['id'],
            'parent_id'        => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
            'user_id'          => (int) $row['user_id'],
            'author_name'      => $row['author_name'] ?? null,
            'author_role'      => $row['author_role'],
            'kind'             => $row['kind'],
            'visibility'       => $row['visibility'],
            'body'             => $row['body'],
            'is_resolved'      => $row['resolved_at'] !== null,
            'resolved_at'      => $row['resolved_at'],
            'resolved_by_name' => $row['resolved_by_name'] ?? null,
            'created_at'       => $row['created_at'],
            'updated_at'       => $row['updated_at'],
        ];
    }

    /** @return array<string,mixed> */
    private function presentModel(ProjectSupervisorComment $c, int $viewerId): array
    {
        return [
            'id'          => (int) $c->id,
            'parent_id'   => $c->parent_id !== null ? (int) $c->parent_id : null,
            'user_id'     => (int) $c->user_id,
            'author_role' => $c->author_role,
            'kind'        => $c->kind,
            'visibility'  => $c->visibility,
            'body'        => $c->body,
            'is_resolved' => $c->isResolved(),
            'resolved_at' => $c->resolved_at,
            'created_at'  => $c->created_at,
            'updated_at'  => $c->updated_at,
            'is_mine'     => (int) $c->user_id === $viewerId,
        ];
    }
}
