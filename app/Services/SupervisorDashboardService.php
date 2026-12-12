<?php

namespace App\Services;

use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * دوشبورد المشرف الحقيقية — الدفعة 5.
 *
 * بدل 3 عدّادات بس، بتجمّع من الداتا الموجودة (من غير جداول جديدة):
 *   - kpis: طلاب/مشاريع/في انتظار المراجعة/مراحل متأخرة/تعليقات مفتوحة/اجتماعات قريبة/متوسط الدرجات...
 *   - urgent: الطابور المستعجل (مشاريع بانتظار قرار، مراحل مسلّمة بانتظار المراجعة، مراحل متأخرة، اجتماعات النهارده)
 *   - at_risk: مشاريع معرّضة للخطر بدرجة خطورة وأسبابها (أكواد، الفرونت هو اللي بيترجمها)
 *   - upcoming: خط زمني للمراحل والاجتماعات القادمة (14 يوم)
 *   - recent_activity: آخر نشاط (قرارات/تعليقات/تسليم مراحل/تقييمات)
 *   - charts: توزيع الحالات، حالات المراحل، نشاط أسبوعي (8 أسابيع)، توزيع الدرجات، توزيع الكليات
 *
 * النطاق كله من scopedProjects() للمشرف النشط (user id من التوكن بس). الإجراءات اللي بتحتاج صلاحية
 * (اعتماد المشروع / مراجعة المراحل) كل عنصر فيها ليه can_act محسوب من الصلاحية الفعلية على المشروع ده بالذات،
 * فالمشرف يشوف العنصر لكن الفرونت ميعرضش زرار الإجراء لو مفيش صلاحية.
 * كل التواريخ UTC وبتتبعت ISO-8601.
 */
class SupervisorDashboardService
{
    private const URGENT_LIMIT = 12;
    private const RISK_LIMIT = 10;
    private const UPCOMING_DAYS = 14;
    private const UPCOMING_LIMIT = 15;
    private const ACTIVITY_LIMIT = 15;
    private const STALE_DAYS = 14;
    private const WEEKS = 8;
    private const REVIEW_WAIT_DAYS = 3;

