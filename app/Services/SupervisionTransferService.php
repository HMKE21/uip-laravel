<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Supervisor;
use App\Models\SupervisorTransfer;
use App\Repositories\SupervisionRepository;
use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;
use App\Repositories\UniversityRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * نقل الإشراف بين المشرفين — الدفعة 6.
 *
 * الأنواع:
 *   project  مشروع واحد.
 *   student  كل مشاريع طالب اللي المشرف ماسكها بإسناد مشروع مباشر.
 *   scope    إسناد واحد بالكامل (مثلًا نطاق كلية) — الجامعة بس.
 *   all      كل إسنادات المشرف — الجامعة بس (مثلًا مشرف سابَ الجامعة).
 *
 * التدفق:
 *   - الجامعة: execute() بتنفّذ فورًا.
 *   - المشرف (بصلاحية manage_supervision وهو أساسي على المشروع): request() بيعمل طلب status=requested،
 *     والجامعة بتوافق approve() (بينفّذ) أو بترفض reject()؛ والمشرف يقدر يلغي cancel().
 *
 * قواعد التنفيذ:
 *   - الإسناد بيتحوّل للمشرف الجديد "في مكانه" (نفس الصلاحيات والدور). لو المشرف الجديد عنده إسناد على نفس المشروع
 *     بيتدمج: مشارك + أساسي = أساسي بصلاحيات الأساسي القديم.
 *   - لو الطالب/المشروع متغطي عند المشرف القديم عن طريق نطاق عام (كلية/قسم/...) مبيتنقلش بنقل مشروع/طالب
 *     (بيتسجّل في skipped بسبب covered_by_scope) — لازم الجامعة تنقل النطاق نفسه (kind=scope|all).
 *   - الحد الأقصى لمشاريع المشرف الجديد بيتفرض (الجامعة تقدر تتخطاه بـ force). لو اتخطّى الحد العملية كلها بتترجع.
 *   - كل نقل بيتسجّل في audit + بيبعت إشعارات للمشرفين وفريق المشروع.
 */
class SupervisionTransferService
{
    public function __construct(
        private SupervisionRepository $repo,
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments,
        private SupervisionCapacityService $capacity,
        private SupervisionNotifier $notifier,
        private NotificationService $notifications,
        private UniversityRepository $universities,
        private AuditLogService $audit
    ) {
    }

    // ------------------------------------------------------------------ supervisor-initiated

