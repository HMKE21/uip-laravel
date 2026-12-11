<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * يطابق جدول `project_supervisor_comments` — الدفعة 2.
 * قناة تعليقات/feedback رسمية بين المشرف وفريق المشروع (منفصلة عن
 * project_discussion_messages اللي هي نقاش الفريق الداخلي).
 */
class ProjectSupervisorComment extends Model
{
    protected $table = 'project_supervisor_comments';

    public const KINDS = ['comment', 'feedback', 'change_request'];

    /** team = المشرف + الفريق، supervisors = ملاحظة خاصة بالمشرفين ومتظهرش للطلاب. */
    public const VISIBILITIES = ['team', 'supervisors'];

    public const MAX_BODY = 5000;

    protected $fillable = [
        'project_id', 'user_id', 'parent_id', 'author_role', 'kind', 'visibility',
        'body', 'resolved_at', 'resolved_by',
    ];

    protected $casts = [
        'resolved_at' => 'datetime',
    ];

    public function isResolved(): bool
    {
        return $this->resolved_at !== null;
    }

    public function isReply(): bool
    {
        return $this->parent_id !== null;
    }
}
