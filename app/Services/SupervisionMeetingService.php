<?php

namespace App\Services;

use App\Models\Project;
use App\Models\SupervisionMeeting;
use App\Repositories\SupervisionMeetingRepository;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * منطق اجتماعات الإشراف — الدفعة 4.
 *
 * الكنترولر بيفحص النطاق/الصلاحية (manage_meetings للمشرف، عضوية الفريق للـ RSVP) قبل ما ينادي هنا.
 * القواعد:
 *   - الإنشاء: عنوان + موعد في المستقبل (UTC) + مدة 5–480 دقيقة + mode (in_person|online). online → لينك http(s) مطلوب.
 *   - تعارض: المشرف مينفعش يحجز اجتماعين متداخلين.
 *   - المدعوّين: المشرف المنظّم (rsvp=accepted) + كل الفريق (pending).
 *   - تعديل الموعد/المدة: بيصفّر ردود الفريق (rsvp=pending) وتذكيرات 24س/1س، وبيتبلّغ الفريق.
 *   - الإلغاء والإنهاء: على اجتماع scheduled بس. الإنهاء بيسجّل المحضر + بنود المتابعة + الحضور،
 *     ومتاح بعد ما الاجتماع يبدأ (بهامش 15 دقيقة). المحضر ينفع يتعدّل بعد كده.
 *   - الفريق بيردّ (accepted|declined) على اجتماع scheduled بس، والرد بيتبلّغ للمشرف المنظّم.
 * الإشعارات + الـ audit هنا. الأخطاء: \RuntimeException بكود HTTP (403/404/422).
 */
class SupervisionMeetingService
{
    public function __construct(
        private SupervisionMeetingRepository $meetings,
        private SupervisionNotifier $notifier,
        private AuditLogService $audit
    ) {
    }

    /** @return array<int,array<string,mixed>> */
    public function listForProject(int $projectId, int $viewerId): array
    {
        $rows = $this->meetings->forProject($projectId);
        $attendees = $this->meetings->attendeesFor(array_map(fn ($m) => (int) $m->id, $rows));

        return array_map(fn ($m) => $this->present($m, $attendees[(int) $m->id] ?? [], $viewerId), $rows);
    }

    /** @return array<string,mixed> */
    public function create(Project $project, int $userId, array $input): array
    {
        $data = $this->validated($input, true);
        $end = $data['starts_at']->copy()->addMinutes($data['duration_minutes']);
        $this->assertNoConflict($userId, $data['starts_at'], $end, null);

        $meeting = DB::transaction(function () use ($project, $userId, $data) {
            $meeting = $this->meetings->create($data + [
                'project_id' => (int) $project->id,
                'created_by' => $userId,
                'status'     => 'scheduled',
            ]);
            $this->meetings->addAttendee((int) $meeting->id, $userId, 'supervisor');
            foreach ($this->notifier->teamUserIds($project) as $uid) {
                if ($uid !== $userId) {
                    $this->meetings->addAttendee((int) $meeting->id, $uid, 'team');
                }
            }

            return $meeting;
        });

        $this->audit->record($userId, 'project.meeting.created', 'project', (int) $project->id, null, [
            'meeting_id' => (int) $meeting->id, 'starts_at' => $meeting->starts_at->toIso8601String(), 'mode' => $meeting->mode,
        ]);
        $this->notifier->toTeam($project, 'project_meeting', 'اجتماع إشراف جديد',
            '"' . $this->notifier->projectTitle($project) . '": ' . $meeting->title . ' — ' . $meeting->starts_at->format('Y-m-d H:i') . ' UTC', 'meetings', $userId, 'high');

        return $this->presentOne($meeting, $userId);
    }

