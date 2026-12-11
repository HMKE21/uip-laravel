<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesSupervisorStudent;
use App\Http\Controllers\Controller;
use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use App\Services\SupervisorAccessService;
use App\Services\SupervisorStudentDetailService;
use Illuminate\Http\Request;

/**
 * GET /api/v1/supervisor/students/{id} — صفحة تفاصيل الطالب للمشرف (الدفعة 3).
 * {id} هو students.id (نفس id اللي قايمة /supervisor/students بترجّعه).
 *
 * البوابة (ResolvesSupervisorStudent): role=supervisor + مشرف نشط + الطالب داخل النطاق
 * (404 برا النطاق من غير ما نكشف إنه موجود) + صلاحية view_students على الطالب ده (403).
 * مشرف عنده view_students من غير view_student_details بياخد البروفايل الأساسي بس
 * (details_locked=true والأقسام فاضية) — التفاصيل في SupervisorStudentDetailService.
 * الـ id الوحيد اللي بييجي من العميل هو id الطالب، وبيتفحص ضد نطاق المشرف قبل أي قراءة.
 */
class SupervisorStudentDetailApiController extends Controller
{
    use ResolvesSupervisorStudent;

    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments,
        private SupervisorAccessService $access,
        private SupervisorStudentDetailService $detail
    ) {
    }

    /** GET /api/v1/supervisor/students/{id} */
    public function show(Request $request, int $id)
    {
        [$err, $supervisor, $row, $permissions] = $this->requireScopedStudent($request, $id);
        if ($err) {
            return $err;
        }

        return $this->apiSuccess(
            $this->detail->build($supervisor, $row, $permissions, $this->supervisorUserId($request)),
            'Student details retrieved successfully.'
        );
    }
}
