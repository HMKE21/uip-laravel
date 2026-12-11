<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesSupervisorStudent;
use App\Http\Controllers\Controller;
use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use App\Services\SupervisorAccessService;
use App\Services\SupervisorStudentNoteService;
use Illuminate\Http\Request;

/**
 * ملاحظات المشرف الخاصة على طالب — /api/v1/supervisor/students/{id}/notes* (الدفعة 3).
 * {id} هو students.id. الملاحظات داخلية بين المشرفين اللي نطاقهم بيغطي الطالب،
 * عمرها ما بتظهر للطالب ولا للفريق ومفيش إشعار ليها.
 *
 *   GET    /{id}/notes                  القراءة: أي مشرف نطاقه بيغطي الطالب (بصلاحية view_student_details).
 *   POST   /{id}/notes                  body, pinned?
 *   PATCH  /{id}/notes/{noteId}         تعديل نص ملاحظته هو بس.
 *   POST   /{id}/notes/{noteId}/pin     تثبيت (أقصى SupervisorStudentNoteService::MAX_PINNED) — كاتبها بس.
 *   POST   /{id}/notes/{noteId}/unpin   إلغاء التثبيت — كاتبها بس.
 *   DELETE /{id}/notes/{noteId}         مسح ملاحظته هو بس.
 *
 * البوابة: النطاق + view_students (ResolvesSupervisorStudent) ثم view_student_details على الطالب
 * ده (القراءة والكتابة الاتنين) — المشرف اللي معاه view_students بس مبيشوفش الملاحظات.
 * قواعد المحتوى والملكية والـ audit كلها في SupervisorStudentNoteService.
 */
class SupervisorStudentNotesApiController extends Controller
{
    use ResolvesSupervisorStudent;

    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments,
        private SupervisorAccessService $access,
        private SupervisorStudentNoteService $notes
    ) {
    }

    /** GET /api/v1/supervisor/students/{id}/notes */
    public function index(Request $request, int $id)
    {
        [$err, $row, $userId] = $this->gate($request, $id);
        if ($err) {
            return $err;
        }

        return $this->apiSuccess([
            'notes'      => $this->notes->list((int) $row->user_id, $userId),
            'notes_meta' => $this->notes->counts((int) $row->user_id) + ['max_pinned' => SupervisorStudentNoteService::MAX_PINNED],
            'viewer_id'  => $userId,
        ], 'Notes retrieved successfully.');
    }

    /** POST /api/v1/supervisor/students/{id}/notes */
    public function store(Request $request, int $id)
    {
        [$err, $row, $userId] = $this->gate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $note = $this->notes->add(
                (int) $row->user_id,
                $userId,
                (string) $request->input('body', ''),
                $request->boolean('pinned')
            );
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($note, 'Note added.', 201);
    }

    /** PATCH /api/v1/supervisor/students/{id}/notes/{noteId} */
    public function update(Request $request, int $id, int $noteId)
    {
        [$err, $row, $userId] = $this->gate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $note = $this->notes->edit((int) $row->user_id, $userId, $noteId, (string) $request->input('body', ''));
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($note, 'Note updated.');
    }

    /** POST /api/v1/supervisor/students/{id}/notes/{noteId}/pin */
    public function pin(Request $request, int $id, int $noteId)
    {
        return $this->togglePin($request, $id, $noteId, true);
    }

    /** POST /api/v1/supervisor/students/{id}/notes/{noteId}/unpin */
    public function unpin(Request $request, int $id, int $noteId)
    {
        return $this->togglePin($request, $id, $noteId, false);
    }

    /** DELETE /api/v1/supervisor/students/{id}/notes/{noteId} */
    public function destroy(Request $request, int $id, int $noteId)
    {
        [$err, $row, $userId] = $this->gate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $this->notes->delete((int) $row->user_id, $userId, $noteId);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess(null, 'Note deleted.');
    }

    private function togglePin(Request $request, int $id, int $noteId, bool $pinned)
    {
        [$err, $row, $userId] = $this->gate($request, $id);
        if ($err) {
            return $err;
        }

        try {
            $note = $this->notes->setPinned((int) $row->user_id, $userId, $noteId, $pinned);
        } catch (\RuntimeException $e) {
            return $this->fail($e);
        }

        return $this->apiSuccess($note, $pinned ? 'Note pinned.' : 'Note unpinned.');
    }

    /**
     * نطاق + view_students (من البوابة) ثم view_student_details على الطالب نفسه.
     * @return array{0:mixed,1:?object,2:int} [errorResponse|null, scopedStudentRow|null, viewerUserId]
     */
    private function gate(Request $request, int $studentId): array
    {
        $userId = $this->supervisorUserId($request);

        [$err, , $row, $permissions] = $this->requireScopedStudent($request, $studentId);
        if ($err) {
            return [$err, null, $userId];
        }
        if (!in_array('view_student_details', $permissions, true)) {
            return [$this->apiError('You do not have permission to view student details.', null, 403), null, $userId];
        }

        return [null, $row, $userId];
    }

    private function fail(\RuntimeException $e)
    {
        $status = in_array($e->getCode(), [403, 404, 422], true) ? $e->getCode() : 422;

        return $this->apiError($e->getMessage(), null, $status);
    }
}
