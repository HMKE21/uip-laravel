<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * منقولة من app/Models/SupervisorAssignment.php القديمة — بند 9
 * (Supervisors). يطابق جدول `supervisor_assignments` (migration 096).
 * صف واحد = نطاق واحد مُسند لمشرف: إما مطابقة faculty/department/
 * academic_year/group نصية، أو مشروع واحد مُعيّن بالاسم.
 */
class SupervisorAssignment extends Model
{
    protected $table = 'supervisor_assignments';

    // الجدول فيه created_at بس (migration 134) من غير updated_at — من غير السطر ده
    // Eloquent بيحاول يكتب updated_at في create() فيرجّع 500 "Server Error" عند إسناد نطاق.
    const UPDATED_AT = null;

    protected $fillable = [
        'supervisor_id', 'university_id', 'scope_type', 'scope_value', 'project_id',
        // CSV صلاحيات خاصة بالإسناد ده (NULL = بيورّث صلاحيات المشرف العامة).
        'permissions',
        // الدفعة 6: 'primary' (الافتراضي) | 'co' (مشرف مشارك — إسناد مشروع بصلاحيات محددة)، ومين أضافه وملاحظة.
        'role', 'added_by', 'note',
    ];
}
