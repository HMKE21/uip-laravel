<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Repositories\ProjectMilestoneRepository;
use Carbon\Carbon;

/**
 * منطق مراحل المشروع — الدفعة 4.
 *
 * الكنترولر (مشرف أو فريق) بيفحص النطاق/الصلاحية قبل ما ينادي هنا؛ الخدمة بتفرض القواعد:
 *   - المشرف (manage_milestones): إنشاء/تعديل/مسح/ترتيب + اعتماد أو إرجاع مرحلة اتسلّمت.
 *   - الفريق: تسليم مرحلة pending أو rework بس (+ ملاحظة اختيارية).
 *   - دورة الحالة: pending → submitted → approved | rework → (تسليم تاني) submitted ...
 *   - الإرجاع للتعديل لازم يبقى معاه review_note.
 *   - تغيير الموعد بيمسح تذكيرات المرحلة، وبيرجّع مرحلة اتسلّمت/اتعتمدت لـ pending مش بيعمل (الحالة بتفضل).
 *   - مرحلة معتمدة مبتتعدلش ولا بتتمسح (لازم تتفتح الأول بـ reopen).
 * الإشعارات + الـ audit كلها هنا. الأخطاء: \RuntimeException بكود HTTP (403/404/422).
 */
class ProjectMilestoneService
{
    public const MAX_PER_PROJECT = 30;

    public function __construct(
        private ProjectMilestoneRepository $milestones,
        private SupervisionNotifier $notifier,
        private AuditLogService $audit
    ) {
    }

    /**
     * @return array{milestones:array<int,array<string,mixed>>,progress:array<string,mixed>}
     */
    public function overview(int $projectId): array
    {
        $rows = $this->milestones->forProject($projectId);

        return [
            'milestones' => array_map(fn ($m) => $this->present($m), $rows),
            'progress'   => $this->progress($rows),
        ];
    }