    private const SEVERITY_WEIGHT = ['high' => 3, 'medium' => 2, 'low' => 1];

    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments
    ) {
    }

    /**
     * @param object $supervisor المشرف النشط (id/university_id/user_id/permissions)
     * @return array<string,mixed>
     */
    public function build(object $supervisor, int $userId): array
    {
        $now = Carbon::now('UTC');
        $universityId = (int) $supervisor->university_id;
        $globalPermissions = $this->supervisors->permissionsForUser($userId);

        $projects = $this->assignments->scopedProjects($supervisor->id, $universityId);
        $studentsCount = count($this->assignments->scopedStudents($supervisor->id, $universityId));

        $byId = [];
        foreach ($projects as $p) {
            $byId[(int) $p->id] = $p;
        }
        $ids = array_keys($byId);

        $manageProjects = array_flip($this->assignments->projectIdsWithPermission($supervisor->id, $universityId, $globalPermissions, 'manage_projects'));
        $manageMilestones = array_flip($this->assignments->projectIdsWithPermission($supervisor->id, $universityId, $globalPermissions, 'manage_milestones'));
        $manageMeetings = array_flip($this->assignments->projectIdsWithPermission($supervisor->id, $universityId, $globalPermissions, 'manage_meetings'));

        $base = [
            'supervisor'       => method_exists($supervisor, 'toArray') ? $supervisor->toArray() : (array) $supervisor,
            'generated_at'     => $now->toIso8601String(),
            'students_count'   => $studentsCount,
            'projects_count'   => count($projects),
            'pending_count'    => 0,
            'scopes'           => $this->assignments->forSupervisorWithLabels($supervisor->id),
            'permissions_list' => $globalPermissions,
            'can'              => [
                'reports' => $this->anyAssignmentHas($supervisor, $globalPermissions, 'view_reports'),
                'export'  => $this->anyAssignmentHas($supervisor, $globalPermissions, 'export_data'),
            ],
        ];

        if ($ids === []) {
            return $base + [
                'kpis'            => $this->emptyKpis($studentsCount),
                'urgent'          => [],
                'at_risk'         => [],
                'upcoming'        => [],
                'recent_activity' => [],
                'charts'          => $this->emptyCharts($now),
            ];
        }

        $milestones = DB::table('project_milestones')->whereIn('project_id', $ids)
            ->get(['id', 'project_id', 'title', 'due_at', 'status', 'submitted_at', 'reviewed_at', 'reviewed_by']);
        $comments = DB::table('project_supervisor_comments')->whereIn('project_id', $ids)
            ->whereNull('parent_id')->whereNull('resolved_at')
            ->get(['id', 'project_id', 'kind']);
        $meetings = DB::table('supervision_meetings')->whereIn('project_id', $ids)
            ->where('status', 'scheduled')->where('starts_at', '>=', $now->copy()->startOfDay()->toDateTimeString())
            ->where('starts_at', '<=', $now->copy()->addDays(self::UPCOMING_DAYS)->toDateTimeString())
            ->orderBy('starts_at')
            ->get(['id', 'project_id', 'title', 'starts_at', 'mode', 'duration_minutes']);
        $grades = DB::table('project_grades')->whereIn('project_id', $ids)->where('status', 'final')
            ->get(['project_id', 'total_score', 'max_score']);

        // ---------- milestones ----------
        $openStates = ['pending', 'rework'];
        $overdue = [];
        $awaiting = [];
        $dueSoon = 0;
        $milestoneStatus = ['pending' => 0, 'submitted' => 0, 'approved' => 0, 'rework' => 0];
        $perProject = [];
        foreach ($milestones as $m) {
            $pid = (int) $m->project_id;
            $perProject[$pid]['total'] = ($perProject[$pid]['total'] ?? 0) + 1;
            if (isset($milestoneStatus[$m->status])) {
                $milestoneStatus[$m->status]++;
            }
            $due = $m->due_at ? Carbon::parse($m->due_at, 'UTC') : null;
            if (in_array($m->status, $openStates, true) && $due) {
                if ($due->lt($now)) {
                    $overdue[] = $m;
                    $perProject[$pid]['overdue'] = ($perProject[$pid]['overdue'] ?? 0) + 1;
                } elseif ($due->lte($now->copy()->addDays(7))) {
                    $dueSoon++;
                }
            }
            if ($m->status === 'submitted') {
                $awaiting[] = $m;
            }
            if ($m->status === 'rework') {
                $perProject[$pid]['rework'] = ($perProject[$pid]['rework'] ?? 0) + 1;
            }
        }

        // ---------- comments ----------
        $openComments = count($comments);
        $openChangeRequests = 0;
        foreach ($comments as $c) {
            if ($c->kind === 'change_request') {
                $openChangeRequests++;
                $pid = (int) $c->project_id;
                $perProject[$pid]['change_requests'] = ($perProject[$pid]['change_requests'] ?? 0) + 1;
            }
        }

        // ---------- projects by status ----------
        $statusCounts = [];
        $pendingReview = [];
        foreach ($projects as $p) {
            $statusCounts[$p->status] = ($statusCounts[$p->status] ?? 0) + 1;
            if (in_array($p->status, ['submitted', 'under_review'], true)) {
                $pendingReview[] = $p;
            }
        }

        // ---------- grades ----------
        $gradePcts = [];
        foreach ($grades as $g) {
            if ((float) $g->max_score > 0 && $g->total_score !== null) {
                $gradePcts[] = round(((float) $g->total_score / (float) $g->max_score) * 100, 1);
            }
        }

        $kpis = [
            'students'              => $studentsCount,
            'projects'              => count($projects),
            'pending_review'        => count($pendingReview),
            'approved'              => ($statusCounts['approved'] ?? 0) + ($statusCounts['published'] ?? 0),
            'rejected'              => $statusCounts['rejected'] ?? 0,
            'milestones_total'      => count($milestones),
            'milestones_overdue'    => count($overdue),
            'milestones_awaiting'   => count($awaiting),
            'milestones_due_soon'   => $dueSoon,
            'milestones_done_pct'   => count($milestones) > 0 ? (int) round(($milestoneStatus['approved'] / count($milestones)) * 100) : null,
            'open_comments'         => $openComments,
            'open_change_requests'  => $openChangeRequests,
            'upcoming_meetings'     => count($meetings),
            'graded_projects'       => count($gradePcts),
            'avg_grade_pct'         => $gradePcts ? round(array_sum($gradePcts) / count($gradePcts), 1) : null,
            'avg_review_hours'      => $this->avgReviewHours($ids, $userId, $now),
        ];

        $base['pending_count'] = count($pendingReview);

        return $base + [
            'kpis'            => $kpis,
            'urgent'          => $this->urgent($pendingReview, $awaiting, $overdue, $meetings, $byId, $manageProjects, $manageMilestones, $manageMeetings, $now),
            'at_risk'         => $this->atRisk($projects, $perProject, $now),
            'upcoming'        => $this->upcoming($milestones, $meetings, $byId, $now),
            'recent_activity' => $this->recentActivity($ids, $byId, $userId),
            'charts'          => [
                'status_distribution'    => $this->toList($statusCounts, 'status'),
                'milestone_status'       => $this->toList($milestoneStatus, 'status'),
                'weekly_activity'        => $this->weeklyActivity($ids, $userId, $now),
                'grade_distribution'     => $this->gradeBuckets($gradePcts),
                'faculty_distribution'   => $this->facultyDistribution($projects),
            ],
        ];
    }

    // ------------------------------------------------------------------ urgent

    /** @return array<int,array<string,mixed>> */
    private function urgent(array $pendingReview, array $awaiting, array $overdue, $meetings, array $byId, array $manageProjects, array $manageMilestones, array $manageMeetings, Carbon $now): array
    {
        $items = [];

        foreach ($pendingReview as $p) {
            $since = Carbon::parse($p->updated_at ?: $p->created_at, 'UTC');
            $days = (int) $since->diffInDays($now);
            $items[] = [
                'type'     => 'project_review',
                'severity' => $days > 7 ? 'high' : ($days > self::REVIEW_WAIT_DAYS ? 'medium' : 'low'),
                'project'  => $this->projectRef($p),
                'since'    => $since->toIso8601String(),
                'days'     => $days,
                'can_act'  => isset($manageProjects[(int) $p->id]),
            ];
        }

        foreach ($awaiting as $m) {
            $p = $byId[(int) $m->project_id] ?? null;
            if (!$p) {
                continue;
            }
            $since = Carbon::parse($m->submitted_at ?: $now, 'UTC');
            $days = (int) $since->diffInDays($now);
            $items[] = [
                'type'      => 'milestone_review',
                'severity'  => $days > 5 ? 'high' : ($days > 2 ? 'medium' : 'low'),
                'project'   => $this->projectRef($p),
                'milestone' => ['id' => (int) $m->id, 'title' => $m->title],
                'since'     => $since->toIso8601String(),
                'days'      => $days,
                'can_act'   => isset($manageMilestones[(int) $m->project_id]),
            ];
        }

        foreach ($overdue as $m) {
            $p = $byId[(int) $m->project_id] ?? null;
            if (!$p) {
                continue;
            }
            $due = Carbon::parse($m->due_at, 'UTC');
            $days = (int) $due->diffInDays($now);
            $items[] = [
                'type'      => 'milestone_overdue',
                'severity'  => $days > 7 ? 'high' : ($days > 2 ? 'medium' : 'low'),
                'project'   => $this->projectRef($p),
                'milestone' => ['id' => (int) $m->id, 'title' => $m->title, 'status' => $m->status],
                'since'     => $due->toIso8601String(),
                'days'      => $days,
                'can_act'   => isset($manageMilestones[(int) $m->project_id]),
            ];
        }

        $endOfToday = $now->copy()->endOfDay();
        foreach ($meetings as $mt) {
            $starts = Carbon::parse($mt->starts_at, 'UTC');
            if ($starts->gt($endOfToday)) {
                continue;
            }
            $p = $byId[(int) $mt->project_id] ?? null;
            if (!$p) {
                continue;
            }
            $items[] = [
                'type'     => 'meeting_today',
                'severity' => 'medium',
                'project'  => $this->projectRef($p),
                'meeting'  => ['id' => (int) $mt->id, 'title' => $mt->title, 'starts_at' => $starts->toIso8601String(), 'mode' => $mt->mode],
                'since'    => $starts->toIso8601String(),
                'days'     => 0,
                'can_act'  => isset($manageMeetings[(int) $mt->project_id]),
            ];
        }

        usort($items, fn ($a, $b) => [self::SEVERITY_WEIGHT[$b['severity']], $b['days']] <=> [self::SEVERITY_WEIGHT[$a['severity']], $a['days']]);

        return array_slice($items, 0, self::URGENT_LIMIT);
    }

    // ------------------------------------------------------------------ at risk

    /** @return array<int,array<string,mixed>> */
    private function atRisk(array $projects, array $perProject, Carbon $now): array
    {
        $out = [];
        foreach ($projects as $p) {
            if (in_array($p->status, ['published', 'rejected'], true)) {
                continue;
            }
            $pid = (int) $p->id;
            $stats = $perProject[$pid] ?? [];
            $score = 0;
            $reasons = [];

            $overdue = (int) ($stats['overdue'] ?? 0);
            if ($overdue > 0) {
                $score += min(60, $overdue * 30);
                $reasons[] = ['code' => 'overdue_milestones', 'count' => $overdue];
            }

            $lastTouch = Carbon::parse($p->updated_at ?: $p->created_at, 'UTC');
            $idle = (int) $lastTouch->diffInDays($now);
            if ($idle >= 30) {
                $score += 35;
                $reasons[] = ['code' => 'inactive', 'days' => $idle];
            } elseif ($idle >= self::STALE_DAYS) {
                $score += 20;
                $reasons[] = ['code' => 'inactive', 'days' => $idle];
            }

            if (in_array($p->status, ['submitted', 'under_review'], true) && $idle > self::REVIEW_WAIT_DAYS) {
                $score += 25;
                $reasons[] = ['code' => 'waiting_review', 'days' => $idle];
            }

            $cr = (int) ($stats['change_requests'] ?? 0);
            if ($cr > 0) {
                $score += min(20, $cr * 10);
                $reasons[] = ['code' => 'open_change_requests', 'count' => $cr];
            }

            $rework = (int) ($stats['rework'] ?? 0);
            if ($rework > 0) {
                $score += min(20, $rework * 10);
                $reasons[] = ['code' => 'rework_milestones', 'count' => $rework];
            }

            if (empty($stats['total']) && Carbon::parse($p->created_at, 'UTC')->diffInDays($now) > 21) {
                $score += 10;
                $reasons[] = ['code' => 'no_milestones'];
            }

            if ($score >= 30) {
                $out[] = [
                    'project' => $this->projectRef($p),
                    'score'   => min(100, $score),
                    'level'   => $score >= 60 ? 'high' : 'medium',
                    'reasons' => $reasons,
                ];
            }
        }

        usort($out, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($out, 0, self::RISK_LIMIT);
    }

    // ------------------------------------------------------------------ upcoming

    /** @return array<int,array<string,mixed>> */
    private function upcoming($milestones, $meetings, array $byId, Carbon $now): array
    {
        $until = $now->copy()->addDays(self::UPCOMING_DAYS);
        $items = [];

        foreach ($milestones as $m) {
            if (!$m->due_at || !in_array($m->status, ['pending', 'rework', 'submitted'], true)) {
                continue;
            }
            $due = Carbon::parse($m->due_at, 'UTC');
            if ($due->lt($now) || $due->gt($until)) {
                continue;
            }
            $p = $byId[(int) $m->project_id] ?? null;
            if (!$p) {
                continue;
            }
            $items[] = [
                'type'    => 'milestone',
                'at'      => $due->toIso8601String(),
                'title'   => $m->title,
                'status'  => $m->status,
                'project' => $this->projectRef($p),
                'ref_id'  => (int) $m->id,
            ];
        }

        foreach ($meetings as $mt) {
            $p = $byId[(int) $mt->project_id] ?? null;
            if (!$p) {
                continue;
            }
            $items[] = [
                'type'    => 'meeting',
                'at'      => Carbon::parse($mt->starts_at, 'UTC')->toIso8601String(),
                'title'   => $mt->title,
                'status'  => 'scheduled',
                'mode'    => $mt->mode,
                'project' => $this->projectRef($p),
                'ref_id'  => (int) $mt->id,
            ];
        }

        usort($items, fn ($a, $b) => strcmp($a['at'], $b['at']));

        return array_slice($items, 0, self::UPCOMING_LIMIT);
    }

    // ------------------------------------------------------------------ activity

    /** @return array<int,array<string,mixed>> */
    private function recentActivity(array $ids, array $byId, int $userId): array
    {
        $events = [];

        $approvals = DB::table('project_approvals as a')->leftJoin('users as u', 'u.id', '=', 'a.reviewer_id')
            ->whereIn('a.project_id', $ids)->whereNotNull('a.decided_at')->where('a.decision', '!=', 'pending')
            ->orderByDesc('a.decided_at')->limit(self::ACTIVITY_LIMIT)
            ->get(['a.project_id', 'a.decision', 'a.stage', 'a.decided_at', 'a.reviewer_id', 'u.full_name']);
        foreach ($approvals as $r) {
            $events[] = ['type' => 'decision', 'at' => $this->iso($r->decided_at), 'project_id' => (int) $r->project_id,
                'actor_name' => $r->full_name, 'by_me' => (int) $r->reviewer_id === $userId, 'detail' => ['decision' => $r->decision, 'stage' => $r->stage]];
        }

        $comments = DB::table('project_supervisor_comments as c')->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->whereIn('c.project_id', $ids)->where('c.user_id', '!=', $userId)
            ->orderByDesc('c.created_at')->limit(self::ACTIVITY_LIMIT)
            ->get(['c.project_id', 'c.kind', 'c.author_role', 'c.created_at', 'u.full_name']);
        foreach ($comments as $r) {
            $events[] = ['type' => 'comment', 'at' => $this->iso($r->created_at), 'project_id' => (int) $r->project_id,
                'actor_name' => $r->full_name, 'by_me' => false, 'detail' => ['kind' => $r->kind, 'role' => $r->author_role]];
        }

        $submitted = DB::table('project_milestones as m')->leftJoin('users as u', 'u.id', '=', 'm.submitted_by')
            ->whereIn('m.project_id', $ids)->whereNotNull('m.submitted_at')
            ->orderByDesc('m.submitted_at')->limit(self::ACTIVITY_LIMIT)
            ->get(['m.project_id', 'm.title', 'm.status', 'm.submitted_at', 'u.full_name']);
        foreach ($submitted as $r) {
            $events[] = ['type' => 'milestone_submitted', 'at' => $this->iso($r->submitted_at), 'project_id' => (int) $r->project_id,
                'actor_name' => $r->full_name, 'by_me' => false, 'detail' => ['title' => $r->title, 'status' => $r->status]];
        }

        $graded = DB::table('project_grades')->whereIn('project_id', $ids)->where('status', 'final')->whereNotNull('graded_at')
            ->orderByDesc('graded_at')->limit(self::ACTIVITY_LIMIT)
            ->get(['project_id', 'graded_at', 'graded_by', 'letter_grade']);
        foreach ($graded as $r) {
            $events[] = ['type' => 'grade', 'at' => $this->iso($r->graded_at), 'project_id' => (int) $r->project_id,
                'actor_name' => null, 'by_me' => (int) $r->graded_by === $userId, 'detail' => ['letter' => $r->letter_grade]];
        }

        usort($events, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));
        $events = array_slice($events, 0, self::ACTIVITY_LIMIT);

        foreach ($events as &$e) {
            $p = $byId[$e['project_id']] ?? null;
            $e['project'] = $p ? $this->projectRef($p) : null;
            unset($e['project_id']);
        }
        unset($e);

        return $events;
    }

    // ------------------------------------------------------------------ charts

    /** @return array<int,array{week:string,decisions:int,milestone_reviews:int,new_projects:int}> */
    private function weeklyActivity(array $ids, int $userId, Carbon $now): array
    {
        $weeks = [];
        $start = $now->copy()->startOfWeek()->subWeeks(self::WEEKS - 1);
        for ($i = 0; $i < self::WEEKS; $i++) {
            $weeks[$start->copy()->addWeeks($i)->toDateString()] = ['week' => $start->copy()->addWeeks($i)->toDateString(), 'decisions' => 0, 'milestone_reviews' => 0, 'new_projects' => 0];
        }
        $from = $start->toDateTimeString();

        $bucket = function (?string $value) use ($weeks): ?string {
            if (!$value) {
                return null;
            }
            $key = Carbon::parse($value, 'UTC')->startOfWeek()->toDateString();
            return array_key_exists($key, $weeks) ? $key : null;
        };

        foreach (DB::table('project_approvals')->whereIn('project_id', $ids)->where('reviewer_id', $userId)
            ->whereNotNull('decided_at')->where('decision', '!=', 'pending')->where('decided_at', '>=', $from)->pluck('decided_at') as $v) {
            if ($k = $bucket((string) $v)) {
                $weeks[$k]['decisions']++;
            }
        }
        foreach (DB::table('project_milestones')->whereIn('project_id', $ids)->where('reviewed_by', $userId)
            ->whereNotNull('reviewed_at')->where('reviewed_at', '>=', $from)->pluck('reviewed_at') as $v) {
            if ($k = $bucket((string) $v)) {
                $weeks[$k]['milestone_reviews']++;
            }
        }
        foreach (DB::table('projects')->whereIn('id', $ids)->where('created_at', '>=', $from)->pluck('created_at') as $v) {
            if ($k = $bucket((string) $v)) {
                $weeks[$k]['new_projects']++;
            }
        }

        return array_values($weeks);
    }

    /** @return array<int,array{bucket:string,count:int}> */
    private function gradeBuckets(array $pcts): array
    {
        $b = ['lt50' => 0, '50_64' => 0, '65_74' => 0, '75_84' => 0, 'gte85' => 0];
        foreach ($pcts as $v) {
            if ($v < 50) {
                $b['lt50']++;
            } elseif ($v < 65) {
                $b['50_64']++;
            } elseif ($v < 75) {
                $b['65_74']++;
            } elseif ($v < 85) {
                $b['75_84']++;
            } else {
                $b['gte85']++;
            }
        }
        return array_map(fn ($k, $v) => ['bucket' => $k, 'count' => $v], array_keys($b), array_values($b));
    }

    /** @return array<int,array{faculty:string,count:int}> */
    private function facultyDistribution(array $projects): array
    {
        $counts = [];
        foreach ($projects as $p) {
            $name = trim((string) ($p->owner_faculty ?? ''));
            $name = $name !== '' ? $name : '—';
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }
        arsort($counts);
        $out = [];
        foreach (array_slice($counts, 0, 6, true) as $name => $count) {
            $out[] = ['faculty' => (string) $name, 'count' => $count];
        }
        return $out;
    }

    // ------------------------------------------------------------------ helpers

    /** متوسط ساعات مراجعة المشرف للمراحل المسلّمة (آخر 90 يوم). null لو مفيش بيانات. */
    private function avgReviewHours(array $ids, int $userId, Carbon $now): ?float
    {
        $rows = DB::table('project_milestones')->whereIn('project_id', $ids)->where('reviewed_by', $userId)
            ->whereNotNull('submitted_at')->whereNotNull('reviewed_at')
            ->where('reviewed_at', '>=', $now->copy()->subDays(90)->toDateTimeString())
            ->get(['submitted_at', 'reviewed_at']);

        $hours = [];
        foreach ($rows as $r) {
            $diff = Carbon::parse($r->submitted_at, 'UTC')->diffInMinutes(Carbon::parse($r->reviewed_at, 'UTC'), false);
            if ($diff >= 0) {
                $hours[] = $diff / 60;
            }
        }

        return $hours ? round(array_sum($hours) / count($hours), 1) : null;
    }

    private function anyAssignmentHas(object $supervisor, array $globalPermissions, string $permission): bool
    {
        return $this->assignments->projectIdsWithPermission($supervisor->id, (int) $supervisor->university_id, $globalPermissions, $permission) !== []
            || $this->assignments->studentUserIdsWithPermission($supervisor->id, (int) $supervisor->university_id, $globalPermissions, $permission) !== [];
    }

    /** @return array<string,mixed> */
    private function projectRef(object $p): array
    {
        return [
            'id'         => (int) $p->id,
            'uuid'       => $p->uuid,
            'title_ar'   => $p->title_ar,
            'title_en'   => $p->title_en,
            'owner_name' => $p->owner_name ?? null,
            'status'     => $p->status,
        ];
    }

    private function iso($value): ?string
    {
        return $value ? Carbon::parse((string) $value, 'UTC')->toIso8601String() : null;
    }

    /** @return array<int,array<string,mixed>> */
    private function toList(array $counts, string $key): array
    {
        $out = [];
        foreach ($counts as $k => $v) {
            $out[] = [$key => (string) $k, 'count' => (int) $v];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function emptyKpis(int $students): array
    {
        return [
            'students' => $students, 'projects' => 0, 'pending_review' => 0, 'approved' => 0, 'rejected' => 0,
            'milestones_total' => 0, 'milestones_overdue' => 0, 'milestones_awaiting' => 0, 'milestones_due_soon' => 0,
            'milestones_done_pct' => null, 'open_comments' => 0, 'open_change_requests' => 0, 'upcoming_meetings' => 0,
            'graded_projects' => 0, 'avg_grade_pct' => null, 'avg_review_hours' => null,
        ];
    }

    /** @return array<string,mixed> */
    private function emptyCharts(Carbon $now): array
    {
        $weeks = [];
        $start = $now->copy()->startOfWeek()->subWeeks(self::WEEKS - 1);
        for ($i = 0; $i < self::WEEKS; $i++) {
            $weeks[] = ['week' => $start->copy()->addWeeks($i)->toDateString(), 'decisions' => 0, 'milestone_reviews' => 0, 'new_projects' => 0];
        }
        return [
            'status_distribution'  => [],
            'milestone_status'     => [],
            'weekly_activity'      => $weeks,
            'grade_distribution'   => $this->gradeBuckets([]),
            'faculty_distribution' => [],
        ];
    }
}
