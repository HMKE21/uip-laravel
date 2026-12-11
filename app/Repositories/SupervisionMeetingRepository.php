<?php

namespace App\Repositories;

use App\Models\SupervisionMeeting;
use App\Models\SupervisionMeetingAttendee;
use Illuminate\Support\Facades\DB;

/**
 * Data access لجدولَي `supervision_meetings` و `supervision_meeting_attendees` — الدفعة 4.
 */
class SupervisionMeetingRepository
{
    /** اجتماعات المشروع (الأحدث موعدًا الأول). @return SupervisionMeeting[] */
    public function forProject(int $projectId): array
    {
        return SupervisionMeeting::where('project_id', $projectId)
            ->orderByDesc('starts_at')->orderByDesc('id')->get()->all();
    }

    public function findForProject(int $id, int $projectId): ?SupervisionMeeting
    {
        return SupervisionMeeting::where('id', $id)->where('project_id', $projectId)->first();
    }

    public function create(array $data): SupervisionMeeting
    {
        return SupervisionMeeting::create($data);
    }

    public function save(SupervisionMeeting $meeting): SupervisionMeeting
    {
        $meeting->save();

        return $meeting;
    }

    public function delete(SupervisionMeeting $meeting): void
    {
        $meeting->delete(); // الحضور بيتمسح بالـ cascade
    }

    /**
     * حضور مجموعة اجتماعات مدموج مع الاسم: [meeting_id => rows[]].
     * @param int[] $meetingIds
     * @return array<int,array<int,array<string,mixed>>>
     */
    public function attendeesFor(array $meetingIds): array
    {
        if (!$meetingIds) {
            return [];
        }
        $rows = DB::table('supervision_meeting_attendees as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->whereIn('a.meeting_id', $meetingIds)
            ->orderByRaw("a.role = 'supervisor' DESC")->orderBy('a.id')
            ->get(['a.meeting_id', 'a.user_id', 'a.role', 'a.rsvp', 'a.attended', 'a.responded_at', 'u.full_name']);

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->meeting_id][] = [
                'user_id' => (int) $r->user_id, 'name' => $r->full_name, 'role' => $r->role, 'rsvp' => $r->rsvp,
                'attended' => $r->attended === null ? null : (bool) $r->attended, 'responded_at' => $r->responded_at,
            ];
        }

        return $out;
    }

    public function findAttendee(int $meetingId, int $userId): ?SupervisionMeetingAttendee
    {
        return SupervisionMeetingAttendee::where('meeting_id', $meetingId)->where('user_id', $userId)->first();
    }

    /** @return int[] user ids المدعوّين. */
    public function attendeeIds(int $meetingId): array
    {
        return array_map('intval', SupervisionMeetingAttendee::where('meeting_id', $meetingId)->pluck('user_id')->all());
    }

    public function addAttendee(int $meetingId, int $userId, string $role): void
    {
        SupervisionMeetingAttendee::firstOrCreate(
            ['meeting_id' => $meetingId, 'user_id' => $userId],
            ['role' => $role, 'rsvp' => $role === 'supervisor' ? 'accepted' : 'pending']
        );
    }

    public function removeAttendeesNotIn(int $meetingId, array $keepUserIds): void
    {
        SupervisionMeetingAttendee::where('meeting_id', $meetingId)
            ->when($keepUserIds, fn ($q) => $q->whereNotIn('user_id', $keepUserIds))->delete();
    }

    /** لما الموعد يتغيّر: كل الفريق يرجع pending ويتصفّر الحضور (المشرف المنظّم يفضل accepted). */
    public function resetResponses(int $meetingId): void
    {
        SupervisionMeetingAttendee::where('meeting_id', $meetingId)->where('role', '!=', 'supervisor')
            ->update(['rsvp' => 'pending', 'responded_at' => null, 'attended' => null]);
    }

    public function setRsvp(SupervisionMeetingAttendee $attendee, string $rsvp): SupervisionMeetingAttendee
    {
        $attendee->rsvp = $rsvp;
        $attendee->responded_at = now();
        $attendee->save();

        return $attendee;
    }

    /** @param array<int,bool> $attendedByUserId */
    public function recordAttendance(int $meetingId, array $attendedByUserId): void
    {
        foreach ($attendedByUserId as $userId => $attended) {
            SupervisionMeetingAttendee::where('meeting_id', $meetingId)->where('user_id', (int) $userId)
                ->update(['attended' => (bool) $attended]);
        }
    }

    /**
     * اجتماعات جاية لمستخدم (مدعو) عبر كل مشاريعه — للجدول العام للمشرف والطالب.
     * @return \Illuminate\Support\Collection
     */
    public function upcomingForUser(int $userId, int $limit = 50)
    {
        return DB::table('supervision_meetings as m')
            ->join('supervision_meeting_attendees as a', 'a.meeting_id', '=', 'm.id')
            ->join('projects as p', 'p.id', '=', 'm.project_id')
            ->where('a.user_id', $userId)->where('m.status', 'scheduled')->where('m.starts_at', '>=', now()->subHours(2))
            ->whereNull('p.deleted_at')
            ->orderBy('m.starts_at')->limit($limit)
            ->get(['m.*', 'a.rsvp', 'p.uuid as project_uuid', 'p.title_ar as project_title_ar', 'p.title_en as project_title_en']);
    }

    /** اجتماعات متجدولة موعدها بين $from و $to — للتذكيرات. @return SupervisionMeeting[] */
    public function scheduledBetween(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        return SupervisionMeeting::where('status', 'scheduled')
            ->where('starts_at', '>', $from)->where('starts_at', '<=', $to)->orderBy('starts_at')->get()->all();
    }

    /**
     * تعارض موعد: هل المستخدم (المشرف) عنده اجتماع تاني متجدول بيتقاطع مع الفترة دي؟
     * بيرجع أول اجتماع متعارض أو null.
     */
    public function conflictFor(int $userId, \DateTimeInterface $start, \DateTimeInterface $end, ?int $exceptMeetingId = null): ?object
    {
        return DB::table('supervision_meetings as m')
            ->join('supervision_meeting_attendees as a', 'a.meeting_id', '=', 'm.id')
            ->where('a.user_id', $userId)->where('m.status', 'scheduled')
            ->when($exceptMeetingId, fn ($q) => $q->where('m.id', '!=', $exceptMeetingId))
            ->where('m.starts_at', '<', $end)
            ->whereRaw('DATE_ADD(m.starts_at, INTERVAL m.duration_minutes MINUTE) > ?', [$start])
            ->orderBy('m.starts_at')->first(['m.id', 'm.title', 'm.starts_at']);
    }

    /** إحصائية للدوشبورد: عدد اجتماعات مشاريع معيّنة بعد دلوقتي. @param int[] $projectIds */
    public function upcomingCountForProjects(array $projectIds): int
    {
        if (!$projectIds) {
            return 0;
        }

        return (int) SupervisionMeeting::whereIn('project_id', $projectIds)
            ->where('status', 'scheduled')->where('starts_at', '>=', now())->count();
    }
}
