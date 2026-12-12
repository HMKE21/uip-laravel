<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Repositories\SupervisionRepository;
use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use App\Services\SupervisionCapacityService;
use App\Services\SupervisionTransferService;
use App\Services\SupervisorAccessService;
use Illuminate\Http\Request;

/**
 * إدارة الإشراف من ناحية المشرف نفسه — /api/v1/supervisor/supervision* (الدفعة 6).
 *
 *   GET  /supervision                          حدّي الأقصى وأرقامي + مشاريعي كمشرف مشارك + آخر طلبات النقل.
 *   GET  /supervision/candidates               المشرفين النشطين الآخرين (للنقل/الإضافة) مع حدودهم.
 *   GET  /supervision/transfers                طلبات/عمليات النقل اللي بتخصني (من أو إلى) — status?, page?, per_page?
 *   POST /supervision/transfers                kind=student: student_user_id, to_supervisor_id, reason? — طلب نقل كل مشاريع طالب.
 *   POST /supervision/transfers/{id}/cancel    إلغاء طلبي وهو لسه معلّق.
 *
 * نقل مشروع واحد بيتطلب من صفحة المشروع نفسها (supervisor/projects/{id}/supervision/transfer).
 * طلب نقل طالب محتاج manage_supervision على الطالب نفسه (الدفعة 1). التنفيذ الفعلي دايمًا بموافقة الجامعة.
 * الحدود/القواعد/الإشعارات/الـ audit في الخدمات؛ الكنترولر بس بوابة + عرض.
 */
