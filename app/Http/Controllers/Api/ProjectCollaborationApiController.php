<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\PeopleSearchService;
use App\Services\ProjectPermissionService;
use App\Services\ProjectTaskService;
use App\Services\ResearchProjectService;
use Illuminate\Http\Request;

/**
 * تعاون فريق المشروع: صلاحياتي، المهام، تعليقات المهام، مسؤوليات/صلاحيات الأعضاء، وبحث الأشخاص.
 * كل المسارات تحت /api/v1/projects (middleware uip.auth). {id} = uuid المشروع.
 */
class ProjectCollaborationApiController extends Controller
{
    public function __construct(
        private ResearchProjectService $projects,
        private ProjectPermissionService $permissions,
        private ProjectTaskService $tasks,
        private PeopleSearchService $people
    ) {
    }

    // -- بحث الأشخاص (قبل وبعد إنشاء المشروع) ---------------------------------------

    /** GET /projects/people/search?q=&kind=student|doctor|ta&faculty_id=&department_id=&academic_year=&project_uuid= */
    public function searchPeople(Request $request)
    {
        $rows = $this->people->search((int) $request->attributes->get('uip_user_id'), [
            'q'             => (string) $request->input('q', ''),
            'kind'          => (string) $request->input('kind', ''),
            'faculty_id'    => (int) $request->input('faculty_id', 0),
            'department_id' => (int) $request->input('department_id', 0),
            'academic_year' => (int) $request->input('academic_year', 0),
            'project_uuid'  => (string) $request->input('project_uuid', ''),
            'limit'         => (int) $request->input('limit', 15),
        ]);
        return $this->apiSuccess($rows, 'People retrieved successfully.');
    }

    /** GET /projects/people/filters — الكليات والأقسام لفلاتر البحث. */
    public function peopleFilters(Request $request)
    {
        $uni = $this->people->universityFor((int) $request->attributes->get('uip_user_id'), (string) $request->input('project_uuid', '') ?: null);
        return $this->apiSuccess($uni ? $this->people->filterOptions($uni) : ['faculties' => [], 'departments' => [], 'kinds' => ['student', 'doctor', 'ta']], 'Filters retrieved successfully.');
    }

    // -- صلاحياتي --------------------------------------------------------------------

    /** GET /projects/{id}/my-access — دوري وإيه اللي أقدر أعمله على المشروع. */
    public function myAccess(Request $request, $id)
    {
        $project = $this->accessible($request, $id);
        if (!$project instanceof Project) {
            return $project;
        }
        $info = $this->permissions->forUser($project, $this->uid($request));
        return $this->apiSuccess([
            'role' => $info['role'], 'member_id' => $info['member_id'], 'abilities' => $info['abilities'],
            'grantable' => ProjectPermissionService::GRANTABLE,
        ], 'Access retrieved successfully.');
    }

    /** PATCH /projects/{id}/team/{memberId}/access {duties?, permissions?} */
    public function updateMemberAccess(Request $request, $id, $memberId)
    {
        $project = $this->accessible($request, $id);
        if (!$project instanceof Project) {
            return $project;
        }
        try {
            $member = $this->permissions->updateMember(
                $project, $this->uid($request), (int) $memberId,
                $request->has('duties') ? (string) $request->input('duties') : null,
                $request->has('permissions') ? (array) $request->input('permissions') : null
            );
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }
        return $this->apiSuccess($member->toRowArray(), 'Member updated successfully.');
    }

    // -- المهام ----------------------------------------------------------------------

    public function tasks(Request $request, $id)
    {
        return $this->runReadable($request, $id, fn (Project $p, int $u, bool $rev) => $this->tasks->list($p, $u, $rev), 'Tasks retrieved successfully.');
    }

    public function storeTask(Request $request, $id)
    {
        return $this->run($request, $id, fn (Project $p, int $u) => $this->tasks->create($p, $u, $request->all()), 'Task created successfully.', 201);
    }

    public function updateTask(Request $request, $id, $taskId)
    {
        return $this->run($request, $id, fn (Project $p, int $u) => $this->tasks->update($p, $u, (int) $taskId, $request->all()), 'Task updated successfully.');
    }

    public function destroyTask(Request $request, $id, $taskId)
    {
        return $this->run($request, $id, function (Project $p, int $u) use ($taskId) {
            $this->tasks->delete($p, $u, (int) $taskId);
            return null;
        }, 'Task deleted successfully.');
    }

    public function taskComments(Request $request, $id, $taskId)
    {
        return $this->runReadable($request, $id, fn (Project $p, int $u, bool $rev) => $this->tasks->comments($p, $u, (int) $taskId, $rev), 'Comments retrieved successfully.');
    }

    public function addTaskComment(Request $request, $id, $taskId)
    {
        return $this->run($request, $id, fn (Project $p, int $u) => $this->tasks->addComment($p, $u, (int) $taskId, (string) $request->input('body', '')), 'Comment added successfully.', 201);
    }

    // -- helpers ---------------------------------------------------------------------

    private function uid(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    /** @return Project|\Illuminate\Http\JsonResponse */
    private function accessible(Request $request, $uuid)
    {
        $project = $this->projects->findAccessible((string) $uuid, $this->uid($request));
        return $project ?? $this->apiError('Project not found.', null, 404);
    }

    private function run(Request $request, $id, callable $fn, string $message, int $status = 200)
    {
        $project = $this->accessible($request, $id);
        if (!$project instanceof Project) {
            return $project;
        }
        try {
            $data = $fn($project, $this->uid($request));
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }
        return $this->apiSuccess($data, $message, $status);
    }

    /**
     * قراءة بس: عضو الفريق/المالك زي الأول، أو مراجع (دكتور مربوط، كلية، جامعة، أدمن) بنفس نطاقه على المشروع.
     * المراجع مبيكتبش هنا — الكتابة (إنشاء/تعديل/تعليق) لسه عن طريق run() للأعضاء بس.
     */
    private function runReadable(Request $request, $id, callable $fn, string $message)
    {
        $uid = $this->uid($request);
        $project = $this->projects->findAccessible((string) $id, $uid);
        $reviewer = false;
        if (!$project) {
            $candidate = Project::where('uuid', (string) $id)->first();
            if ($candidate && $this->permissions->isReviewer($candidate, $uid, (string) $request->attributes->get('uip_role'))) {
                $project = $candidate;
                $reviewer = true;
            }
        }
        if (!$project) {
            return $this->apiError('Project not found.', null, 404);
        }
        try {
            $data = $fn($project, $uid, $reviewer);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }
        return $this->apiSuccess($data, $message);
    }

    private function fail(\RuntimeException $e)
    {
        $code = in_array($e->getCode(), [403, 404, 422], true) ? $e->getCode() : 422;
        return $this->apiError($e->getMessage(), null, $code);
    }
}
