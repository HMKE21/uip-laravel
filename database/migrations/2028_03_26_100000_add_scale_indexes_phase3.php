<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 3 (scale) indexes: the student roster now filters / sorts / counts in SQL (StudentRepository::paginateWithStats),
 * and every roster row counts that student's projects.
 *
 * Safe to run more than once: skips missing tables/columns and anything an existing index (or foreign key) already covers
 * with the same leading columns. A failure on one index is logged and never stops the deploy.
 */
return new class extends Migration
{
    /** [table, columns, index name] */
    private const INDEXES = [
        // roster of a university / of a faculty, optionally narrowed by group or department
        ['students', ['university_id', 'faculty_id'], 'idx_students_uni_faculty'],
        ['students', ['faculty_id', 'department_id'], 'idx_students_faculty_dept'],
        ['students', ['university_id', 'group_id'], 'idx_students_uni_group'],
        // COUNT(*) of a student's projects (and of the published ones), run once per roster row
        ['projects', ['owner_id', 'status'], 'idx_projects_owner_status'],
        // account status filter + sort of the roster
        ['users', ['status'], 'idx_users_status'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as [$table, $cols, $name]) {
            try {
                if (!Schema::hasTable($table) || !Schema::hasColumns($table, $cols) || $this->covered($table, $cols)) {
                    continue;
                }
                Schema::table($table, function (Blueprint $t) use ($cols, $name) {
                    $t->index($cols, $name);
                });
            } catch (\Throwable $e) {
                Log::warning("scale index {$name} skipped: " . $e->getMessage());
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, $cols, $name]) {
            try {
                if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
                }
            } catch (\Throwable $e) {
                Log::warning("scale index {$name} not dropped: " . $e->getMessage());
            }
        }
    }

    private function covered(string $table, array $cols): bool
    {
        foreach (Schema::getIndexes($table) as $idx) {
            $have = array_map('strtolower', $idx['columns'] ?? []);
            if (array_slice($have, 0, count($cols)) === array_map('strtolower', $cols)) {
                return true;
            }
        }

        return false;
    }
};
