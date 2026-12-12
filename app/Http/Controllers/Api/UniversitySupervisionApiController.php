<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Repositories\SupervisionRepository;
use App\Repositories\SupervisorRepository;
use App\Repositories\UniversityRepository;
use App\Services\SupervisionCapacityService;
use App\Services\SupervisionTeamService;
use App\Services\SupervisionTransferService;
use App\Services\SupervisorManagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * إدارة الإشراف من ناحية الجامعة — /api/v1/university/supervision* (الدفعة 6). Role جامعة بس.
 *
 *   GET    /overview                              المشرفين + حدودهم وأرقامهم + طلبات النقل المعلّقة (search, page, per_page).
 *   PATCH  /supervisors/{id}/max-projects         max_projects: int|null — الحد الأقصى للمشاريع الشغالة (null = من غير حد).
 *   GET    /projects/{uuid}                       فريق الإشراف على مشروع (أساسي + مشاركين) + المرشحين.
 *   POST   /projects/{uuid}/co                    supervisor_id, permissions?, note? — إضافة مشرف مشارك.
 *   PATCH  /projects/{uuid}/co/{aid}              permissions[] — تعديل صلاحيات مشرف مشارك.
 *   DELETE /projects/{uuid}/co/{aid}              إزالة مشرف مشارك.
 *   GET    /transfers                             status?, kind?, supervisor_id?, page?, per_page?
 *   POST   /transfers                             تنفيذ نقل فوري: kind=project|student|scope|all, from_supervisor_id, to_supervisor_id,
 *                                                 project_id (uuid) | student_user_id | assignment_id, reason?, force?
 *   POST   /transfers/{id}/approve                note?, force? — موافقة على طلب مشرف (= تنفيذه).
 *   POST   /transfers/{id}/reject                 note?
 *
 * university_id بيتحل دايمًا من uip_user_id (عمره ما بيجي من العميل). الجامعة هي الوحيدة اللي تقدر تتخطى
 * الحد الأقصى للمشاريع بـ force=true، وهي الوحيدة اللي تنقل نطاقات كاملة (scope/all).
 * القواعد والإشعارات والـ audit في SupervisionTeamService / SupervisionTransferService.
 */
class UniversitySupervisionApiController extends Controller
{
    use Paginates;

    public function __construct(
        private UniversityRepository $universities,
        private SupervisorRepository $supervisors,
        private SupervisionRepository $repo,
        private SupervisionCapacityService $capacity,
        private SupervisionTeamService $team,
        private SupervisionTransferService $transfers,
        private SupervisorManagementService $management
    ) {
    }

    // ------------------------------------------------------------------ overview + limits

    /** GET /api/v1/university/supervision/overview */
    public function overview(Request $request)
    {
        [$err, $university] = $this->gate($request);
        if ($err) {
            return $err;
        }

        [$page, $perPage] = $this->pageParams($request);
        $res = $this->supervisors->paginateForUniversity($university->id, $this->searchTerm($request), $page, $perPage);

        $pending = [];
        foreach (DB::table('supervisor_transfers')
            ->where('university_id', $university->id)->where('status', 'requested')
            ->get(['from_supervisor_id', 'to_supervisor_id']) as $t) {
            $pending[(int) $t->from_supervisor_id] = ($pending[(int) $t->from_supervisor_id] ?? 0) + 1;
            $pending[(int) $t->to_supervisor_id] = ($pending[(int) $t->to_supervisor_id] ?? 0) + 1;
        }

        $rows = array_map(fn ($s) => [
            'id'                => (int) $s->id,
            'user_id'           => $s->user_id !== null ? (int) $s->user_id : null,
            'name'              => $s->full_name,
            'email'             => $s->email,
            'title'             => $s->title,
            'department'        => $s->department,
            'status'            => $s->status,
            'capacity'          => $this->capacity->summary($s),
            'pending_transfers' => $pending[(int) $s->id] ?? 0,
        ], $res['rows']);

        return $this->apiSuccess($rows, 'Supervision overview retrieved successfully.', 200, $this->meta($page, $perPage, $res['total']));
    }

