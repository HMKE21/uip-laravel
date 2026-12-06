<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Facades\DB;

/**
 * قايمة مهام المشروع. الصلاحيات من ProjectPermissionService:
 *  - manage_tasks: إنشاء/توزيع/تعديل/مسح أي مهمة.
 *  - غير كده: العضو بيغيّر حالة المهام المسندة له بس.
 *  - comment: تعليقات على المهام.
 */
class ProjectTaskService
{
    public const STATUSES   = ['todo', 'in_progress', 'review', 'done'];
    public const PRIORITIES = ['low', 'medium', 'high'];

    public function __construct(
        private ProjectPermissionService $perm,
        private NotificationService $notifications,
        private AuditLogService $auditLog
    ) {
    }

    /** $reviewer: مراجع (دكتور مربوط/كلية/جامعة/أدمن) بيقرا بس — الكنترولر هو اللي تحقق من دوره قبل ما يمرّرها. */
    public function list(Project $project, int $userId, bool $reviewer = false): array
    {
        if (!$reviewer) {
            $this->assertCan($project, $userId, 'view');
        }
        $manage = $this->perm->can($project, $userId, 'manage_tasks');

        $rows = DB::table('project_tasks as t')
            ->leftJoin('project_team_members as m', 'm.id', '=', 't.assignee_member_id')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->leftJoin('users as c', 'c.id', '=', 't.created_by')
            ->where('t.project_id', $project->id)
            ->selectRaw('t.*, COALESCE(m.member_name, u.full_name, m.invited_email) AS assignee_name, m.role AS assignee_role, c.full_name AS creator_name,'
                . ' (SELECT COUNT(*) FROM project_task_comments pc WHERE pc.task_id = t.id) AS comments_count')
            ->orderByRaw("FIELD(t.status,'todo','in_progress','review','done')")
            ->orderBy('t.sort_order')->orderByDesc('t.id')->get();

        $today = date('Y-m-d');
        return $rows->map(function ($t) use ($userId, $manage, $today) {
            $mine = (int) $t->assignee_user_id === $userId;
            return [
                'id' => (int) $t->id, 'title' => $t->title, 'description' => $t->description,
                'status' => $t->status, 'priority' => $t->priority,
                'assignee_member_id' => $t->assignee_member_id !== null ? (int) $t->assignee_member_id : null,
                'assignee_user_id' => $t->assignee_user_id !== null ? (int) $t->assignee_user_id : null,
                'assignee_name' => $t->assignee_name, 'assignee_role' => $t->assignee_role,
                'due_date' => $t->due_date, 'completed_at' => $t->completed_at,
                'is_overdue' => $t->due_date && $t->status !== 'done' && $t->due_date < $today,
                'creator_name' => $t->creator_name, 'comments_count' => (int) $t->comments_count,
                'created_at' => $t->created_at,
                'can_edit' => $manage, 'can_update_status' => $manage || $mine,
            ];
        })->all();
    }

    public function create(Project $project, int $userId, array $data): array
    {
        $this->assertCan($project, $userId, 'manage_tasks');
        $clean = $this->clean($project, $data, true);
        $id = DB::table('project_tasks')->insertGetId($clean + [
            'project_id' => $project->id, 'created_by' => $userId,
            'sort_order' => (int) DB::table('project_tasks')->where('project_id', $project->id)->max('sort_order') + 1,
        ]);
        $this->notifyAssignee($project, $userId, $clean['assignee_user_id'] ?? null, $clean['title']);
        $this->auditLog->record($userId, 'project.task_create', 'Project', $project->id, null, ['task_id' => $id]);
        return $this->find($project, $id, $userId);
    }

    public function update(Project $project, int $userId, int $taskId, array $data): array
    {
        $task = DB::table('project_tasks')->where('id', $taskId)->where('project_id', $project->id)->first();
        if (!$task) {
            throw new \RuntimeException('Task not found.', 404);
        }
        $manage = $this->perm->can($project, $userId, 'manage_tasks');
        $mine = $task->assignee_user_id !== null && (int) $task->assignee_user_id === $userId;
        if (!$manage && !($mine && $this->perm->can($project, $userId, 'view'))) {
            throw new \RuntimeException('You cannot edit this task.', 403);
        }
        // غير المدير: الحالة بس.
        $clean = $manage ? $this->clean($project, $data, false) : $this->clean($project, array_intersect_key($data, ['status' => 1]), false);
        if (array_key_exists('status', $clean)) {
            $clean['completed_at'] = $clean['status'] === 'done' ? now() : null;
        }
        if (!$clean) {
            return $this->find($project, $taskId, $userId);
        }
        DB::table('project_tasks')->where('id', $taskId)->update($clean);
        if ($manage && array_key_exists('assignee_user_id', $clean) && $clean['assignee_user_id'] && (int) $clean['assignee_user_id'] !== (int) $task->assignee_user_id) {
            $this->notifyAssignee($project, $userId, (int) $clean['assignee_user_id'], $clean['title'] ?? $task->title);
        }
        $this->auditLog->record($userId, 'project.task_update', 'Project', $project->id, null, ['task_id' => $taskId, 'fields' => array_keys($clean)]);
        return $this->find($project, $taskId, $userId);
    }

