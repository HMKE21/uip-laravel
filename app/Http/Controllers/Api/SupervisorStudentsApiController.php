<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use Illuminate\Http\Request;

/**
 * GET /api/v1/supervisor/students — طلاب المشرف (قراءة بس).
 *
 * الروت ده كان ناقص خالص مع إن SupervisorStudents.jsx بينادي عليه
 * (كان بيرجّع "The route api/v1/supervisor/students could not be found").
 * بيعيد استخدام SupervisorAssignmentRepository::scopedStudents() — يعني
 * بس الطلاب داخل نطاق (كلية/قسم/مجموعة/سنة/مشروع) اللي الجامعة أسندته.
 *
 * الـ meta بترجع can_view (صلاحية view_students) و has_scope (فيه نطاق
 * مُسند) عشان الفرونت يعرض حالتين الفراغ زي الـ view القديمة.
 * النطاق كله بيتحل من uip_user_id — مفيش id بييجي من العميل.
 */
class SupervisorStudentsApiController extends Controller
{
    private const PER_PAGE_DEFAULT = 100;
    private const PER_PAGE_MAX = 200;

    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments
    ) {
    }

    public function index(Request $request)
    {
        if ($request->attributes->get('uip_role') !== 'supervisor') {
            return $this->apiError('Only supervisor accounts can access this page.', null, 403);
        }

        $supervisor = $this->supervisors->findActiveByUserId((int) $request->attributes->get('uip_user_id'));
        if (!$supervisor) {
            return $this->apiSuccess([], 'Students retrieved successfully.', 200, [
                'can_view' => false, 'has_scope' => false, 'total' => 0, 'page' => 1, 'per_page' => 0, 'total_pages' => 1,
            ]);
        }

        $permissions = $supervisor->permissions !== '' && $supervisor->permissions !== null
            ? array_map('trim', explode(',', $supervisor->permissions))
            : [];
        $canView = in_array('view_students', $permissions, true);

        $scopes   = $this->assignments->forSupervisor($supervisor->id);
        $hasScope = count($scopes) > 0;

        $rows = ($canView && $hasScope)
            ? $this->assignments->scopedStudents($supervisor->id, $supervisor->university_id)
            : [];

        $q = mb_strtolower(trim((string) $request->input('search', $request->input('q', ''))));
        if ($q !== '') {
            $rows = array_values(array_filter($rows, function ($r) use ($q) {
                $hay = mb_strtolower(trim(($r->full_name ?? '') . ' ' . ($r->email ?? '')));
                return mb_strpos($hay, $q) !== false;
            }));
        }

        $perPage    = max(1, min(self::PER_PAGE_MAX, (int) $request->input('per_page', self::PER_PAGE_DEFAULT)));
        $total      = count($rows);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page       = max(1, min($totalPages, (int) $request->input('page', 1)));
        $slice      = array_slice($rows, ($page - 1) * $perPage, $perPage);

        return $this->apiSuccess($slice, 'Students retrieved successfully.', 200, [
            'can_view'    => $canView,
            'has_scope'   => $hasScope,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => $totalPages,
        ]);
    }
}
