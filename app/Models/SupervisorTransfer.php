<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * سجل نقل الإشراف — الدفعة 6. يطابق جدول `supervisor_transfers`.
 * صف واحد = طلب/عملية نقل واحدة (مشروع | طالب | نطاق | كل شيء) من مشرف لمشرف.
 */
class SupervisorTransfer extends Model
{
    public const KINDS = ['project', 'student', 'scope', 'all'];

    public const STATUS_REQUESTED = 'requested';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_REJECTED  = 'rejected';
    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'supervisor_transfers';

    const UPDATED_AT = 'updated_at';

    protected $fillable = [
        'university_id', 'kind', 'status', 'project_id', 'student_user_id', 'assignment_id',
        'from_supervisor_id', 'to_supervisor_id', 'reason', 'decision_note',
        'requested_by', 'requested_role', 'decided_by', 'result', 'decided_at',
    ];

    protected $casts = [
        'result'     => 'array',
        'decided_at' => 'datetime',
    ];
}
