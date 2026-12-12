<?php

namespace App\Services;

use App\Models\Project;
use App\Repositories\ProjectDiscussionRepository;
use App\Repositories\ProjectFileRepository;
use App\Repositories\ProjectLinkRepository;
use App\Repositories\ProjectSupervisorCommentRepository;
use Illuminate\Support\Facades\DB;

/**
 * عرض تفصيلي للمشروع من ناحية المشرف — الدفعة 2.
 *
 * بتجمّع: بيانات المشروع + صاحبه + الفريق + الملفات (والإصدارات القديمة) + الروابط +
 * نقاش الفريق (قراءة بس) + مسار الاعتماد + ملخص الدرجة + جاهزية الـ AI + آخر تقرير كود
 * + عدّاد التعليقات المفتوحة.
 *
 * الصلاحيات (بتتحسب على المشروع نفسه من SupervisorAccessService):
 *   - view_project_files: من غيرها الملفات والإصدارات بترجع فاضية + files_locked=true.
 *   - باقي الأقسام قراءة متاحة لأي مشرف نشط في النطاق (نفس منطق index()/grade show()).
 * الملف المقيّد (خاص/باسورد) بيظهر بياناته الوصفية بس، ومفيش رابط مباشر ليه.
 */
class SupervisorProjectDetailService
{
    public function __construct(
        private ProjectFileRepository $files,
        private ProjectLinkRepository $links,
        private ProjectDiscussionRepository $discussion,
        private ProjectSupervisorCommentRepository $comments,
        private ProjectApprovalService $approvals,
        private SupervisionTeamService $supervisionTeam
    ) {
    }

    /**
     * @param object $scopedRow صف scopedProjects() (فيه owner_name/owner_faculty)
     * @param string[] $permissions الصلاحيات الفعلية للمشرف على المشروع ده
     * @return array<string,mixed>
     */
    public function build(Project $project, object $scopedRow, array $permissions, ?int $supervisorId = null): array
    {
        $canFiles = in_array('view_project_files', $permissions, true);
        $projectId = (int) $project->id;

        return [
            'project'        => $this->projectBlock($project, $scopedRow),
            'team'           => $this->team($projectId),
            'links'          => array_map(fn ($l) => [
                'id' => $l->id, 'type' => $l->type, 'label' => $l->label, 'url' => $l->url, 'is_primary' => (bool) $l->is_primary,
            ], $this->links->forProject($projectId)),
            'files_locked'   => !$canFiles,
            'files'          => $canFiles ? array_map(fn ($f) => $f->toRowArray(), $this->files->forProjectLatest($projectId)) : [],
            'prior_versions' => $canFiles ? array_map(fn ($f) => $f->toRowArray(), $this->files->priorVersionsForProject($projectId)) : [],
            'discussion'     => $this->discussionRows($projectId),
            'flow'           => $this->approvals->flowFor($project),
            'grade'          => $this->gradeSummary($projectId),
            'readiness'      => $this->readiness($projectId),
            'code_review'    => $this->codeReview($projectId),
            'open_comments'  => $this->comments->openCount($projectId, true),
            'supervision'    => $this->supervision($project, $permissions, $supervisorId),
            'permissions'    => array_values($permissions),
            'can'            => [
                'manage'  => in_array('manage_projects', $permissions, true),
                'grade'   => in_array('grade_projects', $permissions, true),
                'files'   => $canFiles,
                'comment' => in_array('comment_projects', $permissions, true),
                'manage_supervision' => in_array('manage_supervision', $permissions, true),
            ],
        ];
    }

