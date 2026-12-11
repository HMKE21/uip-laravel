<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectTeamMember;
use App\Repositories\SupervisorAssignmentRepository;
use Illuminate\Support\Facades\Log;

/**
 * مكان واحد لإشعارات مراحل واجتماعات الإشراف — الدفعة 4.
 *
 * طرفين بس:
 *   - الفريق: المالك + أعضاء الفريق المقبولين من الطلبة (مش هيئة التدريس).
 *   - المشرفين: كل مشرف نشط نطاقه بيغطي صاحب المشروع (SupervisorAssignmentRepository::supervisorsForStudent).
 *
 * فشل الإشعار عمره ما بيكسر العملية الأصلية (try/catch + log).
 */
class SupervisionNotifier
{
    private const STAFF_ROLES = ['supervisor', 'professor', 'principal_investigator', 'teaching_assistant'];

    public function __construct(
        private NotificationService $notifications,
        private SupervisorAssignmentRepository $assignments
    ) {
    }

    /** @return int[] user ids الفريق (مالك + طلبة مقبولين). */
    public function teamUserIds(Project $project): array
    {
        $ids = [(int) $project->owner_id];
        $members = ProjectTeamMember::where('project_id', $project->id)->where('status', 'accepted')
            ->whereNotIn('role', self::STAFF_ROLES)->whereNotNull('user_id')->pluck('user_id')->all();
        foreach ($members as $uid) {
            $ids[] = (int) $uid;
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /** @return int[] user ids المشرفين المسؤولين عن المشروع (عبر نطاق صاحبه). */
    public function supervisorUserIds(Project $project): array
    {
        $ids = [];
        foreach ($this->assignments->supervisorsForStudent((int) $project->owner_id) as $row) {
            $ids[] = (int) $row->user_id;
        }

        return array_values(array_unique(array_filter($ids)));
    }

    public function toTeam(Project $project, string $type, string $title, ?string $body, string $tab, ?int $exceptUserId = null, string $priority = 'normal'): void
    {
        $link = '/student/projects/' . $project->uuid . '?tab=' . $tab;
        $this->send($this->teamUserIds($project), $type, $title, $body, $link, $exceptUserId, $priority);
    }

    public function toSupervisors(Project $project, string $type, string $title, ?string $body, string $tab, ?int $exceptUserId = null, string $priority = 'normal'): void
    {
        $link = '/supervisor/projects/' . $project->uuid . '?tab=' . $tab;
        $this->send($this->supervisorUserIds($project), $type, $title, $body, $link, $exceptUserId, $priority);
    }

    /** إشعار لمستخدم بعينه برابط حسب دوره (طالب/مشرف). */
    public function toUser(Project $project, int $userId, bool $asSupervisor, string $type, string $title, ?string $body, string $tab, string $priority = 'normal'): void
    {
        $link = ($asSupervisor ? '/supervisor/projects/' : '/student/projects/') . $project->uuid . '?tab=' . $tab;
        $this->send([$userId], $type, $title, $body, $link, null, $priority);
    }

    public function projectTitle(Project $project): string
    {
        return trim((string) ($project->title_ar ?: $project->title_en));
    }

    /** @param int[] $userIds */
    private function send(array $userIds, string $type, string $title, ?string $body, string $link, ?int $exceptUserId, string $priority): void
    {
        foreach (array_unique($userIds) as $uid) {
            if ($exceptUserId !== null && (int) $exceptUserId === (int) $uid) {
                continue;
            }
            try {
                $this->notifications->notify((int) $uid, $type, $title, $body, $link, $priority);
            } catch (\Throwable $e) {
                Log::warning('Supervision notification failed', ['type' => $type, 'error' => $e->getMessage()]);
            }
        }
    }
}
