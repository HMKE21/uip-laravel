<?php

namespace App\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;

/**
 * بوابة موحّدة لكل كنترولرز المشرف اللي شغالة على طالب — الدفعة 3.
 * {id} في المسار هو students.id (نفس id اللي قايمة /supervisor/students بترجّعه).
 *
 * الترتيب ثابت (نفس ResolvesSupervisorProject):
 *   1) role='supervisor' من التوكن → 403.
 *   2) مشرف نشط → وإلا 404.
 *   3) الطالب داخل نطاق المشرف (scopedStudents) → وإلا 404 من غير ما نكشف إن الطالب موجود.
 *   4) صلاحية view_students على الطالب ده (اتحاد صلاحيات الإسنادات اللي بتغطيه) → وإلا 403.
 * الصلاحيات الأدق (view_student_details لصفحة التفاصيل والملاحظات) بتتفحص بعد كده في كل ميثود.
 *
 * الكلاس اللي بيستخدم الـ trait لازم يكون عنده الخصائص:
 *   $this->supervisors (SupervisorRepository)، $this->assignments (SupervisorAssignmentRepository)،
 *   $this->access (SupervisorAccessService).
 */
trait ResolvesSupervisorStudent
{
    protected function supervisorUserId(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    /**
     * @return array{0:mixed,1:mixed,2:?object,3:array} [errorResponse|null, supervisor|null, scopedStudentRow|null, permissions]
     */
    protected function requireScopedStudent(Request $request, int $studentId, string $notFoundMessage = 'Student not found.'): array
    {
        if ($request->attributes->get('uip_role') !== 'supervisor') {
            return [$this->apiError('Only supervisor accounts can access this page.', null, 403), null, null, []];
        }

        $userId     = $this->supervisorUserId($request);
        $supervisor = $this->supervisors->findActiveByUserId($userId);
        if (!$supervisor) {
            return [$this->apiError($notFoundMessage, null, 404), null, null, []];
        }

        $row = null;
        if ($studentId > 0) {
            foreach ($this->assignments->scopedStudents($supervisor->id, $supervisor->university_id) as $candidate) {
                if ((int) $candidate->id === $studentId) {
                    $row = $candidate;
                    break;
                }
            }
        }
        if (!$row) {
            return [$this->apiError($notFoundMessage, null, 404), null, null, []];
        }

        $permissions = $this->access->forStudent($userId, (int) $row->user_id);
        if (!in_array('view_students', $permissions, true)) {
            return [$this->apiError('You do not have permission to view this student.', null, 403), null, null, []];
        }

        return [null, $supervisor, $row, $permissions];
    }
}