    /** PATCH /api/v1/university/supervision/supervisors/{id}/max-projects */
    public function setMaxProjects(Request $request, int $id)
    {
        [$err, $university, $userId] = $this->gate($request);
        if ($err) {
            return $err;
        }

        if (!$request->has('max_projects')) {
            return $this->apiError('Validation failed.', ['max_projects' => 'Required (a number, or null for no limit).'], 422);
        }
        $raw = $request->input('max_projects');
        if ($raw === '' || $raw === null) {
            $max = null;
        } elseif (is_numeric($raw) && (int) $raw == $raw) {
            $max = (int) $raw;
        } else {
            return $this->apiError('Validation failed.', ['max_projects' => 'Must be a whole number or null.'], 422);
        }

        return $this->respond($this->management->setMaxProjects($id, $university->id, $userId, $max, $this->locale($request)));
    }

    // ------------------------------------------------------------------ project team

    /** GET /api/v1/university/supervision/projects/{uuid} */
    public function projectTeam(Request $request, string $uuid)
    {
        [$err, $university] = $this->gate($request);
        if ($err) {
            return $err;
        }
        $project = $this->project($uuid, (int) $university->id);
        if (!$project) {
            return $this->apiError('Project not found.', null, 404);
        }

        $team = $this->team->team($project);
        $inTeam = array_flip(array_map(fn ($m) => (int) $m['supervisor_id'], $team['members']));

        $candidates = [];
        foreach ($this->repo->activeSupervisorsForUniversity((int) $university->id) as $c) {
            if (isset($inTeam[(int) $c->id])) {
                continue;
            }
            $row = [
                'id'           => (int) $c->id,
                'name'         => $c->full_name,
                'title'        => $c->title,
                'department'   => $c->department,
                'max_projects' => $c->max_projects !== null ? (int) $c->max_projects : null,
            ];
            if ($c->max_projects !== null) {
                $sup = $this->supervisors->find((int) $c->id);
                if ($sup) {
                    $s = $this->capacity->summary($sup);
                    $row['active_projects'] = $s['active_projects'];
                    $row['at_capacity'] = $s['at_capacity'];
                }
            }
            $candidates[] = $row;
        }

        $catalog = [];
        foreach (SupervisorManagementService::PERMISSIONS as $key => $labels) {
            if (!in_array($key, SupervisionTeamService::CO_FORBIDDEN_PERMISSIONS, true)) {
                $catalog[] = ['key' => $key, 'en' => $labels['en'], 'ar' => $labels['ar']];
            }
        }

        return $this->apiSuccess([
            'project'                => [
                'id' => (int) $project->id, 'uuid' => $project->uuid, 'status' => $project->status,
                'title_ar' => $project->title_ar, 'title_en' => $project->title_en,
            ],
            'team'                   => $team['members'],
            'primary_count'          => $team['primary_count'],
            'co_count'               => $team['co_count'],
            'max_co'                 => $team['max_co'],
            'assignable_permissions' => $catalog,
            'default_co_permissions' => SupervisionTeamService::CO_DEFAULT_PERMISSIONS,
            'candidates'             => $candidates,
            'pending_transfers'      => $this->transfers->search((int) $university->id, ['project_id' => (int) $project->id, 'status' => 'requested'], 1, 20)['rows'],
        ], 'Supervision team retrieved successfully.');
    }

