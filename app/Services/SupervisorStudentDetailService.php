<?php

namespace App\Services;

use App\Repositories\SupervisorAssignmentRepository;
use Illuminate\Support\Facades\DB;

/**
 * عرض تفصيلي للطالب من ناحية المشرف — الدفعة 3.
 *
 * بتجمّع: بيانات الطالب + مشاريعه (اللي داخل نطاق المشرف بس) + المواد والدرجات النهائية المنشورة
 * + ملخص الحضور + آخر نشاط + المشرفين المشاركين في نطاقه + الملاحظات الخاصة.
 *
 * الصلاحيات (بتتحسب على الطالب نفسه من SupervisorAccessService):
 *   - view_students (متفحصة في البوابة): البروفايل الأساسي بس (اسم/إيميل/كلية/قسم/سنة/مجموعة/حالة).
 *   - view_student_details: باقي الأقسام (مشاريع/درجات/حضور/نشاط/GPA/آخر دخول/ملاحظات).
 *     من غيرها details_locked=true والأقسام فاضية.
 *   - manage_messages: can.message للفرونت (زر مراسلة الطالب).
 *
 * قواعد التسريب:
 *   - المشاريع: بس اللي المشرف نطاقه بيغطيها فعلًا (scopedProjects)، سواء الطالب مالكها أو عضو مقبول فيها.
 *     مشاريع الطالب الباقية مبتظهرش ولا حتى كعدّاد.
 *   - درجات المواد: course_final_grades بحالة published بس (المسودات مبتتعرضش).
 *   - النشاط: أحداث بيزنس معقولة (إنشاء مشروع/رفع ملف/قرار/رد على تعليق/تقييم نهائي/آخر دخول)
 *     — مش telemetry الـ clicks في user_activity_events.
 */
class SupervisorStudentDetailService
{
    private const ACTIVITY_LIMIT = 25;
    private const NOTES_LIMIT = 50;

    public function __construct(
        private SupervisorAssignmentRepository $assignments,
        private SupervisorStudentNoteService $notes,
        private SupervisorAccessService $access
    ) {
    }

    /**
     * @param object   $supervisor المشرف النشط (id/university_id/user_id)
     * @param object   $studentRow صف scopedStudents() (s.* + full_name/email/account_status/projects_count)
     * @param string[] $permissions الصلاحيات الفعلية للمشرف على الطالب ده
     * @return array<string,mixed>
     */
    public function build(object $supervisor, object $studentRow, array $permissions, int $viewerUserId): array
    {
        $canDetails = in_array('view_student_details', $permissions, true);
        $studentId = (int) $studentRow->id;
        $studentUserId = (int) $studentRow->user_id;

        $base = [
            'student'        => $this->profile($studentRow, $canDetails),
            'details_locked' => !$canDetails,
            'co_supervisors' => $this->coSupervisors($studentUserId, $viewerUserId),
            'permissions'    => array_values($permissions),
            'can'            => [
                'details' => $canDetails,
                'notes'   => $canDetails,
                'message' => in_array('manage_messages', $permissions, true),
            ],
        ];

        if (!$canDetails) {
            return $base + [
                'stats'      => null,
                'projects'   => [],
                'courses'    => [],
                'attendance' => null,
                'activity'   => [],
                'notes'      => [],
                'notes_meta' => null,
            ];
        }

        $projects   = $this->projects($supervisor, $studentUserId);
        $projectIds = array_map(fn (array $p) => (int) $p['id'], $projects);
        $courses    = $this->courses($studentId, (int) $supervisor->university_id);
        $attendance = $this->attendance($studentId, (int) $supervisor->university_id);
        $counts     = $this->notes->counts($studentUserId);

        $byStatus = [];
        foreach ($projects as $p) {
            $byStatus[$p['status']] = ($byStatus[$p['status']] ?? 0) + 1;
        }

        return $base + [
            'stats' => [
                'projects_total'     => count($projects),
                'projects_by_status' => $byStatus,
                'courses_total'      => count($courses),
                'attendance_rate'    => $attendance['attendance_rate'],
                'open_comments'      => $this->openComments($projectIds),
                'notes_total'        => $counts['total'],
            ],
            'projects'   => $projects,
            'courses'    => $courses,
            'attendance' => $attendance,
            'activity'   => $this->activity($studentUserId, $projectIds),
            'notes'      => $this->notes->list($studentUserId, $viewerUserId, self::NOTES_LIMIT),
            'notes_meta' => $counts + ['max_pinned' => SupervisorStudentNoteService::MAX_PINNED],
        ];
    }

