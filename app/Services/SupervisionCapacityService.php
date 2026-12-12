<?php

namespace App\Services;

use App\Models\Supervisor;
use App\Repositories\SupervisorAssignmentRepository;
use Illuminate\Support\Facades\DB;

/**
 * الحد الأقصى لمشاريع المشرف — الدفعة 6.
 *
 * "المشروع الشغال" = مشروع المشرف أساسي فيه (إسناد role != 'co' سواء بمشروع بعينه أو عن طريق نطاق كلية/قسم/...)
 * وحالته مش published ولا rejected. مشاريع المشرف المشارك مش بتتحسب على حدّه.
 * supervisors.max_projects = NULL يعني من غير حد.
 *
 * الحد بيتفرض عند أي إسناد/نقل بيضيف مشروع جديد للمشرف كأساسي (إسناد مشروع من الجامعة، نقل مشروع/طالب).
 * النطاقات العامة (كلية/قسم) مبتتفحصش وقت الإسناد لأن عدد مشاريعها بيتغيّر مع الوقت — بس بتظهر في
 * الأرقام (active/at_capacity) وبتمنع أي إضافة جديدة بعد كده لحد ما يرجع تحت الحد.
 */
class SupervisionCapacityService
{
    public const INACTIVE_STATUSES = ['published', 'rejected'];

    public function __construct(private SupervisorAssignmentRepository $assignments)
    {
    }

    /** @return int[] ids المشاريع الشغالة اللي المشرف أساسي فيها. */
    public function activeProjectIds(Supervisor $supervisor): array
    {
        $ids = [];
        foreach ($this->assignments->scopedProjects($supervisor->id, $supervisor->university_id, null, true) as $row) {
            if (!in_array((string) $row->status, self::INACTIVE_STATUSES, true)) {
                $ids[(int) $row->id] = true;
            }
        }

        return array_keys($ids);
    }

    /** @return int عدد المشاريع الشغالة اللي المشرف مشارك فيها (co). */
    public function coProjectCount(Supervisor $supervisor): int
    {
        return (int) DB::table('supervisor_assignments as sa')
            ->join('projects as p', 'p.id', '=', 'sa.project_id')
            ->where('sa.supervisor_id', $supervisor->id)
            ->where('sa.scope_type', 'project')
            ->where('sa.role', 'co')
            ->whereNotIn('p.status', self::INACTIVE_STATUSES)
            ->count();
    }

    /**
     * @return array{max_projects:?int, active_projects:int, remaining:?int, at_capacity:bool, co_projects:int}
     */
    public function summary(Supervisor $supervisor): array
    {
        $max = $supervisor->max_projects !== null ? (int) $supervisor->max_projects : null;
        $active = count($this->activeProjectIds($supervisor));

        return [
            'max_projects'   => $max,
            'active_projects' => $active,
            'remaining'      => $max === null ? null : max(0, $max - $active),
            'at_capacity'    => $max !== null && $active >= $max,
            'co_projects'    => $this->coProjectCount($supervisor),
        ];
    }

    /**
     * هل المشرف يقدر ياخد المشاريع دي كأساسي؟ بيحسب بس المشاريع الشغالة اللي مش عنده أساسي فيها أصلًا.
     *
     * @param int[] $incomingProjectIds
     * @return array{ok:bool, max_projects:?int, active_projects:int, incoming:int, remaining:?int}
     */
    public function check(Supervisor $supervisor, array $incomingProjectIds): array
    {
        $summary = $this->summary($supervisor);
        $incomingProjectIds = array_values(array_unique(array_map('intval', $incomingProjectIds)));

        $new = 0;
        if ($incomingProjectIds) {
            $current = array_flip($this->activeProjectIds($supervisor));
            $rows = DB::table('projects')->whereIn('id', $incomingProjectIds)->get(['id', 'status']);
            foreach ($rows as $r) {
                if (!in_array((string) $r->status, self::INACTIVE_STATUSES, true) && !isset($current[(int) $r->id])) {
                    $new++;
                }
            }
        }

        $max = $summary['max_projects'];
        $ok = $max === null || ($summary['active_projects'] + $new) <= $max;

        return [
            'ok'              => $ok,
            'max_projects'    => $max,
            'active_projects' => $summary['active_projects'],
            'incoming'        => $new,
            'remaining'       => $summary['remaining'],
        ];
    }

    public static function limitMessage(array $check, string $supervisorName, string $locale = 'ar'): string
    {
        $max = (int) ($check['max_projects'] ?? 0);

        return $locale === 'ar'
            ? "المشرف «{$supervisorName}» وصل للحد الأقصى للمشاريع ({$check['active_projects']} من {$max}) ولا يمكن إضافة {$check['incoming']} مشروع جديد."
            : "Supervisor \"{$supervisorName}\" is at the project limit ({$check['active_projects']} of {$max}); {$check['incoming']} more project(s) cannot be added.";
    }
}
