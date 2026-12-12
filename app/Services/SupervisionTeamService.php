<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Supervisor;
use App\Repositories\SupervisionRepository;
use App\Repositories\SupervisorRepository;
use Illuminate\Support\Facades\DB;

/**
 * فريق الإشراف على مشروع + المشرف المشارك (co-supervisor) — الدفعة 6.
 *
 * الفريق = كل مشرف بيغطي المشروع: إسناد مشروع (أساسي/مشارك) + إسنادات النطاقات العامة (دايمًا أساسي).
 * المشرف المشارك:
 *   - إسناد من نوع project بـ role='co' وصلاحيات صريحة (عمره ما بيورّث صلاحيات المشرف العامة).
 *   - مينفعش ياخد manage_supervision (يعني مينقلش المشروع ولا يضيف/يشيل مشرفين).
 *   - لو اللي أضافه مشرف أساسي، صلاحياته مقيّدة بصلاحيات الأساسي هو نفسه على المشروع (منع تصعيد الصلاحيات).
 *   - أقصى MAX_CO مشرفين مشاركين على المشروع الواحد، ومبيتحسبوش على الحد الأقصى لمشاريع المشرف.
 * كل تغيير بيتسجّل في الـ audit وبيبعت إشعار للمشرف المعني وللفريق.
 */
class SupervisionTeamService
{
    public const MAX_CO = 3;

    /** الصلاحيات الافتراضية للمشرف المشارك لو الإضافة جت من غير صلاحيات. */
    public const CO_DEFAULT_PERMISSIONS = ['view_students', 'view_student_details', 'view_project_files', 'comment_projects'];

    /** صلاحيات مينفعش تتمنح لمشرف مشارك. */
    public const CO_FORBIDDEN_PERMISSIONS = ['manage_supervision'];

    public function __construct(
        private SupervisionRepository $repo,
        private SupervisorRepository $supervisors,
        private SupervisionNotifier $notifier,
        private AuditLogService $audit
    ) {
    }

    /**
     * بتنضّف الصلاحيات المطلوبة: بس اللي في الكتالوج، من غير الممنوعة على المشارك، ولو فيه سقف ($ceiling)
     * بتتقاطع معاه. الترتيب بيتحفظ حسب ترتيب الكتالوج.
     *
     * @param string[] $requested
     * @param string[]|null $ceiling صلاحيات المانح الفعلية على المشروع (null = من غير سقف، زي الجامعة)
     * @return string[]
     */
    public static function clampPermissions(array $requested, ?array $ceiling = null): array
    {
        $allowed = array_values(array_diff(array_keys(SupervisorManagementService::PERMISSIONS), self::CO_FORBIDDEN_PERMISSIONS));
        $requested = array_map('strval', $requested);
        $out = array_values(array_filter($allowed, fn ($p) => in_array($p, $requested, true)));
        if ($ceiling !== null) {
            $out = array_values(array_filter($out, fn ($p) => in_array($p, $ceiling, true)));
        }

        return $out;
    }

    // ------------------------------------------------------------------ read

    /**
     * @return array{members: array<int,array<string,mixed>>, primary_count:int, co_count:int, max_co:int}
     */
    public function team(Project $project): array
    {
        $rows = array_merge($this->repo->projectRows((int) $project->id), $this->repo->broadRows((int) $project->owner_id));

        $by = [];
        foreach ($rows as $r) {
            $sid = (int) $r->supervisor_id;
            $isCo = ($r->role ?? 'primary') === 'co';
            $m = $by[$sid] ?? [
                'supervisor_id'  => $sid,
                'user_id'        => $r->user_id !== null ? (int) $r->user_id : null,
                'name'           => $r->full_name,
                'email'          => $r->email,
                'title'          => $r->title,
                'department'     => $r->department,
                'status'         => $r->supervisor_status,
                'role'           => 'co',
                'assignment_id'  => null,
                'own_permissions' => null,
                'permissions'    => [],
                'sources'        => [],
                'added_by'       => null,
                'note'           => null,
                'since'          => null,
            ];

            if (!$isCo) {
                $m['role'] = 'primary';
            }
            if ($r->scope_type === 'project') {
                $m['assignment_id'] = (int) $r->assignment_id;
                $m['own_permissions'] = $r->permissions === null ? null : $this->parse($r->permissions);
                $m['added_by'] = $r->added_by !== null ? (int) $r->added_by : null;
                $m['note'] = $r->note;
            }
            $m['sources'][] = [
                'assignment_id' => (int) $r->assignment_id,
                'scope_type'    => $r->scope_type,
                'role'          => $isCo ? 'co' : 'primary',
                'inherits_permissions' => $r->permissions === null,
            ];
            $m['permissions'] = array_values(array_unique(array_merge($m['permissions'], $this->effective($r))));
            $m['since'] = $m['since'] === null || (string) $r->created_at < (string) $m['since'] ? $r->created_at : $m['since'];
            $by[$sid] = $m;
        }

        $members = array_values($by);
        usort($members, fn ($a, $b) => [$a['role'] === 'primary' ? 0 : 1, (string) $a['since']] <=> [$b['role'] === 'primary' ? 0 : 1, (string) $b['since']]);

        $co = count(array_filter($members, fn ($m) => $m['role'] === 'co'));

        return [
            'members'       => $members,
            'primary_count' => count($members) - $co,
            'co_count'      => $co,
            'max_co'        => self::MAX_CO,
        ];
    }

