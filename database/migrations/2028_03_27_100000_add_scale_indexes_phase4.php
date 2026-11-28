<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 (scale) indexes: projects / groups / faculties / academic staff / supervisors / courses / meetings lists now
 * search, count and page in SQL, so the columns they filter, sort and count by need an index.
 *
 * Safe to run more than once: skips missing tables/columns and anything an existing index (or foreign key) already covers
 * with the same leading columns. A failure on one index is logged and never stops the deploy.
 */
return new class extends Migration
{
    /** [table, columns, index name] */
    private const INDEXES = [
        // "my projects": owned (owner + newest first) and shared (team membership lookup)
        ['projects', ['owner_id', 'created_at'], 'idx_projects_owner_created'],
        ['project_team_members', ['user_id', 'status'], 'idx_ptm_user_status'],
        // groups list + live members_count
        ['student_groups', ['university_id', 'name'], 'idx_groups_uni_name'],
        ['students', ['group_id'], 'idx_students_group'],
        // faculties list (status tab) + departments_count
        ['faculties', ['university_id', 'status'], 'idx_faculties_uni_status'],
        ['departments', ['faculty_id', 'deleted_at'], 'idx_departments_faculty_deleted'],
        // academic staff roster / supervisors roster
        ['academic_staff', ['university_id', 'faculty_id'], 'idx_staff_uni_faculty'],
        ['academic_staff', ['faculty_id'], 'idx_staff_faculty'],
        ['supervisors', ['university_id', 'created_at'], 'idx_supervisors_uni_created'],
        // courses list + enrolled count / "my courses"
        ['courses', ['university_id', 'status', 'code'], 'idx_courses_uni_status_code'],
        ['course_enrollments', ['student_id', 'course_id'], 'idx_enroll_student_course'],
        ['course_enrollments', ['course_id'], 'idx_enroll_course'],
        // meetings of a user: hosted + invited
        ['meetings', ['host_user_id', 'id'], 'idx_meetings_host_id'],
        ['meeting_participants', ['user_id', 'meeting_id'], 'idx_mparticipants_user_meeting'],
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
