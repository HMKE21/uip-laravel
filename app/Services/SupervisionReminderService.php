<?php

namespace App\Services;

use App\Models\Project;
use App\Repositories\ProjectMilestoneRepository;
use App\Repositories\SupervisionMeetingRepository;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * تذكيرات المراحل واجتماعات الإشراف — الدفعة 4. بيتنادى من الأمر supervision:send-reminders.
 *
 * المراحل (للي لسه pending/rework وليها موعد): نافذة واحدة بس في كل مرة — أصغر نافذة منطبقة
 * (نفس منطق ProjectDeadlineReminderService): due_3d ← due_1d ← overdue.
 *   - الفريق بياخد الـ 3 أنواع، والمشرفين بياخدوا overdue بس.
 *   - الـ dedup عبر project_milestone_reminders (milestone + user + kind) — insertOrIgnore عشان
 *     تشغيلتين متزامنتين ميبعتوش مرتين. تغيير الموعد بيمسح التذكيرات (ProjectMilestoneService).
 *
 * الاجتماعات (scheduled فقط): تذكير 24 ساعة وتذكير ساعة لكل المدعوّين ما عدا اللي اعتذر.
 *   لو أول تشغيل بعد ما بقى أقل من ساعة، بيتبعت تذكير الساعة بس (والـ 24س بيتعلّم كمان).
 *   الـ dedup في أعمدة reminder_24h_at / reminder_1h_at (بتتصفّر لو الموعد اتغيّر).
 */
class SupervisionReminderService
{
    public function __construct(
        private ProjectMilestoneRepository $milestones,
        private SupervisionMeetingRepository $meetings,
        private SupervisionNotifier $notifier
    ) {
    }

    /** @return array{milestones:int,meetings:int} عدد الإشعارات المتبعتة. */
    public function sweep(): array
    {
        $out = ['milestones' => 0, 'meetings' => 0];
        if (Schema::hasTable('project_milestones') && Schema::hasTable('project_milestone_reminders')) {
            $out['milestones'] = $this->sweepMilestones();
        }
        if (Schema::hasTable('supervision_meetings')) {
            $out['meetings'] = $this->sweepMeetings();
        }

        return $out;
    }

    private function sweepMilestones(): int
    {
        $sent = 0;
        $projects = [];
        $now = now();

        foreach ($this->milestones->awaitingBefore($now->copy()->addDays(3)) as $row) {
            $due = Carbon::parse($row->due_at, 'UTC');
            $kind = $due->lte($now) ? 'overdue' : ($due->lte($now->copy()->addDay()) ? 'due_1d' : 'due_3d');

            $project = $projects[$row->project_id] ??= Project::find((int) $row->project_id);
            if (!$project) {
                continue;
            }

            [$title, $when] = match ($kind) {
                'overdue' => ['مرحلة متأخرة عن موعدها', 'فات موعد تسليمها'],
                'due_1d'  => ['مرحلة موعدها خلال يوم', 'موعد تسليمها ' . $due->format('Y-m-d H:i') . ' UTC'],
                default   => ['مرحلة قرب موعدها', 'موعد تسليمها ' . $due->format('Y-m-d H:i') . ' UTC'],
            };
            $body = '"' . $this->notifier->projectTitle($project) . '": ' . $row->title . ' — ' . $when;
            $priority = $kind === 'overdue' ? 'high' : 'normal';

            foreach ($this->notifier->teamUserIds($project) as $uid) {
                if ($this->milestones->markReminderSent((int) $row->id, $uid, $kind)) {
                    $this->notifier->toUser($project, $uid, false, 'project_milestone', $title, $body, 'milestones', $priority);
                    $sent++;
                }
            }

            if ($kind === 'overdue') {
                foreach ($this->notifier->supervisorUserIds($project) as $uid) {
                    if ($this->milestones->markReminderSent((int) $row->id, $uid, $kind)) {
                        $this->notifier->toUser($project, $uid, true, 'project_milestone', 'مرحلة متأخرة في مشروع تشرف عليه', $body, 'milestones', 'high');
                        $sent++;
                    }
                }
            }
        }

        return $sent;
    }

    private function sweepMeetings(): int
    {
        $sent = 0;
        $projects = [];
        $now = now();

        foreach ($this->meetings->scheduledBetween($now, $now->copy()->addDay()) as $meeting) {
            $inLastHour = $meeting->starts_at->lte($now->copy()->addHour());
            if ($inLastHour) {
                if ($meeting->reminder_1h_at !== null) {
                    continue;
                }
                $label = 'خلال ساعة';
            } else {
                if ($meeting->reminder_24h_at !== null) {
                    continue;
                }
                $label = 'خلال 24 ساعة';
            }

            $project = $projects[$meeting->project_id] ??= Project::find((int) $meeting->project_id);
            if (!$project) {
                continue;
            }

            // علّم الأول (لو الإرسال وقع في النص مش هيتكرر)، وبعدين ابعت.
            $meeting->reminder_24h_at = $meeting->reminder_24h_at ?? $now;
            if ($inLastHour) {
                $meeting->reminder_1h_at = $now;
            }
            $this->meetings->save($meeting);

            $body = '"' . $this->notifier->projectTitle($project) . '": ' . $meeting->title . ' — ' . $meeting->starts_at->format('Y-m-d H:i') . ' UTC'
                . ($meeting->mode === 'online' ? ' (أونلاين)' : ($meeting->location ? ' — ' . $meeting->location : ''));

            $attendees = $this->meetings->attendeesFor([(int) $meeting->id])[(int) $meeting->id] ?? [];
            foreach ($attendees as $a) {
                if ($a['rsvp'] === 'declined') {
                    continue;
                }
                $this->notifier->toUser($project, (int) $a['user_id'], $a['role'] === 'supervisor', 'project_meeting',
                    'تذكير باجتماع إشراف ' . $label, $body, 'meetings', $inLastHour ? 'high' : 'normal');
                $sent++;
            }
        }

        return $sent;
    }
}