    /** @return array<string,mixed> */
    public function update(Project $project, int $userId, int $meetingId, array $input): array
    {
        $meeting = $this->findOrFail($project, $meetingId);
        if ($meeting->status !== 'scheduled') {
            throw new \RuntimeException('Only a scheduled meeting can be edited.', 422);
        }

        $data = $this->validated($input, false, $meeting);
        $oldStart = $meeting->starts_at;
        $oldDuration = (int) $meeting->duration_minutes;

        $newStart = $data['starts_at'] ?? $meeting->starts_at;
        $newDuration = $data['duration_minutes'] ?? $oldDuration;
        $timeChanged = !$newStart->equalTo($oldStart) || $newDuration !== $oldDuration;
        if ($timeChanged) {
            $this->assertNoConflict((int) $meeting->created_by, $newStart, $newStart->copy()->addMinutes($newDuration), (int) $meeting->id);
        }

        $meeting->fill($data);
        if ($timeChanged) {
            $meeting->reminder_24h_at = null;
            $meeting->reminder_1h_at = null;
        }
        $this->meetings->save($meeting);

        // الفريق ممكن يكون اتغيّر: ضيف الجداد وشيل اللي مبقاش في الفريق (المنظّم بيفضل دايمًا).
        $team = $this->notifier->teamUserIds($project);
        foreach ($team as $uid) {
            if ($uid !== (int) $meeting->created_by) {
                $this->meetings->addAttendee((int) $meeting->id, $uid, 'team');
            }
        }
        $this->meetings->removeAttendeesNotIn((int) $meeting->id, array_merge($team, [(int) $meeting->created_by]));

        if ($timeChanged) {
            $this->meetings->resetResponses((int) $meeting->id);
            $this->notifier->toTeam($project, 'project_meeting', 'تغيير موعد اجتماع إشراف',
                '"' . $this->notifier->projectTitle($project) . '": ' . $meeting->title . ' — الموعد الجديد ' . $meeting->starts_at->format('Y-m-d H:i') . ' UTC. برجاء تأكيد الحضور من جديد.', 'meetings', $userId, 'high');
        }

        $this->audit->record($userId, 'project.meeting.updated', 'project', (int) $project->id, [
            'starts_at' => $oldStart->toIso8601String(), 'duration_minutes' => $oldDuration,
        ], [
            'meeting_id' => (int) $meeting->id, 'starts_at' => $meeting->starts_at->toIso8601String(), 'duration_minutes' => (int) $meeting->duration_minutes,
        ]);

        return $this->presentOne($meeting, $userId);
    }

    /** @return array<string,mixed> */
    public function cancel(Project $project, int $userId, int $meetingId, ?string $reason): array
    {
        $meeting = $this->findOrFail($project, $meetingId);
        if ($meeting->status !== 'scheduled') {
            throw new \RuntimeException('Only a scheduled meeting can be cancelled.', 422);
        }
        $reason = $reason !== null ? trim($reason) : null;
        if ($reason !== null && mb_strlen($reason) > 500) {
            throw new \RuntimeException('Cancel reason is too long (max 500 characters).', 422);
        }

        $meeting->status = 'cancelled';
        $meeting->cancel_reason = $reason !== '' ? $reason : null;
        $this->meetings->save($meeting);

        $this->audit->record($userId, 'project.meeting.cancelled', 'project', (int) $project->id, null, ['meeting_id' => (int) $meeting->id]);
        $this->notifier->toTeam($project, 'project_meeting', 'تم إلغاء اجتماع إشراف',
            '"' . $this->notifier->projectTitle($project) . '": ' . $meeting->title . ($meeting->cancel_reason ? ' — ' . $meeting->cancel_reason : ''), 'meetings', $userId, 'high');

        return $this->presentOne($meeting, $userId);
    }