class SupervisorSupervisionApiController extends Controller
{
    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments,
        private SupervisorAccessService $access,
        private SupervisionRepository $repo,
        private SupervisionCapacityService $capacity,
        private SupervisionTransferService $transfers
    ) {
    }

    /** GET /api/v1/supervisor/supervision */
    public function overview(Request $request)
    {
        [$err, $supervisor, $userId] = $this->gate($request);
        if ($err) {
            return $err;
        }

        $coProjects = array_map(fn ($r) => [
            'assignment_id' => (int) $r->assignment_id,
            'project'       => [
                'id' => (int) $r->id, 'uuid' => $r->uuid, 'status' => $r->status,
                'title_ar' => $r->title_ar, 'title_en' => $r->title_en, 'owner_name' => $r->owner_name,
            ],
            'permissions'   => $r->permissions === null || $r->permissions === ''
                ? []
                : array_values(array_filter(array_map('trim', explode(',', (string) $r->permissions)))),
            'note'          => $r->note,
            'since'         => $r->since,
        ], $this->repo->coProjectsFor((int) $supervisor->id));

        $recent = $this->transfers->search((int) $supervisor->university_id, ['supervisor_id' => (int) $supervisor->id], 1, 10)['rows'];

        return $this->apiSuccess([
            'capacity'                => $this->capacity->summary($supervisor),
            'co_projects'             => $coProjects,
            'recent_transfers'        => $recent,
            'can_manage_supervision'  => $this->canManageSupervision($supervisor, $userId),
        ], 'Supervision overview retrieved successfully.');
    }

    /** GET /api/v1/supervisor/supervision/candidates */
    public function candidates(Request $request)
    {
        [$err, $supervisor] = $this->gate($request);
        if ($err) {
            return $err;
        }

        $rows = [];
        foreach ($this->repo->activeSupervisorsForUniversity((int) $supervisor->university_id, (int) $supervisor->id) as $c) {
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
            $rows[] = $row;
        }

        return $this->apiSuccess($rows, 'Supervisors retrieved successfully.');
    }

    /** GET /api/v1/supervisor/supervision/transfers */
    public function listTransfers(Request $request)
    {
        [$err, $supervisor] = $this->gate($request);
        if ($err) {
            return $err;
        }

        $page = max(1, (int) $request->input('page', 1));
        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $status = (string) $request->input('status', '');
        $filters = ['supervisor_id' => (int) $supervisor->id];
        if (in_array($status, ['requested', 'completed', 'rejected', 'cancelled'], true)) {
            $filters['status'] = $status;
        }

        $res = $this->transfers->search((int) $supervisor->university_id, $filters, $page, $perPage);

        return $this->apiSuccess($res['rows'], 'Transfers retrieved successfully.', 200, [
            'total'       => $res['total'],
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => max(1, (int) ceil($res['total'] / $perPage)),
        ]);
    }

    /** POST /api/v1/supervisor/supervision/transfers — طلب نقل طالب (kind=student). */
    public function requestStudentTransfer(Request $request)
    {
        [$err, $supervisor, $userId] = $this->gate($request);
        if ($err) {
            return $err;
        }

        $kind = (string) $request->input('kind', 'student');
        if ($kind !== 'student') {
            return $this->apiError('Validation failed.', ['kind' => 'Only "student" transfers can be requested here; request a project transfer from the project page.'], 422);
        }

        $studentUserId = (int) $request->input('student_user_id', 0);
        $toId = (int) $request->input('to_supervisor_id', 0);
        $errors = [];
        if ($studentUserId <= 0) {
            $errors['student_user_id'] = 'Required.';
        }
        if ($toId <= 0) {
            $errors['to_supervisor_id'] = 'Required.';
        }
        if ($errors) {
            return $this->apiError('Validation failed.', $errors, 422);
        }

        // المشرف لازم يكون عنده manage_supervision على الطالب ده نفسه (برا النطاق = [] = ممنوع).
        if (!$this->access->canOnStudent($userId, 'manage_supervision', $studentUserId)) {
            return $this->apiError('You do not have permission to manage supervision for this student.', null, 403);
        }

        $res = $this->transfers->request(
            $supervisor,
            $userId,
            'student',
            null,
            $studentUserId,
            $toId,
            $request->filled('reason') ? (string) $request->input('reason') : null,
            $this->locale($request)
        );

        return $this->respond($res, 201);
    }

    /** POST /api/v1/supervisor/supervision/transfers/{id}/cancel */
    public function cancel(Request $request, int $id)
    {
        [$err, $supervisor, $userId] = $this->gate($request);
        if ($err) {
            return $err;
        }

        $t = $this->repo->findTransfer($id, (int) $supervisor->university_id);
        if (!$t || (int) $t->from_supervisor_id !== (int) $supervisor->id) {
            return $this->apiError('Request not found.', null, 404);
        }

        return $this->respond($this->transfers->cancel($t, $userId, $this->locale($request)));
    }

    // ------------------------------------------------------------------ helpers

    /** @return array{0:mixed,1:mixed,2:int} [error, supervisor, userId] */
    private function gate(Request $request): array
    {
        $userId = (int) $request->attributes->get('uip_user_id');
        if ($request->attributes->get('uip_role') !== 'supervisor') {
            return [$this->apiError('Only supervisor accounts can access this page.', null, 403), null, $userId];
        }

        $supervisor = $this->supervisors->findActiveByUserId($userId);
        if (!$supervisor) {
            return [$this->apiError('Supervisor profile not found or inactive.', null, 404), null, $userId];
        }

        return [null, $supervisor, $userId];
    }

    /** هل عند المشرف manage_supervision على أي إسناد أساسي بتاعه (خاصة بالإسناد أو موروثة)؟ */
    private function canManageSupervision($supervisor, int $userId): bool
    {
        $global = $this->access->globalPermissions($userId);
        foreach ($this->assignments->forSupervisor((int) $supervisor->id) as $a) {
            if (($a->role ?? 'primary') === 'co') {
                continue;
            }
            $effective = $a->permissions === null
                ? $global
                : array_values(array_filter(array_map('trim', explode(',', (string) $a->permissions))));
            if (in_array('manage_supervision', $effective, true)) {
                return true;
            }
        }

        return false;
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