    /**
     * طلب نقل من مشرف (kind = project | student).
     *
     * @return array{success:bool, message:string, status?:int, code?:string, data?:array}
     */
    public function request(Supervisor $from, int $actorUserId, string $kind, ?Project $project, ?int $studentUserId, int $toSupervisorId, ?string $reason, string $locale = 'ar'): array
    {
        if (!in_array($kind, ['project', 'student'], true)) {
            return $this->fail('invalid_kind', 422, $locale, 'نوع النقل غير صالح.', 'Invalid transfer kind.');
        }

        $to = $this->supervisors->findOwned($toSupervisorId, (int) $from->university_id);
        if (!$to || $to->status !== 'active' || !$to->user_id) {
            return $this->fail('target_invalid', 422, $locale, 'المشرف المستلم غير موجود أو غير نشط.', 'The receiving supervisor does not exist or is not active.');
        }
        if ((int) $to->id === (int) $from->id) {
            return $this->fail('same_supervisor', 422, $locale, 'لا يمكن النقل لنفس المشرف.', 'You cannot transfer to yourself.');
        }

        // لازم المشرف يكون ماسك حاجة فعلًا بإسناد مشروع مباشر كأساسي.
        $projects = $kind === 'project'
            ? ($project ? [$project] : [])
            : array_map(fn ($p) => Project::find((int) $p->id), $this->repo->projectsOwnedBy((int) $studentUserId, (int) $from->university_id));
        $projects = array_values(array_filter($projects));

        $held = 0;
        foreach ($projects as $p) {
            $row = $this->repo->projectAssignment((int) $p->id, (int) $from->id);
            if ($row && ($row->role ?? 'primary') !== 'co') {
                $held++;
            }
        }
        if ($held === 0) {
            return $this->fail('nothing_to_transfer', 422, $locale,
                'لا توجد مشاريع مُسندة لك مباشرة لنقلها (المشاريع المغطاة بنطاق كلية/قسم تنقلها الجامعة).',
                'You have no directly assigned projects to transfer (projects covered by a faculty/department scope are moved by the university).');
        }

        $dup = SupervisorTransfer::where('university_id', $from->university_id)
            ->where('status', SupervisorTransfer::STATUS_REQUESTED)
            ->where('kind', $kind)
            ->where('from_supervisor_id', $from->id)->where('to_supervisor_id', $to->id)
            ->when($kind === 'project', fn ($q) => $q->where('project_id', $project->id))
            ->when($kind === 'student', fn ($q) => $q->where('student_user_id', $studentUserId))
            ->exists();
        if ($dup) {
            return $this->fail('duplicate_request', 422, $locale, 'يوجد طلب نقل مماثل بانتظار الجامعة بالفعل.', 'An identical transfer request is already pending.');
        }

        $t = $this->repo->createTransfer([
            'university_id'      => (int) $from->university_id,
            'kind'               => $kind,
            'status'             => SupervisorTransfer::STATUS_REQUESTED,
            'project_id'         => $kind === 'project' ? (int) $project->id : null,
            'student_user_id'    => $kind === 'student' ? (int) $studentUserId : null,
            'from_supervisor_id' => (int) $from->id,
            'to_supervisor_id'   => (int) $to->id,
            'reason'             => $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 1000) : null,
            'requested_by'       => $actorUserId,
            'requested_role'     => 'supervisor',
        ]);

        $this->audit->record($actorUserId, 'supervisor.transfer_requested', $kind === 'project' ? 'Project' : 'user',
            $kind === 'project' ? (int) $project->id : (int) $studentUserId, null,
            ['transfer_id' => (int) $t->id, 'to_supervisor_id' => (int) $to->id, 'kind' => $kind]);

        $uni = $this->universities->find((int) $from->university_id);
        $this->notify($uni?->user_id, 'project_supervision_request', 'طلب نقل إشراف بانتظار موافقتك',
            $from->full_name . ' → ' . $to->full_name, '/university/supervisors', 'high');
        $this->notify($to->user_id, 'project_supervision_request', 'طلب نقل إشراف إليك (بانتظار موافقة الجامعة)',
            'من: ' . $from->full_name, '/supervisor/projects');