    /** POST /api/v1/university/supervision/projects/{uuid}/co */
    public function addCo(Request $request, string $uuid)
    {
        [$err, $university, $userId] = $this->gate($request);
        if ($err) {
            return $err;
        }
        $project = $this->project($uuid, (int) $university->id);
        if (!$project) {
            return $this->apiError('Project not found.', null, 404);
        }

        $targetId = (int) $request->input('supervisor_id', 0);
        if ($targetId <= 0) {
            return $this->apiError('Validation failed.', ['supervisor_id' => 'Required.'], 422);
        }
        $raw = $request->input('permissions');
        if ($raw !== null && !is_array($raw)) {
            return $this->apiError('Validation failed.', ['permissions' => 'Must be a list or null.'], 422);
        }

        $target = $this->supervisors->findOwned($targetId, (int) $university->id);
        if (!$target) {
            return $this->apiError('Supervisor not found.', null, 404);
        }

        return $this->respond($this->team->addCo(
            $project,
            $target,
            $raw === null ? null : array_map('strval', $raw),
            $request->filled('note') ? (string) $request->input('note') : null,
            $userId,
            'university',
            null, // الجامعة من غير سقف صلاحيات
            $this->locale($request)
        ), 201);
    }

    /** PATCH /api/v1/university/supervision/projects/{uuid}/co/{aid} */
    public function updateCo(Request $request, string $uuid, int $aid)
    {
        [$err, $university, $userId] = $this->gate($request);
        if ($err) {
            return $err;
        }
        $project = $this->project($uuid, (int) $university->id);
        if (!$project) {
            return $this->apiError('Project not found.', null, 404);
        }

        $raw = $request->input('permissions');
        if (!is_array($raw)) {
            return $this->apiError('Validation failed.', ['permissions' => 'Must be a list.'], 422);
        }

        return $this->respond($this->team->updateCo($project, $aid, array_map('strval', $raw), $userId, 'university', null, $this->locale($request)));
    }

    /** DELETE /api/v1/university/supervision/projects/{uuid}/co/{aid} */
    public function removeCo(Request $request, string $uuid, int $aid)
    {
        [$err, $university, $userId] = $this->gate($request);
        if ($err) {
            return $err;
        }
        $project = $this->project($uuid, (int) $university->id);
        if (!$project) {
            return $this->apiError('Project not found.', null, 404);
        }

        return $this->respond($this->team->removeCo($project, $aid, $userId, 'university', false, $this->locale($request)));
    }

    // ------------------------------------------------------------------ transfers

