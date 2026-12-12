<?php

namespace App\Services;

use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * تقارير المشرف وتصديرها — الدفعة 5.
 *
 * 8 داتاسيتس + "all" (تصدير مجمّع): overview / projects / students / milestones / meetings / decisions / grades / scopes.
 * كل داتاسيت بيرجّع [title, header, rows] جاهزين لـ ExportFileBuilder (نفس شكل تصدير تحليلات الجامعة)،
 * ومترجمين بالعربي لو lang=ar (العناوين وأسماء الأعمدة والقيم الثابتة زي الحالة/القرار؛ أسماء الناس والمشاريع زي ما هي).
 *
 * الصلاحيات (بتتحسب على كل مشروع/طالب بالذات، مش على المشرف كله):
 *   - المعاينة (preview) = view_reports على المشروع.
 *   - التصدير (export)   = export_data على المشروع.
 *   - داتاسيت الطلاب بيتطلب كمان view_student_details على الطالب (نفس قاعدة صفحة الطالب).
 *   - المشروع اللي مفيهوش الصلاحية المطلوبة مبيظهرش خالص في أي صف ولا في أي إجمالي.
 * الفلاتر: status (حالة المشروع)، project (uuid)، from/to (YYYY-MM-DD على تاريخ الداتاسيت الأساسي).
 */
class SupervisorReportService
{
    public const DATASETS = ['overview', 'projects', 'students', 'milestones', 'meetings', 'decisions', 'grades', 'scopes'];
    public const EXPORT_DATASETS = ['overview', 'projects', 'students', 'milestones', 'meetings', 'decisions', 'grades', 'scopes', 'all'];
    public const PREVIEW_LIMIT = 200;
    public const EXPORT_LIMIT = 20000;

