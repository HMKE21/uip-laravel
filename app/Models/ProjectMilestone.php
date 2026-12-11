<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * يطابق جدول `project_milestones` — الدفعة 4.
 * مرحلة من مراحل المشروع بموعد تسليم: pending → submitted → approved | rework.
 */
class ProjectMilestone extends Model
{
    protected $table = 'project_milestones';

    public const STATUSES = ['pending', 'submitted', 'approved', 'rework'];

    public const MAX_TITLE = 190;
    public const MAX_TEXT = 5000;

    protected $fillable = [
        'project_id', 'created_by', 'title', 'description', 'due_at', 'weight', 'status', 'sort_order',
        'submitted_at', 'submitted_by', 'submission_note', 'reviewed_at', 'reviewed_by', 'review_note',
    ];

    protected $casts = [
        'due_at'       => 'datetime',
        'submitted_at' => 'datetime',
        'reviewed_at'  => 'datetime',
        'weight'       => 'integer',
        'sort_order'   => 'integer',
    ];

    /** المرحلة لسه محتاجة تسليم من الفريق (pending أو مرجّعة للتعديل). */
    public function awaitsTeam(): bool
    {
        return in_array($this->status, ['pending', 'rework'], true);
    }

    public function isOverdue(): bool
    {
        return $this->awaitsTeam() && $this->due_at !== null && $this->due_at->isPast();
    }
}
