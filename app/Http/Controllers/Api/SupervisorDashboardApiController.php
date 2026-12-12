<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Repositories\SupervisorRepository;
use App\Services\SupervisionCapacityService;
use App\Services\SupervisorDashboardService;
use Illuminate\Http\Request;

/**
 * دوشبورد المشرف — GET /api/v1/supervisor/dashboard.
 *
 * الدفعة 5: اتحوّلت من 3 عدّادات لدوشبورد حقيقية (kpis + طابور مستعجل + مشاريع معرّضة للخطر + خط زمني قادم
 * + آخر نشاط + رسوم بيانية) — التجميع كله في SupervisorDashboardService.
 * المفاتيح القديمة (supervisor/students_count/projects_count/pending_count/scopes/permissions_list)
 * لسه موجودة زي ما هي عشان الفرونت الحالي ميتكسرش.
 *
 * RBAC: uip.auth بتغطي الروت + role=supervisor من التوكن؛ النطاق كله بيتحل من uip_user_id (عمره ما بيجي من العميل).
 */
class SupervisorDashboardApiController extends Controller
{
    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorDashboardService $dashboard,
        private SupervisionCapacityService $capacity
    ) {
    }

    /** GET /api/v1/supervisor/dashboard */
    public function index(Request $request)
    {
        if ($request->attributes->get('uip_role') !== 'supervisor') {
            return $this->apiError('Only supervisor accounts can access this page.', null, 403);
        }

        $userId = (int) $request->attributes->get('uip_user_id');
        $supervisor = $this->supervisors->findActiveByUserId($userId);

        if (!$supervisor) {
            return $this->apiSuccess([
                'supervisor'       => null,
                'students_count'   => 0,
                'projects_count'   => 0,
                'pending_count'    => 0,
                'scopes'           => [],
                'permissions_list' => [],
                'can'              => ['reports' => false, 'export' => false],
                'kpis'             => null,
                'urgent'           => [],
                'at_risk'          => [],
                'upcoming'         => [],
                'recent_activity'  => [],
                'charts'           => null,
                'capacity'         => null,
            ], 'Supervisor dashboard retrieved successfully.');
        }

        // الدفعة 6: حدّ المشاريع وأرقامي (الأساسي/المشارك) جنب باقي الدوشبورد.
        $data = $this->dashboard->build($supervisor, $userId);
        $data['capacity'] = $this->capacity->summary($supervisor);

        return $this->apiSuccess($data, 'Supervisor dashboard retrieved successfully.');
    }
}
