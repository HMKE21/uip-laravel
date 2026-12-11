<?php

namespace App\Repositories;

use App\Models\ProjectMilestone;
use Illuminate\Support\Facades\DB;

/**
 * Data access لجدولَي `project_milestones` و `project_milestone_reminders` — الدفعة 4.
 */
class ProjectMilestoneRepository
{
    /** مراحل المشروع بترتيب العرض (sort_order ثم الموعد ثم id). @return ProjectMilestone[] */
    public function forProject(int $projectId): array
    {
        return ProjectMilestone::where('project_id', $projectId)
            ->orderBy('sort_order')->orderByRaw('due_at IS NULL')->orderBy('due_at')->orderBy('id')
            ->get()->all();
    }

    public function findForProject(int $id, int $projectId): ?ProjectMilestone
    {
        return ProjectMilestone::where('id', $id)->where('project_id', $projectId)->first();
    }

    public function create(array $data): ProjectMilestone
    {
        return ProjectMilestone::create($data);
    }

    public function save(ProjectMilestone $milestone): ProjectMilestone
    {
        $milestone->save();

        return $milestone;
    }

    public function delete(ProjectMilestone $milestone): void
    {
        $milestone->delete(); // project_milestone_reminders بتتمسح بالـ cascade
    }

    public function nextSortOrder(int $projectId): int
    {
        return ((int) ProjectMilestone::where('project_id', $projectId)->max('sort_order')) + 1;
    }

    /** @param int[] $orderedIds ids المراحل بالترتيب الجديد (بتتجاهل أي id مش تبع المشروع). */
    public function reorder(int $projectId, array $orderedIds): void
    {
        DB::transaction(function () use ($projectId, $orderedIds) {
            $position = 1;
            foreach ($orderedIds as $id) {
                ProjectMilestone::where('id', (int) $id)->where('project_id', $projectId)->update(['sort_order' => $position++]);
            }
        });
    }

    /** يمسح تذكيرات المرحلة (لما الموعد يتغيّر) عشان التذكير يتبعت من جديد. */
    public function clearReminders(int $milestoneId): void
    {
        DB::table('project_milestone_reminders')->where('milestone_id', $milestoneId)->delete();
    }

    /**
     * مراحل لسه محتاجة تسليم (pending/rework) وليها موعد، في مشاريع مش مسودة/مرفوضة نهائيًا،
     * وموعدها قبل $until — للتذكيرات.
     * @return \Illuminate\Support\Collection
     */
    public function awaitingBefore(\DateTimeInterface $until)
    {
        return DB::table('project_milestones as m')
            ->join('projects as p', 'p.id', '=', 'm.project_id')
            ->whereIn('m.status', ['pending', 'rework'])
            ->whereNotNull('m.due_at')->where('m.due_at', '<=', $until)
            ->whereNull('p.deleted_at')
            ->get(['m.id', 'm.project_id', 'm.title', 'm.due_at', 'm.status', 'p.uuid', 'p.owner_id', 'p.title_ar', 'p.title_en']);
    }

    public function reminderSent(int $milestoneId, int $userId, string $kind): bool
    {
        return DB::table('project_milestone_reminders')
            ->where('milestone_id', $milestoneId)->where('user_id', $userId)->where('kind', $kind)->exists();
    }

    /** insertOrIgnore: الـ unique بيمنع التكرار حتى لو الـ job اتشغّل مرتين في نفس اللحظة. */
    public function markReminderSent(int $milestoneId, int $userId, string $kind): bool
    {
        return DB::table('project_milestone_reminders')->insertOrIgnore([
            'milestone_id' => $milestoneId, 'user_id' => $userId, 'kind' => $kind, 'created_at' => now(),
        ]) > 0;
    }

    /**
     * إحصائية مراحل مجموعة مشاريع: [project_id => [total, approved, submitted, overdue, next_due_at]] — للدوشبورد/القوايم.
     * @param int[] $projectIds
     * @return array<int,array<string,mixed>>
     */
    public function statsForProjects(array $projectIds): array
    {
        if (!$projectIds) {
            return [];
        }
        $rows = DB::table('project_milestones')->whereIn('project_id', $projectIds)
            ->selectRaw("project_id,
                COUNT(*) AS total,
                SUM(status = 'approved') AS approved,
                SUM(status = 'submitted') AS submitted,
                SUM(status IN ('pending','rework') AND due_at IS NOT NULL AND due_at < ?) AS overdue,
                MIN(CASE WHEN status IN ('pending','rework') AND due_at IS NOT NULL THEN due_at END) AS next_due_at", [now()])
            ->groupBy('project_id')->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->project_id] = [
                'total' => (int) $r->total, 'approved' => (int) $r->approved, 'submitted' => (int) $r->submitted,
                'overdue' => (int) $r->overdue, 'next_due_at' => $r->next_due_at,
            ];
        }

        return $out;
    }
}