    /** @return array<string,mixed> */
    private function profile(object $row, bool $canDetails): array
    {
        $userId = (int) $row->user_id;
        $user = DB::table('users')->where('id', $userId)->first(['avatar_path', 'last_login_at', 'created_at', 'preferred_language']);

        $faculty = $row->faculty_id ? DB::table('faculties')->where('id', $row->faculty_id)->first(['name_ar', 'name_en']) : null;
        $department = $row->department_id ? DB::table('departments')->where('id', $row->department_id)->first(['name_ar', 'name_en']) : null;
        $group = $row->group_id ? DB::table('student_groups')->where('id', $row->group_id)->value('name') : null;

        $profile = [
            'id'                => (int) $row->id,
            'user_id'           => $userId,
            'full_name'         => $row->full_name,
            'email'             => $row->email,
            'avatar_path'       => $user->avatar_path ?? null,
            'account_status'    => $row->account_status,
            'student_number'    => $row->student_number,
            'faculty'           => $row->faculty,
            'faculty_name_ar'   => $faculty->name_ar ?? null,
            'faculty_name_en'   => $faculty->name_en ?? null,
            'department'        => $row->department,
            'department_name_ar' => $department->name_ar ?? null,
            'department_name_en' => $department->name_en ?? null,
            'academic_year'     => $row->academic_year !== null ? (int) $row->academic_year : null,
            'current_semester'  => $row->current_semester !== null ? (int) $row->current_semester : null,
            'group_name'        => $group,
        ];

        if ($canDetails) {
            $profile += [
                'gpa'                      => $row->gpa !== null ? (float) $row->gpa : null,
                'bio'                      => $row->bio,
                'skills'                   => $this->jsonList($row->skills),
                'social_links'             => $this->jsonList($row->social_links),
                'study_start_date'         => $row->study_start_date,
                'expected_graduation_date' => $row->expected_graduation_date,
                'last_login_at'            => $user->last_login_at ?? null,
                'joined_at'                => $user->created_at ?? null,
            ];
        }

        return $profile;
    }

    /** @return mixed students.skills/social_links بتيجي JSON string من DB::select (من غير casts). */
    private function jsonList($value)
    {
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
        }

