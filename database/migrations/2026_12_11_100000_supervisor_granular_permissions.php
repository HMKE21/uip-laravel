<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * صلاحيات المشرف الدقيقة — الدفعة 1.
 *
 * 1) supervisor_assignments.permissions: CSV اختياري على مستوى كل إسناد (نطاق).
 *    NULL = الإسناد ده بيورّث صلاحيات المشرف العامة (supervisors.permissions)،
 *    قيمة (حتى فاضية "") = الإسناد ده بصلاحياته هو بس. يعني الجامعة تقدر تدّي
 *    المشرف "اعتماد + تقييم" على كلية، و"عرض بس" على مشروع تاني.
 *
 * 2) الصلاحيات الجديدة اتفصلت من القديمة، فعشان مفيش مشرف حالي يخسر حاجة كان بيعملها:
 *      manage_projects → + grade_projects, view_project_files, comment_projects
 *      view_students   → + view_student_details
 *    (التقييم كان جوه manage_projects قبل كده.)
 */
return new class extends Migration
{
    private const EXPAND = [
        'manage_projects' => ['grade_projects', 'view_project_files', 'comment_projects'],
        'view_students'   => ['view_student_details'],
    ];

    public function up(): void
    {
        if (Schema::hasTable('supervisor_assignments') && !Schema::hasColumn('supervisor_assignments', 'permissions')) {
            Schema::table('supervisor_assignments', function (Blueprint $table) {
                $table->string('permissions', 500)->nullable()->after('project_id');
            });
        }

        if (!Schema::hasTable('supervisors')) {
            return;
        }

        DB::table('supervisors')->whereNotNull('permissions')->where('permissions', '!=', '')->orderBy('id')
            ->each(function ($row) {
                $current = array_values(array_filter(array_map('trim', explode(',', (string) $row->permissions))));
                $next = $current;
                foreach (self::EXPAND as $legacy => $added) {
                    if (in_array($legacy, $current, true)) {
                        $next = array_merge($next, $added);
                    }
                }
                $next = array_values(array_unique($next));
                if ($next !== $current) {
                    DB::table('supervisors')->where('id', $row->id)->update(['permissions' => implode(',', $next)]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasTable('supervisor_assignments') && Schema::hasColumn('supervisor_assignments', 'permissions')) {
            Schema::table('supervisor_assignments', function (Blueprint $table) {
                $table->dropColumn('permissions');
            });
        }
    }
};