    /**
     * إنهاء الاجتماع + المحضر + بنود المتابعة + الحضور.
     * @param array<int|string,mixed> $attendance [user_id => bool] اختياري؛ اللي مش مذكور بيفضل null.
     * @return array<string,mixed>
     */
    public function complete(Project $project, int $userId, int $meetingId, ?string $minutes, ?string $actionItems, array $attendance): array
    {
        $meeting = $this->findOrFail($project, $meetingId);
        if ($meeting->status !== 'scheduled') {
            throw new \RuntimeException('Only a scheduled meeting can be completed.', 422);
        }
        if ($meeting->starts_at->gt(now()->addMinutes(15))) {
            throw new \RuntimeException('This meeting has not started yet.', 422);
        }

        $meeting->status = 'completed';
        $meeting->completed_at = now();
        $meeting->completed_by = $userId;
        $meeting->minutes = $this->cleanText($minutes, 'Minutes');
        $meeting->action_items = $this->cleanText($actionItems, 'Action items');
        $this->meetings->save($meeting);

        $this->meetings->recordAttendance((int) $meeting->id, $this->validAttendance((int) $meeting->id, $attendance));

        $this->audit->record($userId, 'project.meeting.completed', 'project', (int) $project->id, null, ['meeting_id' => (int) $meeting->id]);
        $this->notifier->toTeam($project, 'project_meeting', 'تم تسجيل محضر اجتماع الإشراف',
            '"' . $this->notifier->projectTitle($project) . '": ' . $meeting->title, 'meetings', $userId);

        return $this->presentOne($meeting, $userId);
    }

    /** تعديل المحضر/البنود لاجتماع منتهي. @return array<string,mixed> */
    public function updateMinutes(Project $project, int $userId, int $meetingId, ?string $minutes, ?string $actionItems): array
    {
        $meeting = $this->findOrFail($project, $meetingId);
        if ($meeting->status !== 'completed') {
            throw new \RuntimeException('Minutes can only be edited for a completed meeting.', 422);
        }

        $meeting->minutes = $this->cleanText($minutes, 'Minutes');
        $meeting->action_items = $this->cleanText($actionItems, 'Action items');
        $this->meetings->save($meeting);
        $this->audit->record($userId, 'project.meeting.minutes_updated', 'project', (int) $project->id, null, ['meeting_id' => (int) $meeting->id]);

        return $this->presentOne($meeting, $userId);
    }

    public function delete(Project $project, int $userId, int $meetingId): void
    {
        $meeting = $this->findOrFail($project, $meetingId);
        if ($meeting->status === 'completed') {
            throw new \RuntimeException('A completed meeting cannot be deleted.', 422);
        }

        $this->audit->record($userId, 'project.meeting.deleted', 'project', (int) $project->id, [
            'meeting_id' => (int) $meeting->id, 'title' => $meeting->title, 'status' => $meeting->status,
        ], null);
        if ($meeting->status === 'scheduled') {
            $this->notifier->toTeam($project, 'project_meeting', 'تم إلغاء اجتماع إشراف',
                '"' . $this->notifier->projectTitle($project) . '": ' . $meeting->title, 'meetings', $userId, 'high');
        }
        $this->meetings->delete($meeting);
    }

    /** رد الفريق على الدعوة. @return array<string,mixed> */
    public function rsvp(Project $project, int $userId, int $meetingId, string $rsvp): array
    {
        if (!in_array($rsvp, ['accepted', 'declined'], true)) {
            throw new \RuntimeException('Invalid response.', 422);
        }
        $meeting = $this->findOrFail($project, $meetingId);
        if ($meeting->status !== 'scheduled') {
            throw new \RuntimeException('You can only respond to a scheduled meeting.', 422);
        }
        $attendee = $this->meetings->findAttendee((int) $meeting->id, $userId);
        if (!$attendee || $attendee->role === 'supervisor') {
            throw new \RuntimeException('Meeting not found.', 404);
        }

        $this->meetings->setRsvp($attendee, $rsvp);
        $this->audit->record($userId, 'project.meeting.rsvp', 'project', (int) $project->id, null, ['meeting_id' => (int) $meeting->id, 'rsvp' => $rsvp]);
        $this->notifier->toUser($project, (int) $meeting->created_by, true, 'project_meeting',
            $rsvp === 'accepted' ? 'عضو في الفريق أكّد حضور اجتماع' : 'عضو في الفريق اعتذر عن اجتماع',
            '"' . $this->notifier->projectTitle($project) . '": ' . $meeting->title, 'meetings');

        return $this->presentOne($meeting, $userId);
    }