    /**
     * ملخص فريق الإشراف (الدفعة 6): مين الأساسي ومين المشاركين، ودوري أنا. التفاصيل الكاملة في
     * GET supervisor/projects/{id}/supervision.
     *
     * @param string[] $permissions
     * @return array<string,mixed>
     */
    private function supervision(Project $project, array $permissions, ?int $supervisorId): array
    {
        $team = $this->supervisionTeam->team($project);
        $me = $supervisorId !== null ? SupervisionTeamService::memberOf($team['members'], $supervisorId) : null;

        return [
            'members' => array_map(fn (array $m) => [
                'supervisor_id' => $m['supervisor_id'],
                'name'          => $m['name'],
                'title'         => $m['title'],
                'role'          => $m['role'],
                'is_me'         => $supervisorId !== null && (int) $m['supervisor_id'] === $supervisorId,
            ], $team['members']),
            'primary_count' => $team['primary_count'],
            'co_count'      => $team['co_count'],
            'max_co'        => $team['max_co'],
            'my_role'       => $me['role'] ?? null,
            'can_manage'    => in_array('manage_supervision', $permissions, true),
        ];
    }

    private function projectBlock(Project $project, object $row): array
    {
        return [
            'uuid'          => $project->uuid,
            'title_ar'      => $project->title_ar,
            'title_en'      => $project->title_en,
            'summary'       => $project->summary,
            'description'   => $project->description,
            'category'      => $project->category,
            'status'        => $project->status,
            'ui_status'     => $project->uiStatus(),
            'visibility'    => $project->visibility,
            'review_round'  => (int) ($project->review_round ?? 0),
            'supervisor_name' => $project->supervisor_name,
            'keywords'      => $project->keywords,
            'technologies'  => $project->technologies,
            'sdgs'          => $project->sdgs,
            'tags'          => $project->tagList(),
            'timeline_start' => $project->timeline_start,
            'timeline_end'  => $project->timeline_end,
            'repository_url' => $project->repository_url,
            'demo_url'      => $project->demo_url,
            'created_at'    => $project->created_at,
            'approved_at'   => $project->approved_at,
            'published_at'  => $project->published_at,
            'owner' => [
                'id'      => (int) $project->owner_id,
                'name'    => $row->owner_name ?? null,
                'faculty' => $row->owner_faculty ?? null,
            ],
        ];
    }

    private function team(int $projectId): array
    {
        return DB::table('project_team_members as m')
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.project_id', $projectId)->whereIn('m.status', ['accepted', 'pending'])
            ->orderBy('m.id')
            ->get(['m.id', 'm.user_id', 'm.role', 'm.status', 'm.member_name', 'm.invited_email', 'm.student_number', 'm.duties', 'u.full_name'])
            ->map(fn ($m) => [
                'id'             => (int) $m->id,
                'user_id'        => $m->user_id !== null ? (int) $m->user_id : null,
                'display_name'   => $m->full_name ?: ($m->member_name ?: $m->invited_email),
                'role'           => $m->role,
                'status'         => $m->status,
                'student_number' => $m->student_number,
                'duties'         => $m->duties,
            ])->all();
    }

    private function discussionRows(int $projectId): array
    {
        return array_map(fn (array $row) => [
            'id'          => $row['message']->id,
            'user_id'     => (int) $row['message']->user_id,
            'author_name' => $row['author_name'],
            'message'     => $row['message']->message,
            'created_at'  => $row['message']->created_at,
        ], $this->discussion->forProject($projectId));
    }

    private function gradeSummary(int $projectId): ?array
    {
        $g = DB::table('project_grades')->where('project_id', $projectId)
            ->first(['total_score', 'max_score', 'letter_grade', 'status', 'graded_at', 'revision']);

        return $g ? (array) $g : null;
    }

    private function readiness(int $projectId): ?array
    {
        $r = DB::table('ai_readiness_scores')->where('project_id', $projectId)
            ->first(['overall_score', 'technical_score', 'market_score', 'innovation_score', 'presentation_score', 'computed_at']);

        return $r ? (array) $r : null;
    }

    private function codeReview(int $projectId): ?array
    {
        $r = DB::table('ai_code_review_results')->where('project_id', $projectId)->where('status', 'completed')
            ->orderByDesc('version')->orderByDesc('id')
            ->first(['id', 'version', 'issues_found', 'summary', 'overall_score', 'security_score', 'performance_score',
                'maintainability_score', 'architecture_score', 'quality_score', 'created_at']);

        return $r ? (array) $r : null;
    }
}