        return is_array($value) ? $value : null;
    }

    /**
     * مشاريع الطالب (مالك أو عضو مقبول) اللي داخل نطاق المشرف بس.
     * @return array<int,array<string,mixed>>
     */
    private function projects(object $supervisor, int $studentUserId): array
    {
        $memberRoles = DB::table('project_team_members')
            ->where('user_id', $studentUserId)->where('status', 'accepted')
            ->pluck('role', 'project_id')->all();

        $rows = [];
        foreach ($this->assignments->scopedProjects($supervisor->id, $supervisor->university_id) as $p) {
            $isOwner = (int) $p->owner_id === $studentUserId;
            if (!$isOwner && !isset($memberRoles[(int) $p->id])) {
                continue;
            }
            $rows[(int) $p->id] = [
                'id'          => (int) $p->id,
                'uuid'        => $p->uuid,
                'title_ar'    => $p->title_ar,
                'title_en'    => $p->title_en,
                'status'      => $p->status,
                'category'    => $p->category ?? null,
                'my_role'     => $isOwner ? 'owner' : $memberRoles[(int) $p->id],
                'owner_name'  => $p->owner_name ?? null,
                'review_round' => (int) ($p->review_round ?? 0),
                'created_at'  => $p->created_at,
                'updated_at'  => $p->updated_at ?? null,
                'grade'       => null,
            ];
        }

        if ($rows) {
            $grades = DB::table('project_grades')->whereIn('project_id', array_keys($rows))
                ->get(['project_id', 'total_score', 'max_score', 'letter_grade', 'status']);
            foreach ($grades as $g) {
                $rows[(int) $g->project_id]['grade'] = [
                    'total_score'  => $g->total_score !== null ? (float) $g->total_score : null,
                    'max_score'    => (float) $g->max_score,
                    'letter_grade' => $g->letter_grade,
                    'status'       => $g->status,
                ];
            }
        }

        usort($rows, fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return array_values($rows);
    }

    /**
     * المواد المسجّل فيها الطالب + الدرجة النهائية المنشورة (لو فيه) + حضوره في كل مادة.
     * @return array<int,array<string,mixed>>
     */
    private function courses(int $studentId, int $universityId): array
    {
        $rows = DB::table('course_enrollments as e')
            ->join('courses as c', 'c.id', '=', 'e.course_id')
            ->leftJoin('course_final_grades as f', function ($j) {
                $j->on('f.course_id', '=', 'e.course_id')->on('f.student_id', '=', 'e.student_id')->where('f.status', '=', 'published');
            })
            ->where('e.student_id', $studentId)->where('c.university_id', $universityId)
            ->orderBy('c.code')
            ->get(['c.id', 'c.code', 'c.name_en', 'c.name_ar', 'c.credit_hours', 'c.academic_year', 'c.semester', 'c.status as course_status',
                'f.percentage', 'f.letter', 'f.grade_points', 'f.is_fail', 'f.deprived', 'f.points_earned', 'f.points_total', 'f.id as final_id']);

        $att = $this->attendanceByCourse($studentId);

        return $rows->map(function ($c) use ($att) {
            $a = $att[(int) $c->id] ?? null;

            return [
                'id'            => (int) $c->id,
                'code'          => $c->code,
                'name_en'       => $c->name_en,
                'name_ar'       => $c->name_ar,
                'credit_hours'  => $c->credit_hours !== null ? (int) $c->credit_hours : null,
                'academic_year' => $c->academic_year !== null ? (int) $c->academic_year : null,
                'semester'      => $c->semester !== null ? (int) $c->semester : null,
                'status'        => $c->course_status,
                'final_grade'   => $c->final_id ? [
                    'percentage'    => (float) $c->percentage,
                    'letter'        => $c->letter,
                    'grade_points'  => $c->grade_points !== null ? (float) $c->grade_points : null,
                    'points_earned' => (float) $c->points_earned,
                    'points_total'  => (float) $c->points_total,
                    'is_fail'       => (bool) $c->is_fail,
                    'deprived'      => (bool) $c->deprived,
                ] : null,
                'attendance'    => $a,
            ];
        })->all();
    }

    /**
     * عدّ الحضور لكل مادة (من غير الجلسات الملغاة voided_at، نفس منطق CourseAttendanceService::counts).
     * @return array<int,array{total:int,present:int,late:int,absent:int,excused:int,absent_percent:float}>
     */
    private function attendanceByCourse(int $studentId): array
    {
        $rows = DB::table('attendance_records as r')
            ->join('attendance_windows as w', 'w.id', '=', 'r.window_id')
            ->where('r.student_id', $studentId)->whereNull('w.voided_at')
            ->select('r.course_id', 'r.status', DB::raw('COUNT(*) as n'))
            ->groupBy('r.course_id', 'r.status')->get();

        $out = [];
        foreach ($rows as $r) {
            $o = &$out[(int) $r->course_id];
            $o ??= ['total' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0, 'absent_percent' => 0.0];
            if (array_key_exists($r->status, $o)) {
                $o[$r->status] = (int) $r->n;
            }
            $o['total'] += (int) $r->n;
            unset($o);
        }
        foreach ($out as &$o) {
            $counted = $o['total'] - $o['excused'];
            $o['absent_percent'] = $counted > 0 ? round($o['absent'] / $counted * 100, 1) : 0.0;
        }
        unset($o);

        return $out;
    }

    /** @return array{total:int,present:int,late:int,absent:int,excused:int,attendance_rate:?float,absent_percent:float} */
    private function attendance(int $studentId, int $universityId): array
    {
        $sum = ['total' => 0, 'present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0];

        $courseIds = DB::table('course_enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
            ->where('e.student_id', $studentId)->where('c.university_id', $universityId)->pluck('c.id')->map(fn ($v) => (int) $v)->all();

        foreach ($this->attendanceByCourse($studentId) as $courseId => $a) {
            if (!in_array($courseId, $courseIds, true)) {
                continue;
            }
            foreach (array_keys($sum) as $k) {
                $sum[$k] += $a[$k];
            }
        }

        $counted = $sum['total'] - $sum['excused'];

        return $sum + [
            'attendance_rate' => $counted > 0 ? round(($sum['present'] + $sum['late']) / $counted * 100, 1) : null,
            'absent_percent'  => $counted > 0 ? round($sum['absent'] / $counted * 100, 1) : 0.0,
        ];
    }

    /** @param int[] $projectIds */
    private function openComments(array $projectIds): int
    {
        if (!$projectIds) {
            return 0;
        }

        return (int) DB::table('project_supervisor_comments')
            ->whereIn('project_id', $projectIds)->whereNull('parent_id')->whereNull('resolved_at')->count();
    }

    /**
     * آخر الأحداث (الأحدث الأول). كل مصدر محدود بـ ACTIVITY_LIMIT قبل الدمج.
     * @param int[] $projectIds مشاريع الطالب داخل النطاق (الأحداث المرتبطة بمشروع مقصورة عليها)
     * @return array<int,array<string,mixed>>
     */
    private function activity(int $studentUserId, array $projectIds): array
    {
        $events = [];
        $lim = self::ACTIVITY_LIMIT;

        if ($projectIds) {
            $titles = DB::table('projects')->whereIn('id', $projectIds)->get(['id', 'uuid', 'title_ar', 'title_en', 'owner_id', 'created_at'])->keyBy('id');
            $ref = fn (int $pid) => [
                'project_uuid'     => $titles[$pid]->uuid ?? null,
                'project_title_ar' => $titles[$pid]->title_ar ?? null,
                'project_title_en' => $titles[$pid]->title_en ?? null,
            ];

            foreach ($titles as $t) {
                if ((int) $t->owner_id === $studentUserId) {
                    $events[] = ['type' => 'project_created', 'at' => $t->created_at, 'meta' => []] + $ref((int) $t->id);
                }
            }

            $files = DB::table('project_files')->whereIn('project_id', $projectIds)->where('uploaded_by', $studentUserId)
                ->orderByDesc('created_at')->limit($lim)->get(['project_id', 'original_name', 'version', 'file_type', 'created_at']);
            foreach ($files as $f) {
                $events[] = ['type' => 'file_uploaded', 'at' => $f->created_at, 'meta' => [
                    'name' => $f->original_name, 'version' => (int) $f->version, 'file_type' => $f->file_type,
                ]] + $ref((int) $f->project_id);
            }

            $decisions = DB::table('project_approvals')->whereIn('project_id', $projectIds)->where('decision', '!=', 'pending')
                ->whereNotNull('decided_at')->orderByDesc('decided_at')->limit($lim)->get(['project_id', 'stage', 'decision', 'decided_at']);
            foreach ($decisions as $d) {
                $events[] = ['type' => 'decision', 'at' => $d->decided_at, 'meta' => [
                    'stage' => $d->stage, 'decision' => $d->decision,
                ]] + $ref((int) $d->project_id);
            }

            $replies = DB::table('project_supervisor_comments')->whereIn('project_id', $projectIds)
                ->where('user_id', $studentUserId)->where('author_role', 'team')
                ->orderByDesc('created_at')->limit($lim)->get(['project_id', 'kind', 'parent_id', 'body', 'created_at']);
            foreach ($replies as $c) {
                $events[] = ['type' => 'comment_reply', 'at' => (string) $c->created_at, 'meta' => [
                    'is_reply' => $c->parent_id !== null, 'excerpt' => mb_substr((string) $c->body, 0, 140),
                ]] + $ref((int) $c->project_id);
            }

            $grades = DB::table('project_grades')->whereIn('project_id', $projectIds)->where('status', 'final')->whereNotNull('graded_at')
                ->orderByDesc('graded_at')->limit($lim)->get(['project_id', 'total_score', 'max_score', 'letter_grade', 'graded_at']);
            foreach ($grades as $g) {
                $events[] = ['type' => 'grade_final', 'at' => $g->graded_at, 'meta' => [
                    'total_score' => $g->total_score !== null ? (float) $g->total_score : null,
                    'max_score'   => (float) $g->max_score, 'letter_grade' => $g->letter_grade,
                ]] + $ref((int) $g->project_id);
            }
        }

        $lastLogin = DB::table('users')->where('id', $studentUserId)->value('last_login_at');
        if ($lastLogin) {
            $events[] = ['type' => 'login', 'at' => $lastLogin, 'meta' => []];
        }

        usort($events, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));

        return array_slice($events, 0, $lim);
    }

    /**
     * مشرفو الطالب الشغالين (نطاقهم بيغطيه) — عشان المشرف يعرف مين تاني بيشوف الملاحظات الخاصة.
     * الإيميل مش بيترجّع هنا (اسم + is_me بس).
     * @return array<int,array{id:int,user_id:int,full_name:string,is_me:bool}>
     */
    private function coSupervisors(int $studentUserId, int $viewerUserId): array
    {
        return array_map(fn ($s) => [
            'id'        => (int) $s->id,
            'user_id'   => (int) $s->user_id,
            'full_name' => $s->full_name,
            'is_me'     => (int) $s->user_id === $viewerUserId,
        ], $this->assignments->supervisorsForStudent($studentUserId));
    }
}