    /** @param ProjectMilestone[] $rows */
    public function progress(array $rows): array
    {
        $total = count($rows);
        $approved = 0;
        $submitted = 0;
        $overdue = 0;
        $weightSum = 0;
        $weightDone = 0;
        $next = null;
        foreach ($rows as $m) {
            $weightSum += (int) $m->weight;
            if ($m->status === 'approved') {
                $approved++;
                $weightDone += (int) $m->weight;
            } elseif ($m->status === 'submitted') {
                $submitted++;
            }
            if ($m->isOverdue()) {
                $overdue++;
            }
            if ($m->awaitsTeam() && $m->due_at !== null && ($next === null || $m->due_at->lt($next))) {
                $next = $m->due_at;
            }
        }

        $percent = $weightSum > 0
            ? (int) round($weightDone / $weightSum * 100)
            : ($total > 0 ? (int) round($approved / $total * 100) : 0);

        return [
            'total' => $total, 'approved' => $approved, 'submitted' => $submitted, 'overdue' => $overdue,
            'percent' => $percent, 'next_due_at' => $next?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    public function create(Project $project, int $userId, array $input): array
    {
        if (count($this->milestones->forProject((int) $project->id)) >= self::MAX_PER_PROJECT) {
            throw new \RuntimeException('Too many milestones for this project (max ' . self::MAX_PER_PROJECT . ').', 422);
        }

        $data = $this->validated($input, true);
        $milestone = $this->milestones->create($data + [
            'project_id' => (int) $project->id,
            'created_by' => $userId,
            'status'     => 'pending',
            'sort_order' => $this->milestones->nextSortOrder((int) $project->id),
        ]);

        $this->audit->record($userId, 'project.milestone.created', 'project', (int) $project->id, null, [
            'milestone_id' => (int) $milestone->id, 'title' => $milestone->title, 'due_at' => $milestone->due_at?->toIso8601String(),
        ]);

        $due = $milestone->due_at ? ' — موعد التسليم ' . $milestone->due_at->format('Y-m-d H:i') . ' UTC' : '';
        $this->notifier->toTeam($project, 'project_milestone', 'مرحلة جديدة في مشروعك',
            '"' . $this->notifier->projectTitle($project) . '": ' . $milestone->title . $due, 'milestones', $userId);

        return $this->present($milestone);
    }

    /** @return array<string,mixed> */
    public function update(Project $project, int $userId, int $milestoneId, array $input): array
    {
        $milestone = $this->findOrFail($project, $milestoneId);
        if ($milestone->status === 'approved') {
            throw new \RuntimeException('An approved milestone cannot be edited. Reopen it first.', 422);
        }

        $data = $this->validated($input, false);
        $old = ['title' => $milestone->title, 'due_at' => $milestone->due_at?->toIso8601String(), 'weight' => (int) $milestone->weight];
        $dueChanged = array_key_exists('due_at', $data) && $this->differs($milestone->due_at, $data['due_at']);

        $milestone->fill($data);
        $this->milestones->save($milestone);

        if ($dueChanged) {
            $this->milestones->clearReminders((int) $milestone->id);
            $newDue = $milestone->due_at ? $milestone->due_at->format('Y-m-d H:i') . ' UTC' : 'بدون موعد';
            $this->notifier->toTeam($project, 'project_milestone', 'تغيير موعد مرحلة',
                '"' . $this->notifier->projectTitle($project) . '": ' . $milestone->title . ' — الموعد الجديد ' . $newDue, 'milestones', $userId, 'high');
        }

        $this->audit->record($userId, 'project.milestone.updated', 'project', (int) $project->id, $old, [
            'milestone_id' => (int) $milestone->id, 'title' => $milestone->title, 'due_at' => $milestone->due_at?->toIso8601String(), 'weight' => (int) $milestone->weight,
        ]);

        return $this->present($milestone);
    }

    public function delete(Project $project, int $userId, int $milestoneId): void
    {
        $milestone = $this->findOrFail($project, $milestoneId);
        if ($milestone->status === 'approved') {
            throw new \RuntimeException('An approved milestone cannot be deleted. Reopen it first.', 422);
        }

        $this->audit->record($userId, 'project.milestone.deleted', 'project', (int) $project->id, [
            'milestone_id' => (int) $milestone->id, 'title' => $milestone->title, 'status' => $milestone->status,
        ], null);
        $this->milestones->delete($milestone);
    }

    /** @param int[] $orderedIds */
    public function reorder(Project $project, int $userId, array $orderedIds): array
    {
        $existing = array_map(fn ($m) => (int) $m->id, $this->milestones->forProject((int) $project->id));
        $ordered = array_values(array_unique(array_map('intval', $orderedIds)));
        if (!$ordered || array_diff($ordered, $existing)) {
            throw new \RuntimeException('Invalid milestone order.', 422);
        }
        // اللي مش مذكور بيتحط في الآخر بترتيبه الحالي.
        $ordered = array_merge($ordered, array_values(array_diff($existing, $ordered)));
        $this->milestones->reorder((int) $project->id, $ordered);
        $this->audit->record($userId, 'project.milestone.reordered', 'project', (int) $project->id, null, ['order' => $ordered]);

        return $this->overview((int) $project->id);
    }

    /** الفريق بيسلّم مرحلة. @return array<string,mixed> */
    public function submit(Project $project, int $userId, int $milestoneId, ?string $note): array
    {
        $milestone = $this->findOrFail($project, $milestoneId);
        if (!$milestone->awaitsTeam()) {
            throw new \RuntimeException($milestone->status === 'submitted'
                ? 'This milestone is already submitted and awaiting review.'
                : 'This milestone is already approved.', 422);
        }
        $note = $this->cleanText($note, 'Submission note');

        $milestone->status = 'submitted';
        $milestone->submitted_at = now();
        $milestone->submitted_by = $userId;
        $milestone->submission_note = $note;
        $this->milestones->save($milestone);

        $this->audit->record($userId, 'project.milestone.submitted', 'project', (int) $project->id, null, [
            'milestone_id' => (int) $milestone->id, 'late' => $milestone->due_at !== null && $milestone->due_at->isPast(),
        ]);
        $late = $milestone->due_at !== null && $milestone->due_at->isPast() ? ' (متأخرة)' : '';
        $this->notifier->toSupervisors($project, 'project_milestone', 'تسليم مرحلة بانتظار مراجعتك',
            '"' . $this->notifier->projectTitle($project) . '": ' . $milestone->title . $late, 'milestones', $userId);

        return $this->present($milestone);
    }

    /** المشرف بيعتمد أو يرجّع مرحلة اتسلّمت. $decision = approve|rework. @return array<string,mixed> */
    public function review(Project $project, int $userId, int $milestoneId, string $decision, ?string $note): array
    {
        if (!in_array($decision, ['approve', 'rework'], true)) {
            throw new \RuntimeException('Invalid decision.', 422);
        }
        $milestone = $this->findOrFail($project, $milestoneId);
        if ($milestone->status !== 'submitted') {
            throw new \RuntimeException('Only a submitted milestone can be reviewed.', 422);
        }
        $note = $this->cleanText($note, 'Review note');
        if ($decision === 'rework' && $note === null) {
            throw new \RuntimeException('A note is required when sending a milestone back for rework.', 422);
        }

        $milestone->status = $decision === 'approve' ? 'approved' : 'rework';
        $milestone->reviewed_at = now();
        $milestone->reviewed_by = $userId;
        $milestone->review_note = $note;
        $this->milestones->save($milestone);

        $this->audit->record($userId, $decision === 'approve' ? 'project.milestone.approved' : 'project.milestone.rework', 'project', (int) $project->id, null, [
            'milestone_id' => (int) $milestone->id,
        ]);

        $title = $decision === 'approve' ? 'تم اعتماد مرحلة من مشروعك' : 'مرحلة مطلوب تعديلها';
        $body = '"' . $this->notifier->projectTitle($project) . '": ' . $milestone->title . ($note ? ' — ' . mb_substr($note, 0, 140) : '');
        $this->notifier->toTeam($project, 'project_milestone', $title, $body, 'milestones', $userId, $decision === 'approve' ? 'normal' : 'high');

        return $this->present($milestone);
    }

    /** يفتح مرحلة معتمدة تاني (approved → rework) عشان تتعدّل/تتسلّم من جديد. @return array<string,mixed> */
    public function reopen(Project $project, int $userId, int $milestoneId, ?string $note): array
    {
        $milestone = $this->findOrFail($project, $milestoneId);
        if ($milestone->status !== 'approved') {
            throw new \RuntimeException('Only an approved milestone can be reopened.', 422);
        }
        $note = $this->cleanText($note, 'Note');

        $milestone->status = 'rework';
        $milestone->reviewed_at = now();
        $milestone->reviewed_by = $userId;
        $milestone->review_note = $note;
        $this->milestones->save($milestone);

        $this->audit->record($userId, 'project.milestone.reopened', 'project', (int) $project->id, null, ['milestone_id' => (int) $milestone->id]);
        $this->notifier->toTeam($project, 'project_milestone', 'تم فتح مرحلة معتمدة للتعديل',
            '"' . $this->notifier->projectTitle($project) . '": ' . $milestone->title . ($note ? ' — ' . mb_substr($note, 0, 140) : ''), 'milestones', $userId, 'high');

        return $this->present($milestone);
    }

    private function findOrFail(Project $project, int $milestoneId): ProjectMilestone
    {
        $milestone = $this->milestones->findForProject($milestoneId, (int) $project->id);
        if (!$milestone) {
            throw new \RuntimeException('Milestone not found.', 404);
        }

        return $milestone;
    }

    /**
     * @param bool $creating بيطلب title في الإنشاء بس؛ في التعديل بيرجّع الحقول المبعوتة بس.
     * @return array<string,mixed>
     */
    private function validated(array $input, bool $creating): array
    {
        $out = [];

        if ($creating || array_key_exists('title', $input)) {
            $title = trim((string) ($input['title'] ?? ''));
            if ($title === '') {
                throw new \RuntimeException('Milestone title is required.', 422);
            }
            if (mb_strlen($title) > ProjectMilestone::MAX_TITLE) {
                throw new \RuntimeException('Milestone title is too long (max ' . ProjectMilestone::MAX_TITLE . ' characters).', 422);
            }
            $out['title'] = $title;
        }

        if (array_key_exists('description', $input)) {
            $out['description'] = $this->cleanText($input['description'], 'Description');
        }

        if (array_key_exists('due_at', $input)) {
            $out['due_at'] = $this->parseDate($input['due_at']);
        }

        if (array_key_exists('weight', $input)) {
            $w = $input['weight'];
            if ($w === null || $w === '') {
                $w = 0;
            }
            if (!is_numeric($w) || (int) $w < 0 || (int) $w > 100) {
                throw new \RuntimeException('Weight must be between 0 and 100.', 422);
            }
            $out['weight'] = (int) $w;
        }

        return $out;
    }

    private function parseDate($value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $value)->setTimezone('UTC');
        } catch (\Throwable $e) {
            throw new \RuntimeException('Invalid due date.', 422);
        }
    }

    private function cleanText($value, string $label): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > ProjectMilestone::MAX_TEXT) {
            throw new \RuntimeException($label . ' is too long (max ' . ProjectMilestone::MAX_TEXT . ' characters).', 422);
        }

        return $text;
    }

    private function differs(?Carbon $a, ?Carbon $b): bool
    {
        if ($a === null || $b === null) {
            return $a !== $b;
        }

        return !$a->equalTo($b);
    }

    /** @return array<string,mixed> */
    public function present(ProjectMilestone $m): array
    {
        return [
            'id'              => (int) $m->id,
            'title'           => $m->title,
            'description'     => $m->description,
            'due_at'          => $m->due_at?->toIso8601String(),
            'weight'          => (int) $m->weight,
            'status'          => $m->status,
            'sort_order'      => (int) $m->sort_order,
            'is_overdue'      => $m->isOverdue(),
            'submitted_at'    => $m->submitted_at?->toIso8601String(),
            'submission_note' => $m->submission_note,
            'reviewed_at'     => $m->reviewed_at?->toIso8601String(),
            'review_note'     => $m->review_note,
            'created_at'      => $m->created_at?->toIso8601String(),
            'updated_at'      => $m->updated_at?->toIso8601String(),
        ];
    }
}