    public function delete(Project $project, int $userId, int $taskId): void
    {
        $this->assertCan($project, $userId, 'manage_tasks');
        $n = DB::table('project_tasks')->where('id', $taskId)->where('project_id', $project->id)->delete();
        if (!$n) {
            throw new \RuntimeException('Task not found.', 404);
        }
        $this->auditLog->record($userId, 'project.task_delete', 'Project', $project->id, null, ['task_id' => $taskId]);
    }

    public function comments(Project $project, int $userId, int $taskId, bool $reviewer = false): array
    {
        if (!$reviewer) {
            $this->assertCan($project, $userId, 'view');
        }
        $this->taskOrFail($project, $taskId);
        return DB::table('project_task_comments as c')->join('users as u', 'u.id', '=', 'c.user_id')
            ->where('c.task_id', $taskId)->orderBy('c.id')
            ->get(['c.id', 'c.body', 'c.created_at', 'c.user_id', 'u.full_name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'body' => $r->body, 'created_at' => $r->created_at, 'user_id' => (int) $r->user_id, 'author' => $r->full_name])->all();
    }

    public function addComment(Project $project, int $userId, int $taskId, string $body): array
    {
        $this->assertCan($project, $userId, 'comment');
        $task = $this->taskOrFail($project, $taskId);
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 2000) {
            throw new \RuntimeException('Comment must be between 1 and 2000 characters.', 422);
        }
        $id = DB::table('project_task_comments')->insertGetId(['task_id' => $taskId, 'user_id' => $userId, 'body' => $body]);
        // نبلّغ المسؤول عن المهمة ومنشئها (لو مش هما اللي كتبوا).
        foreach (array_unique(array_filter([(int) $task->assignee_user_id, (int) $task->created_by])) as $uid) {
            if ($uid !== $userId) {
                $this->notifications->notify($uid, 'project_task_comment', 'تعليق جديد على مهمة', mb_substr($body, 0, 140), '/student/projects/' . $project->uuid);
            }
        }
        return collect($this->comments($project, $userId, $taskId))->firstWhere('id', $id);
    }

    private function find(Project $project, int $taskId, int $userId): array
    {
        foreach ($this->list($project, $userId) as $t) {
            if ($t['id'] === $taskId) {
                return $t;
            }
        }
        throw new \RuntimeException('Task not found.', 404);
    }

    private function taskOrFail(Project $project, int $taskId)
    {
        $task = DB::table('project_tasks')->where('id', $taskId)->where('project_id', $project->id)->first();
        if (!$task) {
            throw new \RuntimeException('Task not found.', 404);
        }
        return $task;
    }

    private function assertCan(Project $project, int $userId, string $ability): void
    {
        if (!$this->perm->can($project, $userId, $ability)) {
            throw new \RuntimeException('You do not have permission for this action.', 403);
        }
    }

    /** يتحقق ويرجّع الأعمدة المسموح تتكتب. $creating يفرض العنوان. */
    private function clean(Project $project, array $d, bool $creating): array
    {
        $out = [];
        if ($creating || array_key_exists('title', $d)) {
            $title = trim((string) ($d['title'] ?? ''));
            if ($title === '' || mb_strlen($title) > 255) {
                throw new \RuntimeException('Task title is required (max 255 characters).', 422);
            }
            $out['title'] = $title;
        }
        if (array_key_exists('description', $d)) {
            $out['description'] = trim((string) $d['description']) ?: null;
        }
        if (array_key_exists('status', $d)) {
            if (!in_array($d['status'], self::STATUSES, true)) {
                throw new \RuntimeException('Invalid task status.', 422);
            }
            $out['status'] = $d['status'];
        }
        if (array_key_exists('priority', $d)) {
            if (!in_array($d['priority'], self::PRIORITIES, true)) {
                throw new \RuntimeException('Invalid task priority.', 422);
            }
            $out['priority'] = $d['priority'];
        }
        if (array_key_exists('due_date', $d)) {
            $due = trim((string) $d['due_date']);
            if ($due !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) {
                throw new \RuntimeException('Invalid due date (use YYYY-MM-DD).', 422);
            }
            $out['due_date'] = $due !== '' ? $due : null;
        }
        if (array_key_exists('assignee_member_id', $d)) {
            $mid = (int) $d['assignee_member_id'];
            if ($mid > 0) {
                $m = DB::table('project_team_members')->where('id', $mid)->where('project_id', $project->id)->where('status', 'accepted')->first();
                if (!$m) {
                    throw new \RuntimeException('Assignee must be an accepted team member.', 422);
                }
                $out['assignee_member_id'] = $mid;
                $out['assignee_user_id'] = $m->user_id !== null ? (int) $m->user_id : null;
            } else {
                $out['assignee_member_id'] = null;
                $out['assignee_user_id'] = null;
            }
        }
        if ($creating && ($out['status'] ?? 'todo') === 'done') {
            $out['completed_at'] = now();
        }
        return $out;
    }

    private function notifyAssignee(Project $project, int $actorId, ?int $assigneeUserId, string $title): void
    {
        if ($assigneeUserId && $assigneeUserId !== $actorId) {
            $this->notifications->notify($assigneeUserId, 'project_task_assigned', 'تم إسناد مهمة لك', $title, '/student/projects/' . $project->uuid);
        }
    }
}