    /** @var array<string,array{0:string,1:string}> [en, ar] */
    private const L = [
        'Supervisor Overview' => ['Supervisor Overview', 'نظرة عامة للمشرف'],
        'Projects Report' => ['Projects Report', 'تقرير المشاريع'],
        'Students Report' => ['Students Report', 'تقرير الطلاب'],
        'Milestones Report' => ['Milestones Report', 'تقرير المراحل'],
        'Meetings Report' => ['Meetings Report', 'تقرير اجتماعات الإشراف'],
        'Decisions Report' => ['Decisions Report', 'تقرير القرارات'],
        'Grades Report' => ['Grades Report', 'تقرير الدرجات'],
        'Scopes Report' => ['Scopes Report', 'تقرير النطاقات والصلاحيات'],
        'Combined Report' => ['Supervisor Combined Report', 'التقرير المجمّع للمشرف'],
        'Metric' => ['Metric', 'المؤشر'], 'Value' => ['Value', 'القيمة'],
        'Project' => ['Project', 'المشروع'], 'Student' => ['Student', 'الطالب'],
        'Student Number' => ['Student Number', 'الرقم الجامعي'], 'Email' => ['Email', 'البريد الإلكتروني'],
        'Faculty' => ['Faculty', 'الكلية'], 'Department' => ['Department', 'القسم'],
        'Academic Year' => ['Academic Year', 'الفرقة'], 'Status' => ['Status', 'الحالة'],
        'Milestones' => ['Milestones (approved/total)', 'المراحل (المعتمدة/الكل)'],
        'Overdue Milestones' => ['Overdue Milestones', 'مراحل متأخرة'],
        'Open Comments' => ['Open Comments', 'تعليقات مفتوحة'],
        'Grade %' => ['Grade %', 'الدرجة %'], 'Letter' => ['Letter', 'التقدير'],
        'Last Update' => ['Last Update', 'آخر تحديث'], 'Projects' => ['Projects', 'المشاريع'],
        'Approved Projects' => ['Approved Projects', 'مشاريع معتمدة'], 'Avg Grade %' => ['Avg Grade %', 'متوسط الدرجات %'],
        'GPA' => ['GPA', 'المعدل التراكمي'],
        'Milestone' => ['Milestone', 'المرحلة'], 'Due Date' => ['Due Date', 'موعد التسليم'],
        'Submitted At' => ['Submitted At', 'وقت التسليم'], 'Reviewed At' => ['Reviewed At', 'وقت المراجعة'],
        'Days Late' => ['Days Late', 'أيام التأخير'], 'Weight' => ['Weight', 'الوزن'],
        'Meeting' => ['Meeting', 'الاجتماع'], 'Starts At' => ['Starts At', 'يبدأ في'],
        'Duration (min)' => ['Duration (min)', 'المدة (دقيقة)'], 'Mode' => ['Mode', 'النوع'],
        'Attendees' => ['Attendees', 'المدعوّون'], 'Attended' => ['Attended', 'الحاضرون'],
        'Date' => ['Date', 'التاريخ'], 'Type' => ['Type', 'النوع'], 'Decision' => ['Decision', 'القرار'],
        'Comments' => ['Comments', 'الملاحظات'], 'Score' => ['Score', 'الدرجة'], 'Max Marks' => ['Max Marks', 'الدرجة العظمى'],
        'Percentage' => ['Percentage', 'النسبة %'], 'Graded At' => ['Graded At', 'وقت التقييم'],
        'Scope Type' => ['Scope Type', 'نوع النطاق'], 'Scope' => ['Scope', 'النطاق'],
        'Permissions' => ['Permissions', 'الصلاحيات'], 'Inherited' => ['Inherited from account', 'موروثة من الحساب'],
        'Own' => ['Own permissions', 'خاصة بالإسناد'],
        // مؤشرات الـ overview
        'Students count' => ['Students', 'الطلاب'], 'Projects count' => ['Projects', 'المشاريع'],
        'Pending review' => ['Pending review', 'بانتظار المراجعة'], 'Approved count' => ['Approved / Published', 'معتمدة / منشورة'],
        'Rejected count' => ['Rejected', 'مرفوضة'], 'Milestones total' => ['Milestones (total)', 'المراحل (الإجمالي)'],
        'Milestones overdue' => ['Milestones overdue', 'مراحل متأخرة'], 'Milestones awaiting' => ['Milestones awaiting review', 'مراحل بانتظار المراجعة'],
        'Milestones done %' => ['Milestones approved %', 'نسبة المراحل المعتمدة %'], 'Open change requests' => ['Open change requests', 'طلبات تعديل مفتوحة'],
        'Upcoming meetings' => ['Upcoming meetings (14 days)', 'اجتماعات قادمة (14 يوم)'], 'Graded projects' => ['Graded projects', 'مشاريع مُقيَّمة'],
        'Avg grade' => ['Average grade %', 'متوسط الدرجات %'], 'Avg review hours' => ['Avg milestone review time (hours)', 'متوسط زمن مراجعة المرحلة (ساعة)'],
        // أنواع/قيم
        'project_decision' => ['Project decision', 'قرار مشروع'], 'milestone_review' => ['Milestone review', 'مراجعة مرحلة'],
        'draft' => ['Draft', 'مسودة'], 'submitted' => ['Submitted', 'مُسلَّم'], 'under_review' => ['Under review', 'قيد المراجعة'],
        'approved' => ['Approved', 'معتمد'], 'published' => ['Published', 'منشور'], 'rejected' => ['Rejected', 'مرفوض'],
        'changes_requested' => ['Changes requested', 'مطلوب تعديل'], 'pending' => ['Pending', 'قيد الانتظار'], 'rework' => ['Rework', 'يحتاج تعديل'],
        'scheduled' => ['Scheduled', 'مجدول'], 'completed' => ['Completed', 'مكتمل'], 'cancelled' => ['Cancelled', 'ملغي'],
        'in_person' => ['In person', 'حضوري'], 'online' => ['Online', 'أونلاين'],
        'faculty' => ['Faculty', 'كلية'], 'department' => ['Department', 'قسم'], 'academic_year' => ['Academic year', 'فرقة'],
        'group' => ['Group', 'مجموعة'], 'project' => ['Project', 'مشروع'],
        'view_students' => ['View students', 'عرض الطلاب'], 'view_student_details' => ['Student details', 'تفاصيل الطالب'],
        'manage_projects' => ['Review projects', 'مراجعة المشاريع'], 'grade_projects' => ['Grade', 'التقييم'],
        'view_project_files' => ['Project files', 'ملفات المشروع'], 'comment_projects' => ['Comments', 'التعليقات'],
        'manage_milestones' => ['Milestones', 'المراحل'], 'manage_meetings' => ['Meetings', 'الاجتماعات'],
        'manage_messages' => ['Messages', 'الرسائل'], 'view_reports' => ['Reports', 'التقارير'], 'export_data' => ['Export', 'التصدير'],
    ];

