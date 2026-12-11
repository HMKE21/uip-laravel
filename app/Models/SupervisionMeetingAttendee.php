<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** يطابق جدول `supervision_meeting_attendees` — الدفعة 4. */
class SupervisionMeetingAttendee extends Model
{
    protected $table = 'supervision_meeting_attendees';

    public const RSVPS = ['pending', 'accepted', 'declined'];

    protected $fillable = ['meeting_id', 'user_id', 'role', 'rsvp', 'attended', 'responded_at'];

    protected $casts = [
        'attended'     => 'boolean',
        'responded_at' => 'datetime',
    ];
}
