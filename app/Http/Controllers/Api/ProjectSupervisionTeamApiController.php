<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ResearchProjectService;
use App\Services\SupervisionTeamService;
use Illuminate\Http\Request;

/**
 * جهة الفريق من فريق الإشراف — GET /api/v1/projects/{id}/supervision-team (الدفعة 6).
 * {id} هو uuid المشروع. المالك أو عضو فريق مقبول بس (ResearchProjectService::findAccessible).
 *
 * بيعرض مين المشرفين على المشروع ودور كل واحد (أساسي / مشارك) واسمه ولقبه وقسمه ومن امتى،
 * من غير أي بيانات تانية (من غير إيميلات ولا صلاحيات ولا إسنادات) — إدارة الفريق كلها للمشرف والجامعة.
 */
class ProjectSupervisionTeamApiController extends Controller
{
    public function __construct(
        private ResearchProjectService $projects,
        private SupervisionTeamService $team
    ) {
    }

    /** GET /api/v1/projects/{id}/supervision-team */
    public function show(Request $request, string $id)
    {
        $project = $this->projects->findAccessible($id, (int) $request->attributes->get('uip_user_id'));
        if (!$project) {
            return $this->apiError('Project not found.', null, 404);
        }

        $team = $this->team->team($project);

        $members = [];
        foreach ($team['members'] as $m) {
            if (($m['status'] ?? null) !== 'active') {
                continue;
            }
            $members[] = [
                'name'       => $m['name'],
                'title'      => $m['title'],
                'department' => $m['department'],
                'role'       => $m['role'],
                'since'      => $m['since'],
            ];
        }

        return $this->apiSuccess([
            'members'       => $members,
            'primary_count' => count(array_filter($members, fn ($m) => $m['role'] === 'primary')),
            'co_count'      => count(array_filter($members, fn ($m) => $m['role'] === 'co')),
        ], 'Supervision team retrieved successfully.');
    }
}