    /** اجتماعات جاية للمستخدم عبر كل مشاريعه. @return array<int,array<string,mixed>> */
    public function upcomingForUser(int $userId, int $limit = 50): array
    {
        return $this->meetings->upcomingForUser($userId, $limit)->map(fn ($r) => [
            'id'               => (int) $r->id,
            'project_uuid'     => $r->project_uuid,
            'project_title_ar' => $r->project_title_ar,
            'project_title_en' => $r->project_title_en,
            'title'            => $r->title,
            'starts_at'        => Carbon::parse($r->starts_at, 'UTC')->toIso8601String(),
            'duration_minutes' => (int) $r->duration_minutes,
            'mode'             => $r->mode,
            'location'         => $r->location,
            'meeting_url'      => $r->meeting_url,
            'my_rsvp'          => $r->rsvp,
        ])->all();
    }

    private function findOrFail(Project $project, int $meetingId): SupervisionMeeting
    {
        $meeting = $this->meetings->findForProject($meetingId, (int) $project->id);
        if (!$meeting) {
            throw new \RuntimeException('Meeting not found.', 404);
        }

        return $meeting;
    }

    private function assertNoConflict(int $supervisorUserId, Carbon $start, Carbon $end, ?int $exceptId): void
    {
        $clash = $this->meetings->conflictFor($supervisorUserId, $start, $end, $exceptId);
        if ($clash) {
            throw new \RuntimeException('You already have a meeting at this time: "' . $clash->title . '" (' . Carbon::parse($clash->starts_at, 'UTC')->format('Y-m-d H:i') . ' UTC).', 422);
        }
    }

    /** @return array<int,bool> فقط المدعوّين فعلًا. */
    private function validAttendance(int $meetingId, array $attendance): array
    {
        $invited = $this->meetings->attendeeIds($meetingId);
        $out = [];
        foreach ($attendance as $uid => $attended) {
            if (in_array((int) $uid, $invited, true)) {
                $out[(int) $uid] = filter_var($attended, FILTER_VALIDATE_BOOLEAN);
            }
        }

        return $out;
    }