    /** @param array<int,array<string,mixed>> $members */
    public static function memberOf(array $members, int $supervisorId): ?array
    {
        foreach ($members as $m) {
            if ((int) $m['supervisor_id'] === $supervisorId) {
                return $m;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ write

    /**
     * إضافة مشرف مشارك.
     *
     * @param string[]|null $permissions null = الافتراضي
     * @param string[]|null $ceiling
     * @return array{success:bool, message:string, status?:int, code?:string, data?:array}
     */
    public function addCo(Project $project, Supervisor $target, ?array $permissions, ?string $note, int $actorUserId, string $actorRole, ?array $ceiling, string $locale = 'ar'): array
    {
        if ($target->status !== 'active' || !$target->user_id) {
            return $this->fail('target_inactive', 422, $locale, 'المشرف المختار غير نشط.', 'The selected supervisor is not active.');
        }
        if ((int) $target->university_id !== (int) $project->university_id) {
            return $this->fail('not_found', 404, $locale, 'المشرف غير موجود.', 'Supervisor not found.');
        }

        $team = $this->team($project);
        if (self::memberOf($team['members'], (int) $target->id)) {
            return $this->fail('already_member', 422, $locale, 'هذا المشرف ضمن فريق إشراف المشروع بالفعل.', 'This supervisor is already on the project supervision team.');
        }
        if ($team['co_count'] >= self::MAX_CO) {
            return $this->fail('co_limit', 422, $locale,
                'وصل المشروع للحد الأقصى من المشرفين المشاركين (' . self::MAX_CO . ').',
                'The project reached its limit of co-supervisors (' . self::MAX_CO . ').');
        }

        $perms = self::clampPermissions($permissions ?? self::CO_DEFAULT_PERMISSIONS, $ceiling);

        $assignmentId = DB::transaction(fn () => $this->repo->insertAssignment([
            'supervisor_id' => (int) $target->id,
            'university_id' => (int) $project->university_id,
            'scope_type'    => 'project',
            'scope_value'   => null,
            'project_id'    => (int) $project->id,
            'permissions'   => implode(',', $perms),
            'role'          => 'co',
            'added_by'      => $actorUserId,
            'note'          => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 255) : null,
        ]));

        $this->audit->record($actorUserId, 'supervisor.co_added', 'Project', (int) $project->id, null, [
            'co_supervisor_id' => (int) $target->id, 'permissions' => $perms, 'by_role' => $actorRole, 'assignment_id' => $assignmentId,
        ]);

        $title = $this->notifier->projectTitle($project);
        $this->notifier->toUser($project, (int) $target->user_id, true, 'project_supervision',
            'تمت إضافتك مشرفًا مشاركًا', '"' . $title . '"', 'supervision', 'high');
        $this->notifier->toTeam($project, 'project_supervision', 'انضمام مشرف مشارك لمشروعك',
            '"' . $title . '": ' . $target->full_name, 'overview', $actorUserId);

        return ['success' => true, 'message' => $locale === 'ar' ? 'تمت إضافة المشرف المشارك.' : 'Co-supervisor added.',
            'data' => ['assignment_id' => $assignmentId, 'permissions' => $perms]];
    }

    /**
     * تعديل صلاحيات مشرف مشارك.
     *
     * @param string[] $permissions
     * @param string[]|null $ceiling
     */
    public function updateCo(Project $project, int $assignmentId, array $permissions, int $actorUserId, string $actorRole, ?array $ceiling, string $locale = 'ar'): array
    {
        $row = $this->coRow($project, $assignmentId);
        if (!$row) {
            return $this->fail('not_found', 404, $locale, 'المشرف المشارك غير موجود.', 'Co-supervisor not found.');
        }

        $before = $row->permissions === null ? null : $this->parse($row->permissions);
        $perms = self::clampPermissions($permissions, $ceiling);
        $this->repo->updateAssignment($assignmentId, ['permissions' => implode(',', $perms)]);

        $this->audit->record($actorUserId, 'supervisor.co_permissions_updated', 'Project', (int) $project->id,
            ['co_supervisor_id' => (int) $row->supervisor_id, 'permissions' => $before],
            ['co_supervisor_id' => (int) $row->supervisor_id, 'permissions' => $perms, 'by_role' => $actorRole]);

        $sup = $this->supervisors->find((int) $row->supervisor_id);
        if ($sup && $sup->user_id) {
            $this->notifier->toUser($project, (int) $sup->user_id, true, 'project_supervision',
                'تم تعديل صلاحياتك على مشروع', '"' . $this->notifier->projectTitle($project) . '"', 'supervision');
        }

        return ['success' => true, 'message' => $locale === 'ar' ? 'تم تحديث صلاحيات المشرف المشارك.' : 'Co-supervisor permissions updated.', 'data' => ['permissions' => $perms]];
    }

    /** إزالة مشرف مشارك (بواسطة الأساسي/الجامعة) أو خروجه بنفسه ($left = true). */
    public function removeCo(Project $project, int $assignmentId, int $actorUserId, string $actorRole, bool $left = false, string $locale = 'ar'): array
    {
        $row = $this->coRow($project, $assignmentId);
        if (!$row) {
            return $this->fail('not_found', 404, $locale, 'المشرف المشارك غير موجود.', 'Co-supervisor not found.');
        }

        $this->repo->deleteAssignment($assignmentId);

        $this->audit->record($actorUserId, $left ? 'supervisor.co_left' : 'supervisor.co_removed', 'Project', (int) $project->id,
            ['co_supervisor_id' => (int) $row->supervisor_id, 'permissions' => $row->permissions === null ? null : $this->parse($row->permissions)],
            ['by_role' => $actorRole]);

        $sup = $this->supervisors->find((int) $row->supervisor_id);
        $title = $this->notifier->projectTitle($project);
        if ($sup && $sup->user_id && !$left) {
            $this->notifier->toUser($project, (int) $sup->user_id, true, 'project_supervision',
                'تمت إزالتك من الإشراف المشارك', '"' . $title . '"', 'overview');
        }
        $this->notifier->toTeam($project, 'project_supervision', $left ? 'مشرف مشارك غادر مشروعك' : 'إزالة مشرف مشارك من مشروعك',
            '"' . $title . '"' . ($sup ? ': ' . $sup->full_name : ''), 'overview', $actorUserId);

        return ['success' => true, 'message' => $locale === 'ar' ? 'تمت إزالة المشرف المشارك.' : 'Co-supervisor removed.'];
    }

    // ------------------------------------------------------------------ helpers

    private function coRow(Project $project, int $assignmentId): ?object
    {
        $row = $this->repo->assignmentWithSupervisor($assignmentId);
        if (!$row || $row->scope_type !== 'project' || (int) $row->project_id !== (int) $project->id || ($row->role ?? 'primary') !== 'co') {
            return null;
        }

        return $row;
    }

    /** @return string[] */
    private function effective(object $row): array
    {
        return $row->permissions === null ? $this->parse($row->global_permissions) : $this->parse($row->permissions);
    }

    /** @return string[] */
    private function parse($csv): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $csv))));
    }

    private function fail(string $code, int $status, string $locale, string $ar, string $en): array
    {
        return ['success' => false, 'code' => $code, 'status' => $status, 'message' => $locale === 'ar' ? $ar : $en];
    }
}