        return ['success' => true, 'message' => $locale === 'ar' ? 'تم إرسال طلب النقل للجامعة.' : 'Transfer request sent to the university.', 'data' => ['id' => (int) $t->id]];
    }

    /** إلغاء طلب بواسطة صاحبه وهو لسه requested. */
    public function cancel(SupervisorTransfer $t, int $actorUserId, string $locale = 'ar'): array
    {
        if ($t->status !== SupervisorTransfer::STATUS_REQUESTED) {
            return $this->fail('not_pending', 422, $locale, 'الطلب لم يعد معلقًا.', 'The request is no longer pending.');
        }
        if ((int) $t->requested_by !== $actorUserId) {
            return $this->fail('not_found', 404, $locale, 'الطلب غير موجود.', 'Request not found.');
        }

        $t->fill(['status' => SupervisorTransfer::STATUS_CANCELLED, 'decided_by' => $actorUserId, 'decided_at' => now()])->save();
        $this->audit->record($actorUserId, 'supervisor.transfer_cancelled', 'Supervisor', (int) $t->from_supervisor_id, null, ['transfer_id' => (int) $t->id]);

        return ['success' => true, 'message' => $locale === 'ar' ? 'تم إلغاء الطلب.' : 'Request cancelled.'];
    }

    // ------------------------------------------------------------------ university

    /**
     * تنفيذ فوري بواسطة الجامعة.
     *
     * @param array{kind:string, from_supervisor_id:int, to_supervisor_id:int, project?:?Project, student_user_id?:?int, assignment_id?:?int, reason?:?string} $spec
     */
    public function execute(int $universityId, int $actorUserId, array $spec, bool $force, string $locale = 'ar'): array
    {
        $kind = (string) ($spec['kind'] ?? '');
        if (!in_array($kind, SupervisorTransfer::KINDS, true)) {
            return $this->fail('invalid_kind', 422, $locale, 'نوع النقل غير صالح.', 'Invalid transfer kind.');
        }

        $t = $this->repo->createTransfer([
            'university_id'      => $universityId,
            'kind'               => $kind,
            'status'             => SupervisorTransfer::STATUS_REQUESTED, // بيتحوّل completed بعد النجاح
            'project_id'         => isset($spec['project']) && $spec['project'] ? (int) $spec['project']->id : null,
            'student_user_id'    => $spec['student_user_id'] ?? null,
            'assignment_id'      => $spec['assignment_id'] ?? null,
            'from_supervisor_id' => (int) $spec['from_supervisor_id'],
            'to_supervisor_id'   => (int) $spec['to_supervisor_id'],
            'reason'             => isset($spec['reason']) && trim((string) $spec['reason']) !== '' ? mb_substr(trim((string) $spec['reason']), 0, 1000) : null,
            'requested_by'       => $actorUserId,
            'requested_role'     => 'university',
        ]);

        $res = $this->complete($t, $actorUserId, null, $force, $locale);
        if (!$res['success']) {
            $t->delete(); // العملية فشلت ومحصلش تغيير — منسيبش سجل معلّق
        }

        return $res;
    }

    /** موافقة الجامعة على طلب مشرف = تنفيذه. */
    public function approve(SupervisorTransfer $t, int $actorUserId, ?string $note, bool $force, string $locale = 'ar'): array
    {
        if ($t->status !== SupervisorTransfer::STATUS_REQUESTED) {
            return $this->fail('not_pending', 422, $locale, 'الطلب لم يعد معلقًا.', 'The request is no longer pending.');
        }

        return $this->complete($t, $actorUserId, $note, $force, $locale);
    }

    public function reject(SupervisorTransfer $t, int $actorUserId, ?string $note, string $locale = 'ar'): array
    {
        if ($t->status !== SupervisorTransfer::STATUS_REQUESTED) {
            return $this->fail('not_pending', 422, $locale, 'الطلب لم يعد معلقًا.', 'The request is no longer pending.');
        }

        $t->fill([
            'status'        => SupervisorTransfer::STATUS_REJECTED,
            'decided_by'    => $actorUserId,
            'decided_at'    => now(),
            'decision_note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 1000) : null,
        ])->save();

        $this->audit->record($actorUserId, 'supervisor.transfer_rejected', 'Supervisor', (int) $t->from_supervisor_id, null,
            ['transfer_id' => (int) $t->id, 'note' => $t->decision_note]);

        $from = $this->supervisors->find((int) $t->from_supervisor_id);
        if ($from) {
            $this->notify($from->user_id, 'project_supervision_request', 'تم رفض طلب نقل الإشراف', $t->decision_note ?: null, '/supervisor/projects', 'high');
        }

        return ['success' => true, 'message' => $locale === 'ar' ? 'تم رفض الطلب.' : 'Request rejected.'];
    }

    // ------------------------------------------------------------------ listing

    /** @return array{rows: array<int,array<string,mixed>>, total:int} */
    public function search(int $universityId, array $filters, int $page, int $perPage): array
    {
        $res = $this->repo->searchTransfers($universityId, $filters, $page, $perPage);
        $res['rows'] = array_map(fn ($r) => $this->present($r), $res['rows']);

        return $res;
    }

    /** @param array<string,mixed> $r */
    public function present(array $r): array
    {
        $result = $r['result'] ?? null;
        if (is_string($result)) {
            $result = json_decode($result, true);
        }

        return [
            'id'            => (int) $r['id'],
            'kind'          => $r['kind'],
            'status'        => $r['status'],
            'project'       => $r['project_id'] ? [
                'id' => (int) $r['project_id'], 'uuid' => $r['project_uuid'] ?? null,
                'title_ar' => $r['project_title_ar'] ?? null, 'title_en' => $r['project_title_en'] ?? null,
            ] : null,
            'student'       => $r['student_user_id'] ? ['user_id' => (int) $r['student_user_id'], 'name' => $r['student_name'] ?? null] : null,
            'assignment_id' => $r['assignment_id'] !== null ? (int) $r['assignment_id'] : null,
            'from'          => ['id' => (int) $r['from_supervisor_id'], 'name' => $r['from_name'] ?? null],
            'to'            => ['id' => (int) $r['to_supervisor_id'], 'name' => $r['to_name'] ?? null],
            'reason'        => $r['reason'],
            'decision_note' => $r['decision_note'],
            'requested_by'  => ['id' => (int) $r['requested_by'], 'name' => $r['requested_by_name'] ?? null, 'role' => $r['requested_role']],
            'decided_by'    => $r['decided_by'] !== null ? (int) $r['decided_by'] : null,
            'result'        => $result,
            'created_at'    => $r['created_at'],
            'decided_at'    => $r['decided_at'],
        ];
    }

    // ------------------------------------------------------------------ core

    /** ينفّذ النقل المسجّل في $t ويقفله completed. */
    private function complete(SupervisorTransfer $t, int $actorUserId, ?string $note, bool $force, string $locale): array
    {
        $universityId = (int) $t->university_id;
        $from = $this->supervisors->findOwned((int) $t->from_supervisor_id, $universityId);
        $to   = $this->supervisors->findOwned((int) $t->to_supervisor_id, $universityId);

        if (!$from || !$to) {
            return $this->fail('not_found', 404, $locale, 'المشرف غير موجود.', 'Supervisor not found.');
        }
        if ((int) $from->id === (int) $to->id) {
            return $this->fail('same_supervisor', 422, $locale, 'لا يمكن النقل لنفس المشرف.', 'You cannot transfer to the same supervisor.');
        }
        if ($to->status !== 'active' || !$to->user_id) {
            return $this->fail('target_invalid', 422, $locale, 'المشرف المستلم غير نشط.', 'The receiving supervisor is not active.');
        }

        $plan = $this->plan($t, $from, $universityId);
        if (isset($plan['error'])) {
            return $this->fail($plan['error'], 422, $locale, $plan['ar'], $plan['en']);
        }
        if (!$plan['moves']) {
            return $this->fail('nothing_to_transfer', 422, $locale,
                'لا يوجد ما يمكن نقله — المشاريع/الطلاب مغطّاة عند المشرف بنطاق عام (انقل النطاق نفسه).',
                'Nothing can be moved — these projects/students are covered by a broader scope (move the scope itself).');
        }

        $before = $this->capacity->summary($to);

        try {
            $moved = DB::transaction(function () use ($plan, $from, $to, $force, $before) {
                $moved = [];
                foreach ($plan['moves'] as $move) {
                    $moved[] = $this->applyMove($move, $from, $to);
                }

                $after = $this->capacity->summary($to);
                if (!$force && $after['max_projects'] !== null
                    && $after['active_projects'] > $after['max_projects'] && $after['active_projects'] > $before['active_projects']) {
                    throw new \DomainException('capacity:' . $after['active_projects'] . ':' . $after['max_projects']);
                }

                return $moved;
            });
        } catch (\DomainException $e) {
            if (str_starts_with($e->getMessage(), 'capacity:')) {
                [, $active, $max] = explode(':', $e->getMessage());

                return $this->fail('capacity_exceeded', 422, $locale,
                    "النقل سيتجاوز الحد الأقصى لمشاريع المشرف «{$to->full_name}» ({$active} من {$max}).",
                    "The transfer would exceed supervisor \"{$to->full_name}\" project limit ({$active} of {$max}).");
            }
            throw $e;
        }

        $result = [
            'moved'    => $moved,
            'skipped'  => $plan['skipped'],
            'capacity' => $this->capacity->summary($to),
            'forced'   => $force,
        ];

        $t->fill([
            'status'        => SupervisorTransfer::STATUS_COMPLETED,
            'decided_by'    => $actorUserId,
            'decided_at'    => now(),
            'decision_note' => $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 1000) : $t->decision_note,
            'result'        => $result,
        ])->save();

        $this->audit->record($actorUserId, 'supervisor.transfer_completed', 'Supervisor', (int) $from->id, null, [
            'transfer_id' => (int) $t->id, 'kind' => $t->kind, 'to_supervisor_id' => (int) $to->id,
            'moved' => count($moved), 'skipped' => count($plan['skipped']), 'forced' => $force,
            'project_ids' => array_values(array_filter(array_column($moved, 'project_id'))),
        ]);

        $this->notifyCompleted($t, $from, $to, $moved);

        return [
            'success' => true,
            'message' => $locale === 'ar' ? 'تم نقل الإشراف.' : 'Supervision transferred.',
            'data'    => ['id' => (int) $t->id, 'result' => $result],
        ];
    }

    /**
     * بيحوّل الطلب لقايمة تحركات (moves) + اللي هيتخطّى.
     *
     * @return array{moves?:array<int,array<string,mixed>>, skipped?:array<int,array<string,mixed>>, error?:string, ar?:string, en?:string}
     */
    private function plan(SupervisorTransfer $t, Supervisor $from, int $universityId): array
    {
        $moves = [];
        $skipped = [];

        $addProject = function (int $projectId) use (&$moves, &$skipped, $from) {
            $row = $this->repo->projectAssignment($projectId, (int) $from->id);
            if ($row) {
                $moves[] = ['type' => 'project_row', 'row' => $row, 'project_id' => $projectId];
            } else {
                $skipped[] = ['project_id' => $projectId, 'reason' => 'covered_by_scope'];
            }
        };

        switch ($t->kind) {
            case 'project':
                if (!$t->project_id) {
                    return ['error' => 'invalid_target', 'ar' => 'المشروع مطلوب.', 'en' => 'A project is required.'];
                }
                $addProject((int) $t->project_id);
                break;

            case 'student':
                $projects = $this->repo->projectsOwnedBy((int) $t->student_user_id, $universityId);
                if (!$projects) {
                    return ['error' => 'no_projects', 'ar' => 'هذا الطالب ليس لديه مشاريع.', 'en' => 'This student has no projects.'];
                }
                foreach ($projects as $p) {
                    $addProject((int) $p->id);
                }
                break;

            case 'scope':
                $row = $this->repo->assignmentWithSupervisor((int) $t->assignment_id);
                if (!$row || (int) $row->supervisor_id !== (int) $from->id) {
                    return ['error' => 'invalid_target', 'ar' => 'الإسناد غير موجود عند هذا المشرف.', 'en' => 'That assignment does not belong to this supervisor.'];
                }
                $moves[] = $row->scope_type === 'project'
                    ? ['type' => 'project_row', 'row' => $row, 'project_id' => (int) $row->project_id]
                    : ['type' => 'scope_row', 'row' => $row, 'project_id' => null];
                break;

            case 'all':
                foreach ($this->assignments->forSupervisor((int) $from->id) as $a) {
                    $moves[] = $a->scope_type === 'project'
                        ? ['type' => 'project_row', 'row' => $a, 'project_id' => (int) $a->project_id]
                        : ['type' => 'scope_row', 'row' => $a, 'project_id' => null];
                }
                break;
        }

        return ['moves' => $moves, 'skipped' => $skipped];
    }

    /**
     * بينفّذ تحرك واحد.
     * project_row: تحويل في المكان، أو دمج لو المشرف الجديد عنده إسناد على نفس المشروع.
     * scope_row  : تحويل في المكان، أو حذف لو المشرف الجديد عنده نفس النطاق.
     *
     * @param array<string,mixed> $move
     * @return array<string,mixed>
     */
    private function applyMove(array $move, Supervisor $from, Supervisor $to): array
    {
        $row = $move['row'];
        $rowId = (int) $row->id;
        $role = ($row->role ?? 'primary') === 'co' ? 'co' : 'primary';

        if ($move['type'] === 'project_row') {
            $existing = $this->repo->projectAssignment((int) $move['project_id'], (int) $to->id);
            if ($existing) {
                $existingRole = ($existing->role ?? 'primary') === 'co' ? 'co' : 'primary';
                if ($existingRole === 'co' && $role === 'primary') {
                    $this->repo->updateAssignment((int) $existing->id, ['role' => 'primary', 'permissions' => $row->permissions]);
                    $action = 'promoted';
                } else {
                    $action = 'merged';
                }
                $this->repo->deleteAssignment($rowId);
            } else {
                $this->repo->updateAssignment($rowId, ['supervisor_id' => (int) $to->id]);
                $action = 'moved';
            }

            return ['type' => 'project', 'project_id' => (int) $move['project_id'], 'assignment_id' => $rowId, 'role' => $role, 'action' => $action];
        }

        $dup = $this->assignments->exists((int) $to->id, (string) $row->scope_type, $row->scope_value, null);
        if ($dup) {
            $this->repo->deleteAssignment($rowId);
            $action = 'merged';
        } else {
            $this->repo->updateAssignment($rowId, ['supervisor_id' => (int) $to->id]);
            $action = 'moved';
        }

        return ['type' => 'scope', 'scope_type' => $row->scope_type, 'scope_value' => $row->scope_value,
            'project_id' => null, 'assignment_id' => $rowId, 'role' => 'primary', 'action' => $action];
    }

    /** @param array<int,array<string,mixed>> $moved */
    private function notifyCompleted(SupervisorTransfer $t, Supervisor $from, Supervisor $to, array $moved): void
    {
        $projectIds = array_values(array_unique(array_filter(array_column($moved, 'project_id'))));
        $count = count($moved);
        $single = count($projectIds) === 1 ? Project::find($projectIds[0]) : null;
        $link = $single ? '/supervisor/projects/' . $single->uuid : '/supervisor/projects';
        $label = $single ? '"' . $this->notifier->projectTitle($single) . '"' : $count . ' إسناد';

        $this->notify($to->user_id, 'project_supervision', 'تم نقل إشراف إليك', $label . ' — من ' . $from->full_name, $link, 'high');
        $this->notify($from->user_id, 'project_supervision', 'تم نقل إشراف منك', $label . ' — إلى ' . $to->full_name, '/supervisor/projects');

        // الفريق: بحد أقصى 25 مشروع عشان نقل "كل شيء" مايغرقش حد بإشعارات.
        foreach (array_slice($projectIds, 0, 25) as $pid) {
            $p = Project::find($pid);
            if ($p) {
                $this->notifier->toTeam($p, 'project_supervision', 'تغيّر المشرف على مشروعك',
                    '"' . $this->notifier->projectTitle($p) . '": ' . $to->full_name, 'overview');
            }
        }
    }

    private function notify($userId, string $type, string $title, ?string $body, string $link, string $priority = 'normal'): void
    {
        if (!$userId) {
            return;
        }
        try {
            $this->notifications->notify((int) $userId, $type, $title, $body, $link, $priority);
        } catch (\Throwable $e) {
            Log::warning('Supervision transfer notification failed', ['type' => $type, 'error' => $e->getMessage()]);
        }
    }

    private function fail(string $code, int $status, string $locale, string $ar, string $en): array
    {
        return ['success' => false, 'code' => $code, 'status' => $status, 'message' => $locale === 'ar' ? $ar : $en];
    }
}
