<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * يطابق جدول `supervisor_student_notes` — الدفعة 3.
 * ملاحظة خاصة بالمشرفين على طالب (student_user_id = users.id بتاع الطالب). مش بتظهر للطلاب أبدًا.
 */
class SupervisorStudentNote extends Model
{
    protected $table = 'supervisor_student_notes';

    public const MAX_BODY = 5000;

    protected $fillable = ['student_user_id', 'author_user_id', 'body', 'pinned'];

    protected $casts = [
        'pinned' => 'boolean',
    ];
}
