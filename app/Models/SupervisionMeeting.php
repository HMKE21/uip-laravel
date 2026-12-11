<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * يطابق جدول `supervision_meetings` — الدفعة 4.
 * اجتماع إشراف بين المشرف وفريق مشروع (starts_at بالـ UTC).
 */
class SupervisionMeeting extends Model
{
    protected $table = 'supervision_meetings';

    public const STATUSES = ['scheduled', 'completed', 'cancelled'];
    public const MODES = ['in_person', 'online'];

    public const MAX_TITLE = 190;
    public const MAX_TEXT = 5000;
    public const MIN_DURATION = 5;
    public const MAX_DURATION = 480;

    protected $fillable = [
        'project_id', 'created_by', 'title', 'agenda', 'starts_at', 'duration_minutes', 'mode', 'location',
        'meeting_url', 'status', 'minutes', 'action_items', 'cancel_reason', 'completed_at', 'completed_by',
        'reminder_24h_at', 'reminder_1h_at',
    ];

    protected $casts = [
        'starts_at'        => 'datetime',
        'completed_at'     => 'datetime',
        'reminder_24h_at'  => 'datetime',
        'reminder_1h_at'   => 'datetime',
        'duration_minutes' => 'integer',
    ];

    public function endsAt(): \Illuminate\Support\Carbon
    {
        return $this->starts_at->copy()->addMinutes((int) $this->duration_minutes);
    }
}
