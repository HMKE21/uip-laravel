<?php

namespace App\Repositories;

use App\Models\ProjectSupervisorComment;
use Illuminate\Support\Facades\DB;

/**
 * Data access لجدول `project_supervisor_comments` — الدفعة 2.
 */
class ProjectSupervisorCommentRepository
{
    /**
     * كل تعليقات المشروع (الأقدم الأول) مدموجة مع اسم الكاتب واسم من قفلها.
     * $includeSupervisorOnly=false بيشيل ملاحظات المشرفين الخاصة (للطلاب/الفريق).
     * @return array<int,array<string,mixed>>
     */
    public function forProject(int $projectId, bool $includeSupervisorOnly): array
    {
        $q = DB::table('project_supervisor_comments as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->leftJoin('users as r', 'r.id', '=', 'c.resolved_by')
            ->where('c.project_id', $projectId)
            ->select('c.*', 'u.full_name as author_name', 'r.full_name as resolved_by_name')
            ->orderBy('c.created_at')
            ->orderBy('c.id');

        if (!$includeSupervisorOnly) {
            $q->where('c.visibility', 'team');
        }

        return $q->get()->map(fn ($row) => (array) $row)->all();
    }

    public function findForProject(int $id, int $projectId): ?ProjectSupervisorComment
    {
        return ProjectSupervisorComment::where('id', $id)->where('project_id', $projectId)->first();
    }

    public function create(array $data): ProjectSupervisorComment
    {
        return ProjectSupervisorComment::create($data);
    }

    public function updateBody(ProjectSupervisorComment $comment, string $body): ProjectSupervisorComment
    {
        $comment->body = $body;
        $comment->save();

        return $comment;
    }

    public function setResolved(ProjectSupervisorComment $comment, ?int $byUserId): ProjectSupervisorComment
    {
        $comment->resolved_at = $byUserId !== null ? now() : null;
        $comment->resolved_by = $byUserId;
        $comment->save();

        return $comment;
    }

    /** بيمسح التعليق وكل ردوده. */
    public function deleteWithReplies(ProjectSupervisorComment $comment): void
    {
        DB::transaction(function () use ($comment) {
            ProjectSupervisorComment::where('parent_id', $comment->id)->delete();
            $comment->delete();
        });
    }

    /** عدد التعليقات الرئيسية المفتوحة (مش مقفولة) — بيتعرض كبادج في صفحة المشروع. */
    public function openCount(int $projectId, bool $includeSupervisorOnly): int
    {
        $q = ProjectSupervisorComment::where('project_id', $projectId)->whereNull('parent_id')->whereNull('resolved_at');
        if (!$includeSupervisorOnly) {
            $q->where('visibility', 'team');
        }

        return (int) $q->count();
    }

    /** user ids للمشرفين اللي شاركوا في thread (كاتب التعليق الرئيسي + اللي ردّوا) — للإشعارات. */
    public function threadParticipantIds(int $rootId): array
    {
        $ids = DB::table('project_supervisor_comments')
            ->where(fn ($q) => $q->where('id', $rootId)->orWhere('parent_id', $rootId))
            ->pluck('user_id')->all();

        return array_values(array_unique(array_map('intval', $ids)));
    }
}