    /** GET /api/v1/university/supervision/transfers */
    public function listTransfers(Request $request)
    {
        [$err, $university] = $this->gate($request);
        if ($err) {
            return $err;
        }

        $page = max(1, (int) $request->input('page', 1));
        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));

        $filters = [];
        $status = (string) $request->input('status', '');
        if (in_array($status, ['requested', 'completed', 'rejected', 'cancelled'], true)) {
            $filters['status'] = $status;
        }
        $kind = (string) $request->input('kind', '');
        if (in_array($kind, ['project', 'student', 'scope', 'all'], true)) {
            $filters['kind'] = $kind;
        }
        if ((int) $request->input('supervisor_id', 0) > 0) {
            $filters['supervisor_id'] = (int) $request->input('supervisor_id');
        }

        $res = $this->transfers->search((int) $university->id, $filters, $page, $perPage);

        $pendingCount = (int) DB::table('supervisor_transfers')->where('university_id', $university->id)->where('status', 'requested')->count();

        return $this->apiSuccess($res['rows'], 'Transfers retrieved successfully.', 200, [
            'total'         => $res['total'],
            'page'          => $page,
            'per_page'      => $perPage,
            'total_pages'   => max(1, (int) ceil($res['total'] / $perPage)),
            'pending_count' => $pendingCount,
        ]);
    }

    /** POST /api/v1/university/supervision/transfers — تنفيذ فوري. */
    public function execute(Request $request)
    {
        [$err, $university, $userId] = $this->gate($request);
        if ($err) {
            return $err;
        }

        $kind = (string) $request->input('kind', '');
        if (!in_array($kind, ['project', 'student', 'scope', 'all'], true)) {
            return $this->apiError('Validation failed.', ['kind' => 'Must be one of: project, student, scope, all.'], 422);
        }

        $fromId = (int) $request->input('from_supervisor_id', 0);
        $toId = (int) $request->input('to_supervisor_id', 0);
        $errors = [];
        if ($fromId <= 0) {
            $errors['from_supervisor_id'] = 'Required.';
        }
        if ($toId <= 0) {
            $errors['to_supervisor_id'] = 'Required.';
        }
        if ($errors) {
            return $this->apiError('Validation failed.', $errors, 422);
        }

        $spec = [
            'kind'               => $kind,
            'from_supervisor_id' => $fromId,
            'to_supervisor_id'   => $toId,
            'reason'             => $request->filled('reason') ? (string) $request->input('reason') : null,
        ];

        if ($kind === 'project') {
            $project = $this->project((string) $request->input('project_id', ''), (int) $university->id);
            if (!$project) {
                return $this->apiError('Project not found.', ['project_id' => 'Project uuid is required.'], 404);
            }
            $spec['project'] = $project;
        } elseif ($kind === 'student') {
            $studentUserId = (int) $request->input('student_user_id', 0);
            $exists = $studentUserId > 0 && DB::table('students')
                ->where('user_id', $studentUserId)->where('university_id', $university->id)->exists();
            if (!$exists) {
                return $this->apiError('Student not found.', ['student_user_id' => 'A student of your university is required.'], 404);
            }
            $spec['student_user_id'] = $studentUserId;
        } elseif ($kind === 'scope') {
            $assignmentId = (int) $request->input('assignment_id', 0);
            $row = $assignmentId > 0 ? $this->repo->assignmentWithSupervisor($assignmentId) : null;
            if (!$row || (int) $row->supervisor_university_id !== (int) $university->id) {
                return $this->apiError('Assignment not found.', ['assignment_id' => 'A valid assignment is required.'], 404);
            }
            $spec['assignment_id'] = $assignmentId;
        }

        return $this->respond($this->transfers->execute(
            (int) $university->id,
            $userId,
            $spec,
            $request->boolean('force'),
            $this->locale($request)
        ), 201);
    }

    /** POST /api/v1/university/supervision/transfers/{id}/approve */
    public function approve(Request $request, int $id)
    {
        [$err, $university, $userId] = $this->gate($request);
        if ($err) {
            return $err;
        }

        $t = $this->repo->findTransfer($id, (int) $university->id);
        if (!$t) {
            return $this->apiError('Request not found.', null, 404);
        }

        return $this->respond($this->transfers->approve(
            $t,
            $userId,
            $request->filled('note') ? (string) $request->input('note') : null,
            $request->boolean('force'),
            $this->locale($request)
        ));
    }

    /** POST /api/v1/university/supervision/transfers/{id}/reject */
    public function reject(Request $request, int $id)
    {
        [$err, $university, $userId] = $this->gate($request);
        if ($err) {
            return $err;
        }

        $t = $this->repo->findTransfer($id, (int) $university->id);
        if (!$t) {
            return $this->apiError('Request not found.', null, 404);
        }

        return $this->respond($this->transfers->reject(
            $t,
            $userId,
            $request->filled('note') ? (string) $request->input('note') : null,
            $this->locale($request)
        ));
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{0:mixed,1:mixed,2:int} [error, university, userId] */
    private function gate(Request $request): array
    {
        $userId = (int) $request->attributes->get('uip_user_id');
        if ($request->attributes->get('uip_role') !== 'university') {
            return [$this->apiError('Only university accounts can manage supervision.', null, 403), null, $userId];
        }

        return [null, $this->universities->getOrCreate($userId), $userId];
    }

    private function project(string $uuid, int $universityId): ?Project
    {
        if (!preg_match('/^[0-9a-fA-F-]{36}$/', $uuid)) {
            return null;
        }

        return Project::where('uuid', $uuid)->where('university_id', $universityId)->first();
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