    private string $lang = 'en';

    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments,
        private SupervisorDashboardService $dashboard
    ) {
    }

    /** @return string[] أسماء الداتاسيتس المتاحة (للـ catalog). */
    public function catalog(): array
    {
        return self::EXPORT_DATASETS;
    }

    /**
     * @param string $permission view_reports (معاينة) | export_data (تصدير)
     * @param array{status?:?string,project?:?string,from?:?string,to?:?string} $filters
     * @return array{title:string,header:array<int,string>,rows:array<int,array<int,mixed>>}
     */
    public function dataset(object $supervisor, int $userId, string $dataset, array $filters, string $permission, string $lang, int $limit): array
    {
        $this->lang = $lang === 'ar' ? 'ar' : 'en';
        $ctx = $this->context($supervisor, $userId, $permission, $filters);

        return match ($dataset) {
            'overview'   => $this->overview($supervisor, $userId, $ctx),
            'projects'   => $this->projects($ctx, $limit),
            'students'   => $this->students($ctx, $limit),
            'milestones' => $this->milestones($ctx, $filters, $limit),
            'meetings'   => $this->meetings($ctx, $filters, $limit),
            'decisions'  => $this->decisions($ctx, $userId, $filters, $limit),
            'grades'     => $this->grades($ctx, $filters, $limit),
            'scopes'     => $this->scopes($supervisor, $ctx),
            default      => throw new \InvalidArgumentException('Unknown dataset.'),
        };
    }

    /**
     * كل الداتاسيتس في جدول واحد لكل واحد (للتصدير المجمّع all).
     * @return array<int,array{title:string,header:array,rows:array}>
     */
    public function all(object $supervisor, int $userId, array $filters, string $permission, string $lang, int $limit): array
    {
        $tables = [];
        foreach (self::DATASETS as $ds) {
            $tables[] = $this->dataset($supervisor, $userId, $ds, $filters, $permission, $lang, $limit);
        }
        return $tables;
    }

    /** لو المشرف عنده الصلاحية دي على أي حاجة في نطاقه. */
    public function hasPermission(object $supervisor, int $userId, string $permission): bool
    {
        $global = $this->supervisors->permissionsForUser($userId);
        $uni = (int) $supervisor->university_id;
        return $this->assignments->projectIdsWithPermission($supervisor->id, $uni, $global, $permission) !== []
            || $this->assignments->studentUserIdsWithPermission($supervisor->id, $uni, $global, $permission) !== [];
    }

    // ------------------------------------------------------------------ context

    /**
     * @return array{projects:array<int,object>,ids:int[],students:int[],byOwner:array<int,object>}
     */
    private function context(object $supervisor, int $userId, string $permission, array $filters): array
    {
        $uni = (int) $supervisor->university_id;
        $global = $this->supervisors->permissionsForUser($userId);

        $allowed = array_flip($this->assignments->projectIdsWithPermission($supervisor->id, $uni, $global, $permission));
        $detailUsers = array_flip($this->assignments->studentUserIdsWithPermission($supervisor->id, $uni, $global, 'view_student_details'));
        $permUsers = array_flip($this->assignments->studentUserIdsWithPermission($supervisor->id, $uni, $global, $permission));

        $status = isset($filters['status']) && $filters['status'] !== '' ? (string) $filters['status'] : null;
        $projectUuid = isset($filters['project']) && $filters['project'] !== '' ? (string) $filters['project'] : null;

        $projects = [];
        foreach ($this->assignments->scopedProjects($supervisor->id, $uni, $status) as $p) {
            if (!isset($allowed[(int) $p->id])) {
                continue;
            }
            if ($projectUuid !== null && $p->uuid !== $projectUuid) {
                continue;
            }
            $projects[(int) $p->id] = $p;
        }

        $students = [];
        foreach ($permUsers as $uid => $_) {
            if (isset($detailUsers[$uid])) {
                $students[] = (int) $uid;
            }
        }

        return ['projects' => $projects, 'ids' => array_keys($projects), 'students' => $students, 'uni' => $uni, 'sup' => $supervisor];
    }

    // ------------------------------------------------------------------ datasets

    private function overview(object $supervisor, int $userId, array $ctx): array
    {
        $kpis = $this->dashboard->build($supervisor, $userId)['kpis'] ?? [];
        $map = [
            'Students count' => $kpis['students'] ?? 0,
            'Projects count' => $kpis['projects'] ?? 0,
            'Pending review' => $kpis['pending_review'] ?? 0,
            'Approved count' => $kpis['approved'] ?? 0,
            'Rejected count' => $kpis['rejected'] ?? 0,
            'Milestones total' => $kpis['milestones_total'] ?? 0,
            'Milestones overdue' => $kpis['milestones_overdue'] ?? 0,
            'Milestones awaiting' => $kpis['milestones_awaiting'] ?? 0,
            'Milestones done %' => $kpis['milestones_done_pct'] ?? '',
            'Open comments' => $kpis['open_comments'] ?? 0,
            'Open change requests' => $kpis['open_change_requests'] ?? 0,
            'Upcoming meetings' => $kpis['upcoming_meetings'] ?? 0,
            'Graded projects' => $kpis['graded_projects'] ?? 0,
            'Avg grade' => $kpis['avg_grade_pct'] ?? '',
            'Avg review hours' => $kpis['avg_review_hours'] ?? '',
        ];
        $rows = [];
        foreach ($map as $label => $value) {
            $rows[] = [$this->t($label), $value];
        }

        return ['title' => $this->t('Supervisor Overview'), 'header' => [$this->t('Metric'), $this->t('Value')], 'rows' => $rows];
    }

    private function projects(array $ctx, int $limit): array
    {
        $ids = $ctx['ids'];
        $ms = $this->milestoneStats($ids);
        $comments = $this->openCommentCounts($ids);
        $grades = $this->gradeMap($ids);
        $numbers = $this->studentNumbers(array_map(fn ($p) => (int) $p->owner_id, $ctx['projects']));

        $rows = [];
        foreach ($ctx['projects'] as $p) {
            $pid = (int) $p->id;
            $g = $grades[$pid] ?? null;
            $m = $ms[$pid] ?? ['total' => 0, 'approved' => 0, 'overdue' => 0];
            $rows[] = [
                $this->title($p),
                $p->owner_name,
                $numbers[(int) $p->owner_id] ?? '',
                $p->owner_faculty ?? '',
                $this->t((string) $p->status),
                $m['approved'] . '/' . $m['total'],
                $m['overdue'],
                $comments[$pid] ?? 0,
                $g['pct'] ?? '',
                $g['letter'] ?? '',
                $this->date($p->updated_at ?: $p->created_at),
            ];
            if (count($rows) >= $limit) {
                break;
            }
        }

        return [
            'title'  => $this->t('Projects Report'),
            'header' => $this->h(['Project', 'Student', 'Student Number', 'Faculty', 'Status', 'Milestones', 'Overdue Milestones', 'Open Comments', 'Grade %', 'Letter', 'Last Update']),
            'rows'   => $rows,
        ];
    }

    private function students(array $ctx, int $limit): array
    {
        $allowed = array_flip($ctx['students']);
        $sup = $ctx['sup'];

        $projectsByOwner = [];
        foreach ($ctx['projects'] as $p) {
            $projectsByOwner[(int) $p->owner_id][] = $p;
        }
        $grades = $this->gradeMap($ctx['ids']);

        $rows = [];
        foreach ($this->assignments->scopedStudents($sup->id, $ctx['uni']) as $s) {
            if (!isset($allowed[(int) $s->user_id])) {
                continue;
            }
            $own = $projectsByOwner[(int) $s->user_id] ?? [];
            $approved = 0;
            $pcts = [];
            foreach ($own as $p) {
                if (in_array($p->status, ['approved', 'published'], true)) {
                    $approved++;
                }
                if (isset($grades[(int) $p->id]['pct'])) {
                    $pcts[] = $grades[(int) $p->id]['pct'];
                }
            }
            $rows[] = [
                $s->full_name,
                $s->student_number,
                $s->email,
                $s->faculty,
                $s->department,
                $s->academic_year,
                count($own),
                $approved,
                $pcts ? round(array_sum($pcts) / count($pcts), 1) : '',
                $s->gpa !== null ? (float) $s->gpa : '',
            ];
            if (count($rows) >= $limit) {
                break;
            }
        }

        return [
            'title'  => $this->t('Students Report'),
            'header' => $this->h(['Student', 'Student Number', 'Email', 'Faculty', 'Department', 'Academic Year', 'Projects', 'Approved Projects', 'Avg Grade %', 'GPA']),
            'rows'   => $rows,
        ];
    }

    private function milestones(array $ctx, array $filters, int $limit): array
    {
        $rows = [];
        if ($ctx['ids'] !== []) {
            $q = DB::table('project_milestones')->whereIn('project_id', $ctx['ids']);
            $this->range($q, 'due_at', $filters);
            $now = Carbon::now('UTC');
            foreach ($q->orderBy('due_at')->limit($limit)->get() as $m) {
                $p = $ctx['projects'][(int) $m->project_id];
                $rows[] = [
                    $this->title($p),
                    $p->owner_name,
                    $m->title,
                    $this->date($m->due_at),
                    $this->t((string) $m->status),
                    $this->date($m->submitted_at),
                    $this->date($m->reviewed_at),
                    $this->daysLate($m, $now),
                    (int) $m->weight,
                ];
            }
        }

        return [
            'title'  => $this->t('Milestones Report'),
            'header' => $this->h(['Project', 'Student', 'Milestone', 'Due Date', 'Status', 'Submitted At', 'Reviewed At', 'Days Late', 'Weight']),
            'rows'   => $rows,
        ];
    }

    private function meetings(array $ctx, array $filters, int $limit): array
    {
        $rows = [];
        if ($ctx['ids'] !== []) {
            $q = DB::table('supervision_meetings')->whereIn('project_id', $ctx['ids']);
            $this->range($q, 'starts_at', $filters);
            $list = $q->orderByDesc('starts_at')->limit($limit)->get();

            $counts = [];
            if ($list->isNotEmpty()) {
                foreach (DB::table('supervision_meeting_attendees')->whereIn('meeting_id', $list->pluck('id')->all())
                    ->get(['meeting_id', 'attended']) as $a) {
                    $counts[(int) $a->meeting_id]['total'] = ($counts[(int) $a->meeting_id]['total'] ?? 0) + 1;
                    if ((int) $a->attended === 1) {
                        $counts[(int) $a->meeting_id]['attended'] = ($counts[(int) $a->meeting_id]['attended'] ?? 0) + 1;
                    }
                }
            }

            foreach ($list as $m) {
                $p = $ctx['projects'][(int) $m->project_id];
                $rows[] = [
                    $this->title($p),
                    $m->title,
                    $this->date($m->starts_at),
                    (int) $m->duration_minutes,
                    $this->t((string) $m->mode),
                    $this->t((string) $m->status),
                    $counts[(int) $m->id]['total'] ?? 0,
                    $m->status === 'completed' ? ($counts[(int) $m->id]['attended'] ?? 0) : '',
                ];
            }
        }

        return [
            'title'  => $this->t('Meetings Report'),
            'header' => $this->h(['Project', 'Meeting', 'Starts At', 'Duration (min)', 'Mode', 'Status', 'Attendees', 'Attended']),
            'rows'   => $rows,
        ];
    }

    private function decisions(array $ctx, int $userId, array $filters, int $limit): array
    {
        $events = [];
        if ($ctx['ids'] !== []) {
            $a = DB::table('project_approvals')->whereIn('project_id', $ctx['ids'])->where('reviewer_id', $userId)
                ->whereNotNull('decided_at')->where('decision', '!=', 'pending');
            $this->range($a, 'decided_at', $filters);
            foreach ($a->get(['project_id', 'decision', 'comments', 'decided_at']) as $r) {
                $events[] = ['at' => (string) $r->decided_at, 'pid' => (int) $r->project_id, 'type' => 'project_decision', 'decision' => $r->decision, 'comments' => $r->comments];
            }

            $m = DB::table('project_milestones')->whereIn('project_id', $ctx['ids'])->where('reviewed_by', $userId)->whereNotNull('reviewed_at');
            $this->range($m, 'reviewed_at', $filters);
            foreach ($m->get(['project_id', 'title', 'status', 'review_note', 'reviewed_at']) as $r) {
                $events[] = ['at' => (string) $r->reviewed_at, 'pid' => (int) $r->project_id, 'type' => 'milestone_review', 'decision' => $r->status,
                    'comments' => trim($r->title . ($r->review_note ? ' — ' . $r->review_note : ''))];
            }
        }

        usort($events, fn ($x, $y) => strcmp($y['at'], $x['at']));

        $rows = [];
        foreach (array_slice($events, 0, $limit) as $e) {
            $p = $ctx['projects'][$e['pid']];
            $rows[] = [$this->date($e['at']), $this->title($p), $p->owner_name, $this->t($e['type']), $this->t((string) $e['decision']), $e['comments'] ?? ''];
        }

        return [
            'title'  => $this->t('Decisions Report'),
            'header' => $this->h(['Date', 'Project', 'Student', 'Type', 'Decision', 'Comments']),
            'rows'   => $rows,
        ];
    }

    private function grades(array $ctx, array $filters, int $limit): array
    {
        $rows = [];
        if ($ctx['ids'] !== []) {
            $q = DB::table('project_grades')->whereIn('project_id', $ctx['ids'])->where('status', 'final');
            $this->range($q, 'graded_at', $filters);
            foreach ($q->orderByDesc('graded_at')->limit($limit)->get(['project_id', 'total_score', 'max_score', 'letter_grade', 'graded_at']) as $g) {
                $p = $ctx['projects'][(int) $g->project_id];
                $pct = (float) $g->max_score > 0 && $g->total_score !== null ? round(((float) $g->total_score / (float) $g->max_score) * 100, 1) : '';
                $rows[] = [$this->title($p), $p->owner_name, $g->total_score !== null ? (float) $g->total_score : '', (float) $g->max_score, $pct, $g->letter_grade, $this->date($g->graded_at)];
            }
        }

        return [
            'title'  => $this->t('Grades Report'),
            'header' => $this->h(['Project', 'Student', 'Score', 'Max Marks', 'Percentage', 'Letter', 'Graded At']),
            'rows'   => $rows,
        ];
    }

    private function scopes(object $supervisor, array $ctx): array
    {
        $global = $this->supervisors->permissionsForUser((int) $supervisor->user_id);
        $assignmentsById = [];
        foreach ($this->assignments->forSupervisor($supervisor->id) as $a) {
            $assignmentsById[(int) $a->id] = $a;
        }

        $rows = [];
        foreach ($this->assignments->forSupervisorWithLabels($supervisor->id) as $r) {
            $a = $assignmentsById[(int) $r->id] ?? null;
            $own = $a && $a->permissions !== null;
            $perms = $own ? array_values(array_filter(array_map('trim', explode(',', (string) $a->permissions)))) : $global;
            $rows[] = [
                $this->t((string) $r->scope_type),
                $this->scopeLabel($r),
                $this->t($own ? 'Own' : 'Inherited'),
                implode(' | ', array_map(fn ($k) => $this->t($k), $perms)),
            ];
        }

        return [
            'title'  => $this->t('Scopes Report'),
            'header' => $this->h(['Scope Type', 'Scope', 'Type', 'Permissions']),
            'rows'   => $rows,
        ];
    }

    // ------------------------------------------------------------------ helpers

    /** @return array<int,array{total:int,approved:int,overdue:int}> */
    private function milestoneStats(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $now = Carbon::now('UTC');
        $out = [];
        foreach (DB::table('project_milestones')->whereIn('project_id', $ids)->get(['project_id', 'status', 'due_at']) as $m) {
            $pid = (int) $m->project_id;
            $out[$pid] ??= ['total' => 0, 'approved' => 0, 'overdue' => 0];
            $out[$pid]['total']++;
            if ($m->status === 'approved') {
                $out[$pid]['approved']++;
            }
            if (in_array($m->status, ['pending', 'rework'], true) && $m->due_at && Carbon::parse($m->due_at, 'UTC')->lt($now)) {
                $out[$pid]['overdue']++;
            }
        }
        return $out;
    }

    /** @return array<int,int> */
    private function openCommentCounts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('project_supervisor_comments')->whereIn('project_id', $ids)->whereNull('parent_id')->whereNull('resolved_at')
            ->selectRaw('project_id, COUNT(*) AS c')->groupBy('project_id')->get() as $r) {
            $out[(int) $r->project_id] = (int) $r->c;
        }
        return $out;
    }

    /** @return array<int,array{pct:float|string,letter:?string}> */
    private function gradeMap(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('project_grades')->whereIn('project_id', $ids)->where('status', 'final')->get(['project_id', 'total_score', 'max_score', 'letter_grade']) as $g) {
            if ((float) $g->max_score > 0 && $g->total_score !== null) {
                $out[(int) $g->project_id] = ['pct' => round(((float) $g->total_score / (float) $g->max_score) * 100, 1), 'letter' => $g->letter_grade];
            }
        }
        return $out;
    }

    /** @return array<int,string> user_id => student_number */
    private function studentNumbers(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if ($userIds === []) {
            return [];
        }
        return DB::table('students')->whereIn('user_id', $userIds)->pluck('student_number', 'user_id')->map(fn ($v) => (string) $v)->all();
    }

    /** فلتر from/to (YYYY-MM-DD) على عمود تاريخ — القيم الغلط بتتجاهل. */
    private function range($query, string $column, array $filters): void
    {
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            $v = $filters[$key] ?? null;
            if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                $query->where($column, $op, $key === 'from' ? $v . ' 00:00:00' : $v . ' 23:59:59');
            }
        }
    }

    private function daysLate(object $m, Carbon $now): int|string
    {
        if (!$m->due_at) {
            return '';
        }
        $due = Carbon::parse($m->due_at, 'UTC');
        $end = $m->submitted_at ? Carbon::parse($m->submitted_at, 'UTC') : (in_array($m->status, ['pending', 'rework'], true) ? $now : null);
        if (!$end || $end->lte($due)) {
            return 0;
        }
        return (int) $due->diffInDays($end);
    }

    private function scopeLabel(object $r): string
    {
        $ar = $this->lang === 'ar';
        return match ($r->scope_type) {
            'project'    => (string) ($ar ? ($r->project_title_ar ?: $r->project_title_en) : ($r->project_title_en ?: $r->project_title_ar)),
            'faculty'    => (string) ($ar ? ($r->faculty_name_ar ?: $r->faculty_name_en) : ($r->faculty_name_en ?: $r->faculty_name_ar)),
            'department' => (string) ($ar ? ($r->department_name_ar ?: $r->department_name_en) : ($r->department_name_en ?: $r->department_name_ar)),
            'group'      => (string) $r->group_name,
            default      => (string) $r->scope_value,
        };
    }

    private function title(object $p): string
    {
        return (string) ($this->lang === 'ar' ? ($p->title_ar ?: $p->title_en) : ($p->title_en ?: $p->title_ar));
    }

    private function date($value): string
    {
        return $value ? Carbon::parse((string) $value, 'UTC')->format('Y-m-d H:i') : '';
    }

    /** ترجمة label/قيمة ثابتة؛ أي حاجة مش في الجدول بترجع زي ما هي. */
    private function t(string $key): string
    {
        $pair = self::L[$key] ?? null;
        return $pair ? $pair[$this->lang === 'ar' ? 1 : 0] : $key;
    }

    /** @param string[] $keys @return string[] */
    private function h(array $keys): array
    {
        return array_map(fn ($k) => $this->t($k), $keys);
    }
}
