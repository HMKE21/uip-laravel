<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesSupervisorProject;
use App\Http\Controllers\Controller;
use App\Repositories\SupervisionRepository;
use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use App\Services\SupervisionCapacityService;
use App\Services\SupervisionTeamService;
use App\Services\SupervisionTransferService;
use App\Services\SupervisorAccessService;
use App\Services\SupervisorManagementService;
use Illuminate\Http\Request;

/**
 * فريق الإشراف على مشروع من ناحية المشرف — /api/v1/supervisor/projects/{id}/supervision* (الدفعة 6).
 * {id} هو uuid المشروع.
 *
 *   GET    /{id}/supervision                 الفريق (أساسي + مشاركين) + صلاحياتي + المرشحين + طلبات النقل المعلّقة.
 *   POST   /{id}/supervision/co              supervisor_id, permissions?: string[], note? — إضافة مشرف مشارك.
 *   PATCH  /{id}/supervision/co/{aid}        permissions: string[] — تعديل صلاحيات مشرف مشارك.
 *   DELETE /{id}/supervision/co/{aid}        إزالة مشرف مشارك.
 *   POST   /{id}/supervision/leave           المشرف المشارك بيخرج من المشروع بنفسه.
 *   POST   /{id}/supervision/transfer        to_supervisor_id, reason? — طلب نقل المشروع (بانتظار موافقة الجامعة).
 *
 * القراءة: أي مشرف نشط في النطاق. الكتابة (إضافة/تعديل/إزالة/نقل): صلاحية manage_supervision على المشروع نفسه
 * بعد فحص النطاق (الدفعة 1). المشرف المشارك مبياخدش manage_supervision أبدًا، فمبيديرش الفريق.
 * صلاحيات المشرف المشارك الجديد مقيّدة بصلاحيات الفاعل نفسه على المشروع (منع تصعيد الصلاحيات).
 * القواعد والإشعارات والـ audit في SupervisionTeamService / SupervisionTransferService.
 */
