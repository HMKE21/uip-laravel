<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesSupervisorProject;
use App\Http\Controllers\Controller;
use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use App\Services\SupervisionMeetingService;
use App\Services\SupervisorAccessService;
use Illuminate\Http\Request;

/**
 * اجتماعات الإشراف من ناحية المشرف — /api/v1/supervisor/projects/{id}/meetings* (الدفعة 4).
 * {id} هو uuid المشروع.
 *
 *   GET    /{id}/meetings                        القراءة: أي مشرف نشط في النطاق.
 *   POST   /{id}/meetings                        title, agenda?, starts_at (ISO)، duration_minutes?, mode (in_person|online), location?, meeting_url?
 *   PATCH  /{id}/meetings/{mid}                  تعديل اجتماع scheduled (تغيير الموعد بيصفّر ردود الفريق).
 *   DELETE /{id}/meetings/{mid}                  مسح (غير المنتهي).
 *   POST   /{id}/meetings/{mid}/cancel           reason?
 *   POST   /{id}/meetings/{mid}/complete         minutes?, action_items?, attendance?: {user_id: bool}
 *   PATCH  /{id}/meetings/{mid}/minutes          minutes?, action_items? — لاجتماع منتهي.
 *
 * الكتابة كلها محتاجة صلاحية manage_meetings على المشروع نفسه بعد فحص النطاق (الدفعة 1).
 * القواعد والإشعارات والـ audit في SupervisionMeetingService.
 */
class SupervisorProjectMeetingsApiController extends Controller
{
    use ResolvesSupervisorProject;

    private const FIELDS = ['title', 'agenda', 'starts_at', 'duration_minutes', 'mode', 'location', 'meeting_url'];

    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments,
        private SupervisorAccessService $access,
        private SupervisionMeetingService $meetings
    ) {
    }

    /** GET /api/v1/supervisor/projects/{id}/meetings */
    public function index(Request $request, string $id)
    {
        [$err, , , $project] = $this->requireScopedProject($request, $id);
        if ($err) {
            return $err;
        }
        $userId = $this->supervisorUserId($request);

        return $this->apiSuccess([
            'meetings'   => $this->meetings->listForProject((int) $project->id, $userId),
            'can_manage' => $this->access->canOnProject($userId, 'manage_meetings', (int) $project->id),
        ], 'Meetings retrieved successfully.');
    }

    /** POST /api/v1/supervisor/projects/{id}/meetings */
    public function store(Request $request, string $id)
    {
        [$err, $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $meeting = $this->meetings->create($project, $userId, $request->only(self::FIELDS));
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($meeting, 'Meeting scheduled.', 201);
    }

    /** PATCH /api/v1/supervisor/projects/{id}/meetings/{mid} */
    public function update(Request $request, string $id, int $mid)
    {
        [$err, $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $meeting = $this->meetings->update($project, $userId, $mid, $request->only(self::FIELDS));
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($meeting, 'Meeting updated.');
    }

    /** DELETE /api/v1/supervisor/projects/{id}/meetings/{mid} */
    public function destroy(Request $request, string $id, int $mid)
    {
        [$err, $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $this->meetings->delete($project, $userId, $mid);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess(null, 'Meeting deleted.');
    }

    /** POST /api/v1/supervisor/projects/{id}/meetings/{mid}/cancel */
    public function cancel(Request $request, string $id, int $mid)
    {
        [$err, $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $meeting = $this->meetings->cancel($project, $userId, $mid, $request->filled('reason') ? (string) $request->input('reason') : null);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($meeting, 'Meeting cancelled.');
    }

    /** POST /api/v1/supervisor/projects/{id}/meetings/{mid}/complete */
    public function complete(Request $request, string $id, int $mid)
    {
        [$err, $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $meeting = $this->meetings->complete(
                $project,
                $userId,
                $mid,
                $request->filled('minutes') ? (string) $request->input('minutes') : null,
                $request->filled('action_items') ? (string) $request->input('action_items') : null,
                (array) $request->input('attendance', [])
            );
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($meeting, 'Meeting completed.');
    }

    /** PATCH /api/v1/supervisor/projects/{id}/meetings/{mid}/minutes */
    public function minutes(Request $request, string $id, int $mid)
    {
        [$err, $project, $userId] = $this->writeGate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $meeting = $this->meetings->updateMinutes(
                $project,
                $userId,
                $mid,
                $request->filled('minutes') ? (string) $request->input('minutes') : null,
                $request->filled('action_items') ? (string) $request->input('action_items') : null
            );
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($meeting, 'Minutes updated.');
    }

    /**
     * نطاق + صلاحية manage_meetings على المشروع.
     * @return array{0:mixed,1:mixed,2:int}
     */
    private function writeGate(Request $request, string $uuid): array
    {
        [$err, , , $project] = $this->requireScopedProject($request, $uuid);
        $userId = $this->supervisorUserId($request);
        if ($err) {
            return [$err, null, $userId];
        }
        if (!$this->access->canOnProject($userId, 'manage_meetings', (int) $project->id)) {
            return [$this->apiError('You do not have permission to manage meetings on this project.', null, 403), null, $userId];
        }

        return [null, $project, $userId];
    }

    private function fail(\RuntimeException $e)
    {
        $status = in_array($e->getCode(), [403, 404, 422], true) ? $e->getCode() : 422;

        return $this->apiError($e->getMessage(), null, $status);
    }
}
