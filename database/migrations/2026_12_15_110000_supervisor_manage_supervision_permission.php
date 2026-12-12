<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * صلاحية المشرف الجديدة للدفعة 6:
 *   manage_supervision — إضافة/إزالة مشرفين مشاركين على المشروع، وطلب نقل مشروع/طالب لمشرف تاني.
 *
 * عشان مفيش مشرف حالي يخسر حاجة: أي مشرف (وإسناد ليه permissions خاصة) عنده manage_projects بياخد الصلاحية الجديدة.
 * إسنادات المشرف المشارك (role = 'co') مبتاخدهاش أبدًا — المشارك مينفعش يدير الإشراف.
 */
return new class extends Migration
{
    private const ADDED = 'manage_supervision';

    public function up(): void
    {
        $this->expand('supervisors', false);
        $this->expand('supervisor_assignments', true);
    }

    public function down(): void
    {
        foreach (['supervisors', 'supervisor_assignments'] as $table) {
            if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'permissions')) {
                continue;
            }
            DB::table($table)->whereNotNull('permissions')->where('permissions', '!=', '')->orderBy('id')->each(function ($row) use ($table) {
                $current = $this->parse($row->permissions);
                $next = array_values(array_diff($current, [self::ADDED]));
                if ($next !== $current) {
                    DB::table($table)->where('id', $row->id)->update(['permissions' => implode(',', $next)]);
                }
            });
        }
    }

    private function expand(string $table, bool $skipCo): void
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'permissions')) {
            return;
        }

        $hasRole = $skipCo && Schema::hasColumn($table, 'role');

        DB::table($table)->whereNotNull('permissions')->where('permissions', '!=', '')->orderBy('id')->each(function ($row) use ($table, $hasRole) {
            if ($hasRole && ($row->role ?? 'primary') === 'co') {
                return;
            }
            $current = $this->parse($row->permissions);
            if (!in_array('manage_projects', $current, true)) {
                return;
            }
            $next = array_values(array_unique(array_merge($current, [self::ADDED])));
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
