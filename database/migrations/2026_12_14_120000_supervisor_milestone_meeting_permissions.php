<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * صلاحيات المشرف الجديدة للدفعة 4:
 *   manage_milestones  — إنشاء/تعديل/اعتماد/إرجاع مراحل المشروع.
 *   manage_meetings    — جدولة وإدارة اجتماعات الإشراف.
 *
 * عشان مفيش مشرف حالي يخسر حاجة: أي مشرف عنده manage_projects (وإسناداته اللي ليها
 * permissions خاصة) بياخد الصلاحيتين الجداد. القراءة (عرض المراحل والاجتماعات) متاحة
 * لأي مشرف نشط في النطاق، زي باقي صفحات المشروع.
 */
return new class extends Migration
{
    private const ADDED = ['manage_milestones', 'manage_meetings'];

    public function up(): void
    {
        $this->expand('supervisors');
        $this->expand('supervisor_assignments');
    }

    public function down(): void
    {
        foreach (['supervisors', 'supervisor_assignments'] as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'permissions')) {
                continue;
            }
            DB::table($table)->whereNotNull('permissions')->where('permissions', '!=', '')->orderBy('id')->each(function ($row) use ($table) {
                $current = $this->parse($row->permissions);
                $next = array_values(array_diff($current, self::ADDED));
                if ($next !== $current) {
                    DB::table($table)->where('id', $row->id)->update(['permissions' => implode(',', $next)]);
                }
            });
        }
    }

    private function expand(string $table): void
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'permissions')) {
            return;
        }

        DB::table($table)->whereNotNull('permissions')->where('permissions', '!=', '')->orderBy('id')->each(function ($row) use ($table) {
            $current = $this->parse($row->permissions);
            if (!in_array('manage_projects', $current, true)) {
                return;
            }
            $next = array_values(array_unique(array_merge($current, self::ADDED)));
            if ($next !== $current) {
                DB::table($table)->where('id', $row->id)->update(['permissions' => implode(',', $next)]);
            }
        });
    }

    /** @return string[] */
    private function parse($csv): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $csv))));
    }
};
