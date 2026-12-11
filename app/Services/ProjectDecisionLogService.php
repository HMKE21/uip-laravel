<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * سجل قرارات المشروع (timeline واحد مرتّب) — الدفعة 2.
 *
 * بيدمج 3 مصادر موجودة أصلاً من غير جدول جديد:
 *   - approval : project_approvals (قرارات كل مرحلة: مشرف/كلية/جامعة، بدورة التقديم)
 *   - grade    : project_grade_revisions (اعتماد الدرجة / إعادة فتحها)
 *   - change_request : تعليقات المشرف من نوع change_request (لو الفريق يقدر يشوفها)
 *
 * $includeSupervisorOnly=false بيشيل طلبات التعديل الخاصة بالمشرفين (visibility=supervisors).
 * كل صف: type, at, actor_id, actor_name, actor_role, action, stage, round, comments, meta.
 * $filters: types[] (فلتر على النوع)، round (دورة تقديم معيّنة).
 */
class ProjectDecisionLogService
{
    public const TYPES = ['approval', 'grade', 'change_request'];

    /**
     * @param array{types?:string[],round?:int|null} $filters
     * @return array{items:array<int,array<string,mixed>>,counts:array<string,int>}
     */
    public function forProject(int $projectId, bool $includeSupervisorOnly, array $filters = []): array
    {
        $types = array_values(array_intersect(self::TYPES, (array) ($filters['types'] ?? self::TYPES)));
        if ($types === []) {
            $types = self::TYPES;
        }
        $round = isset($filters['round']) && $filters['round'] !== null ? (int) $filters['round'] : null;

        $items = [];
        if (in_array('approval', $types, true)) {
            $items = array_merge($items, $this->approvals($projectId, $round));
        }
        if (in_array('grade', $types, true) && $round === null) {
            $items = array_merge($items, $this->gradeRevisions($projectId));
        }
        if (in_array('change_request', $types, true) && $round === null) {
            $items = array_merge($items, $this->changeRequests($projectId, $includeSupervisorOnly));
        }

        // الأحدث الأول؛ لو نفس الوقت، الـ id الأكبر الأول (ثبات الترتيب).
        usort($items, fn ($a, $b) => [$b['at'], $b['_sort']] <=> [$a['at'], $a['_sort']]);
        foreach ($items as &$i) {
            unset($i['_sort']);
        }
        unset($i);

        $counts = array_fill_keys(self::TYPES, 0);
        foreach ($items as $i) {
            $counts[$i['type']]++;
        }

        return ['items' => $items, 'counts' => $counts];
    }

    private function approvals(int $projectId, ?int $round): array
    {
        $q = DB::table('project_approvals as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.reviewer_id')
            ->where('a.project_id', $projectId);
        if ($round !== null) {
            $q->where('a.review_round', $round);
        }

        return $q->get(['a.id', 'a.reviewer_id', 'a.stage', 'a.review_round', 'a.decision', 'a.comments', 'a.decided_at', 'a.created_at', 'u.full_name as reviewer_name'])
            ->map(fn ($r) => [
                'type'       => 'approval',
                'at'         => (string) ($r->decided_at ?: $r->created_at),
                'actor_id'   => $r->reviewer_id !== null ? (int) $r->reviewer_id : null,
                'actor_name' => $r->reviewer_name,
                'actor_role' => $this->roleFromStage((string) $r->stage),
                'action'     => (string) $r->decision,
                'stage'      => (string) $r->stage,
                'round'      => (int) $r->review_round,
                'comments'   => $r->comments,
                'meta'       => [],
                '_sort'      => (int) $r->id,
            ])->all();
    }

    private function gradeRevisions(int $projectId): array
    {
        return DB::table('project_grade_revisions as r')
            ->leftJoin('users as u', 'u.id', '=', 'r.actor_id')
            ->where('r.project_id', $projectId)
            ->get(['r.id', 'r.revision', 'r.action', 'r.actor_id', 'r.actor_role', 'r.reason', 'r.total_score', 'r.max_score', 'r.letter_grade', 'r.created_at', 'u.full_name as actor_name'])
            ->map(fn ($r) => [
                'type'       => 'grade',
                'at'         => (string) $r->created_at,
                'actor_id'   => (int) $r->actor_id,
                'actor_name' => $r->actor_name,
                'actor_role' => $r->actor_role,
                'action'     => (string) $r->action,
                'stage'      => null,
                'round'      => null,
                'comments'   => $r->reason,
                'meta'       => [
                    'revision'     => (int) $r->revision,
                    'total_score'  => $r->total_score !== null ? (float) $r->total_score : null,
                    'max_score'    => $r->max_score !== null ? (float) $r->max_score : null,
                    'letter_grade' => $r->letter_grade,
                ],
                '_sort'      => (int) $r->id,
            ])->all();
    }

    private function changeRequests(int $projectId, bool $includeSupervisorOnly): array
    {
        $q = DB::table('project_supervisor_comments as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->where('c.project_id', $projectId)->where('c.kind', 'change_request')->whereNull('c.parent_id');
        if (!$includeSupervisorOnly) {
            $q->where('c.visibility', 'team');
        }

        return $q->get(['c.id', 'c.user_id', 'c.author_role', 'c.body', 'c.resolved_at', 'c.created_at', 'u.full_name as author_name'])
            ->map(fn ($c) => [
                'type'       => 'change_request',
                'at'         => (string) $c->created_at,
                'actor_id'   => (int) $c->user_id,
                'actor_name' => $c->author_name,
                'actor_role' => $c->author_role,
                'action'     => $c->resolved_at ? 'resolved' : 'open',
                'stage'      => null,
                'round'      => null,
                'comments'   => $c->body,
                'meta'       => ['comment_id' => (int) $c->id, 'resolved_at' => $c->resolved_at],
                '_sort'      => (int) $c->id,
            ])->all();
    }

    /** supervisor_review → supervisor، faculty_review → faculty، university_review → university، admin_review → admin. */
    private function roleFromStage(string $stage): ?string
    {
        return match ($stage) {
            'supervisor_review'  => 'supervisor',
            'faculty_review'     => 'faculty',
            'university_review'  => 'university',
            'admin_review'       => 'admin',
            default              => null,
        };
    }
}