class SupervisorProjectSupervisionApiController extends Controller
{
    use ResolvesSupervisorProject;

    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments,
        private SupervisorAccessService $access,
        private SupervisionTeamService $team,
        private SupervisionTransferService $transfers,
        private SupervisionRepository $repo,
        private SupervisionCapacityService $capacity
    ) {
    }

    /** GET /api/v1/supervisor/projects/{id}/supervision */
    public function show(Request $request, string $id)
    {
        [$err, $supervisor, , $project] = $this->requireScopedProject($request, $id);
        if ($err) {
            return $err;
        }

        $userId = $this->supervisorUserId($request);
        $perms = $this->access->forProject($userId, (int) $project->id);
        $canManage = in_array('manage_supervision', $perms, true);

        $team = $this->team->team($project);
        $me = SupervisionTeamService::memberOf($team['members'], (int) $supervisor->id);

        $members = array_map(function (array $m) use ($supervisor, $canManage) {
            $m['is_me'] = (int) $m['supervisor_id'] === (int) $supervisor->id;
            $m['can_edit'] = $canManage && $m['role'] === 'co' && $m['assignment_id'] !== null;

            return $m;
        }, $team['members']);

        $candidates = [];
        if ($canManage) {
            $inTeam = array_flip(array_map(fn ($m) => (int) $m['supervisor_id'], $team['members']));
            foreach ($this->repo->activeSupervisorsForUniversity((int) $supervisor->university_id) as $c) {
                if (isset($inTeam[(int) $c->id])) {
                    continue;
                }
                $candidates[] = $this->presentCandidate($c);
            }
        }

        $pending = $this->transfers->search((int) $supervisor->university_id, [
            'project_id' => (int) $project->id,
            'status'     => 'requested',
        ], 1, 20)['rows'];

        return $this->apiSuccess([
            'team'                   => $members,
            'primary_count'          => $team['primary_count'],
            'co_count'               => $team['co_count'],
            'max_co'                 => $team['max_co'],
            'me'                     => [
                'supervisor_id' => (int) $supervisor->id,
                'role'          => $me['role'] ?? null,
                'permissions'   => array_values($perms),
                'can_leave'     => ($me['role'] ?? null) === 'co' && ($me['assignment_id'] ?? null) !== null,
            ],
            'can_manage'             => $canManage,
            'assignable_permissions' => $this->assignableCatalog($perms),
            'default_co_permissions' => SupervisionTeamService::CO_DEFAULT_PERMISSIONS,
            'candidates'             => $candidates,
            'pending_transfers'      => $pending,
        ], 'Supervision team retrieved successfully.');
    }

    /** POST /api/v1/supervisor/projects/{id}/supervision/co */
    public function addCo(Request $request, string $id)
    {
        [$err, $supervisor, $project, $userId, $perms] = $this->manageGate($request, $id);
        if ($err) {
            return $err;
        }

        $targetId = (int) $request->input('supervisor_id', 0);
        if ($targetId <= 0) {
            return $this->apiError('Validation failed.', ['supervisor_id' => 'Required.'], 422);
        }
        $raw = $request->input('permissions');
        if ($raw !== null && !is_array($raw)) {
            return $this->apiError('Validation failed.', ['permissions' => 'Must be a list or null.'], 422);
        }

        $target = $this->supervisors->findOwned($targetId, (int) $supervisor->university_id);
        if (!$target) {
            return $this->apiError('Supervisor not found.', null, 404);
        }

        $res = $this->team->addCo(
            $project,
            $target,
            $raw === null ? null : array_map('strval', $raw),
            $request->filled('note') ? (string) $request->input('note') : null,
            $userId,
            'supervisor',
            $perms,
            $this->locale($request)
        );

        return $this->respond($res, 201);
    }

    /** PATCH /api/v1/supervisor/projects/{id}/supervision/co/{aid} */
    public function updateCo(Request $request, string $id, int $aid)
    {
        [$err, , $project, $userId, $perms] = $this->manageGate($request, $id);
        if ($err) {
            return $err;
        }

        $raw = $request->input('permissions');
        if (!is_array($raw)) {
            return $this->apiError('Validation failed.', ['permissions' => 'Must be a list.'], 422);
        }

        $res = $this->team->updateCo($project, $aid, array_map('strval', $raw), $userId, 'supervisor', $perms, $this->locale($request));

        return $this->respond($res);
    }

    /** DELETE /api/v1/supervisor/projects/{id}/supervision/co/{aid} */
    public function removeCo(Request $request, string $id, int $aid)
    {
        [$err, , $project, $userId] = $this->manageGate($request, $id);
        if ($err) {
            return $err;
        }

        return $this->respond($this->team->removeCo($project, $aid, $userId, 'supervisor', false, $this->locale($request)));
    }

    /** POST /api/v1/supervisor/projects/{id}/supervision/leave — المشارك بيخرج بنفسه. */
    public function leave(Request $request, string $id)
    {
        [$err, $supervisor, , $project] = $this->requireScopedProject($request, $id);
        if ($err) {
            return $err;
        }

        $row = $this->repo->projectAssignment((int) $project->id, (int) $supervisor->id);
        if (!$row || ($row->role ?? 'primary') !== 'co') {
            return $this->apiError('You are not a co-supervisor on this project.', null, 404);
        }

        return $this->respond($this->team->removeCo(
            $project,
            (int) $row->id,
            $this->supervisorUserId($request),
            'supervisor',
            true,
            $this->locale($request)
        ));
    }

    /** POST /api/v1/supervisor/projects/{id}/supervision/transfer */
    public function requestTransfer(Request $request, string $id)
    {
        [$err, $supervisor, $project, $userId] = $this->manageGate($request, $id);
        if ($err) {
            return $err;
        }

        $toId = (int) $request->input('to_supervisor_id', 0);
        if ($toId <= 0) {
            return $this->apiError('Validation failed.', ['to_supervisor_id' => 'Required.'], 422);
        }

        $res = $this->transfers->request(
            $supervisor,
            $userId,
            'project',
            $project,
            null,
            $toId,
            $request->filled('reason') ? (string) $request->input('reason') : null,
            $this->locale($request)
        );

        return $this->respond($res, 201);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * نطاق + صلاحية manage_supervision على المشروع.
     *
     * @return array{0:mixed,1:mixed,2:mixed,3:int,4:string[]} [error, supervisor, project, userId, actorPermissions]
     */
    private function manageGate(Request $request, string $uuid): array
    {
        [$err, $supervisor, , $project] = $this->requireScopedProject($request, $uuid);
        $userId = $this->supervisorUserId($request);
        if ($err) {
            return [$err, null, null, $userId, []];
        }

        $perms = $this->access->forProject($userId, (int) $project->id);
        if (!in_array('manage_supervision', $perms, true)) {
            return [$this->apiError('You do not have permission to manage supervision on this project.', null, 403), null, null, $userId, []];
        }

        return [null, $supervisor, $project, $userId, $perms];
    }

    /**
     * الصلاحيات اللي ينفع تتمنح لمشرف مشارك بالنسبة للفاعل (من الكتالوج، من غير الممنوعة، ومقيّدة بصلاحيات الفاعل).
     *
     * @param string[] $actorPermissions
     * @return array<int,array{key:string,en:string,ar:string}>
     */
    private function assignableCatalog(array $actorPermissions): array
    {
        $out = [];
        foreach (SupervisorManagementService::PERMISSIONS as $key => $labels) {
            if (in_array($key, SupervisionTeamService::CO_FORBIDDEN_PERMISSIONS, true)) {
                continue;
            }
            if (!in_array($key, $actorPermissions, true)) {
                continue;
            }
            $out[] = ['key' => $key, 'en' => $labels['en'], 'ar' => $labels['ar']];
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function presentCandidate(object $c): array
    {
        $out = [
            'id'           => (int) $c->id,
            'name'         => $c->full_name,
            'title'        => $c->title,
            'department'   => $c->department,
            'max_projects' => $c->max_projects !== null ? (int) $c->max_projects : null,
        ];

        // الأرقام الفعلية بتتحسب بس لمن عنده حد أقصى (غير كده مفيش حاجة تتعرض).
        if ($c->max_projects !== null) {
            $sup = $this->supervisors->find((int) $c->id);
            if ($sup) {
                $s = $this->capacity->summary($sup);
                $out['active_projects'] = $s['active_projects'];
                $out['at_capacity'] = $s['at_capacity'];
            }
        }

        return $out;
    }

    private function locale(Request $request): string
    {
        return (string) $request->input('locale', 'ar') === 'en' ? 'en' : 'ar';
    }

    /** @param array{success:bool,message:string,status?:int,code?:string,data?:array} $res */
    private function respond(array $res, int $okStatus = 200)
    {
        if ($res['success']) {
            return $this->apiSuccess($res['data'] ?? null, $res['message'], $okStatus);
        }

        return $this->apiError($res['message'], isset($res['code']) ? ['code' => $res['code']] : null, (int) ($res['status'] ?? 422));
    }
}