    /**
     * @param bool $creating في الإنشاء title وstarts_at مطلوبين؛ في التعديل بيرجّع الحقول المبعوتة بس.
     * @return array<string,mixed>
     */
    private function validated(array $input, bool $creating, ?SupervisionMeeting $existing = null): array
    {
        $out = [];

        if ($creating || array_key_exists('title', $input)) {
            $title = trim((string) ($input['title'] ?? ''));
            if ($title === '') {
                throw new \RuntimeException('Meeting title is required.', 422);
            }
            if (mb_strlen($title) > SupervisionMeeting::MAX_TITLE) {
                throw new \RuntimeException('Meeting title is too long (max ' . SupervisionMeeting::MAX_TITLE . ' characters).', 422);
            }
            $out['title'] = $title;
        }

        if (array_key_exists('agenda', $input)) {
            $out['agenda'] = $this->cleanText($input['agenda'], 'Agenda');
        }

        if ($creating || array_key_exists('starts_at', $input)) {
            if (($input['starts_at'] ?? null) === null || $input['starts_at'] === '') {
                throw new \RuntimeException('Meeting date and time are required.', 422);
            }
            try {
                $start = Carbon::parse((string) $input['starts_at'])->setTimezone('UTC');
            } catch (\Throwable $e) {
                throw new \RuntimeException('Invalid meeting date.', 422);
            }
            $changed = $existing === null || !$start->equalTo($existing->starts_at);
            if ($changed && $start->lt(now())) {
                throw new \RuntimeException('The meeting time must be in the future.', 422);
            }
            $out['starts_at'] = $start;
        }

        if ($creating || array_key_exists('duration_minutes', $input)) {
            $d = $input['duration_minutes'] ?? 30;
            if (!is_numeric($d) || (int) $d < SupervisionMeeting::MIN_DURATION || (int) $d > SupervisionMeeting::MAX_DURATION) {
                throw new \RuntimeException('Duration must be between ' . SupervisionMeeting::MIN_DURATION . ' and ' . SupervisionMeeting::MAX_DURATION . ' minutes.', 422);
            }
            $out['duration_minutes'] = (int) $d;
        }

        $mode = $input['mode'] ?? ($creating ? 'in_person' : null);
        if ($mode !== null) {
            if (!in_array($mode, SupervisionMeeting::MODES, true)) {
                throw new \RuntimeException('Invalid meeting mode.', 422);
            }
            $out['mode'] = $mode;
        }

        if (array_key_exists('location', $input)) {
            $loc = trim((string) ($input['location'] ?? ''));
            if (mb_strlen($loc) > 190) {
                throw new \RuntimeException('Location is too long (max 190 characters).', 422);
            }
            $out['location'] = $loc !== '' ? $loc : null;
        }

        if (array_key_exists('meeting_url', $input)) {
            $url = trim((string) ($input['meeting_url'] ?? ''));
            if ($url !== '') {
                if (mb_strlen($url) > 500 || !filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
                    throw new \RuntimeException('Meeting link must be a valid http(s) URL.', 422);
                }
            }
            $out['meeting_url'] = $url !== '' ? $url : null;
        }

        // اجتماع أونلاين لازم لينك، بعد تطبيق الجديد فوق الحالي.
        $finalMode = $out['mode'] ?? $existing?->mode ?? 'in_person';
        $finalUrl = array_key_exists('meeting_url', $out) ? $out['meeting_url'] : $existing?->meeting_url;
        if ($finalMode === 'online' && !$finalUrl) {
            throw new \RuntimeException('An online meeting requires a meeting link.', 422);
        }

        return $out;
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
        if (mb_strlen($text) > SupervisionMeeting::MAX_TEXT) {
            throw new \RuntimeException($label . ' is too long (max ' . SupervisionMeeting::MAX_TEXT . ' characters).', 422);
        }

        return $text;
    }

    /** @return array<string,mixed> */
    private function presentOne(SupervisionMeeting $meeting, int $viewerId): array
    {
        $attendees = $this->meetings->attendeesFor([(int) $meeting->id]);

        return $this->present($meeting, $attendees[(int) $meeting->id] ?? [], $viewerId);
    }

    /** @param array<int,array<string,mixed>> $attendees */
    private function present(SupervisionMeeting $m, array $attendees, int $viewerId): array
    {
        $mine = null;
        foreach ($attendees as $a) {
            if ((int) $a['user_id'] === $viewerId) {
                $mine = $a['rsvp'];
                break;
            }
        }

        return [
            'id'               => (int) $m->id,
            'title'            => $m->title,
            'agenda'           => $m->agenda,
            'starts_at'        => $m->starts_at->toIso8601String(),
            'ends_at'          => $m->endsAt()->toIso8601String(),
            'duration_minutes' => (int) $m->duration_minutes,
            'mode'             => $m->mode,
            'location'         => $m->location,
            'meeting_url'      => $m->meeting_url,
            'status'           => $m->status,
            'minutes'          => $m->minutes,
            'action_items'     => $m->action_items,
            'cancel_reason'    => $m->cancel_reason,
            'completed_at'     => $m->completed_at?->toIso8601String(),
            'created_by'       => (int) $m->created_by,
            'is_mine'          => (int) $m->created_by === $viewerId,
            'my_rsvp'          => $mine,
            'attendees'        => $attendees,
            'created_at'       => $m->created_at?->toIso8601String(),
            'updated_at'       => $m->updated_at?->toIso8601String(),
        ];
    }
}
