<?php

namespace App\Repositories;

use App\Models\SupervisorTransfer;
use Illuminate\Support\Facades\DB;

/**
 * استعلامات الدفعة 6 — فريق الإشراف على مشروع (أساسي + مشاركين) وسجل النقل.
 * القراءة بس + إنشاء/تحديث سجل النقل؛ تغيير الإسنادات نفسه بيحصل في الخدمات جوّه transaction.
 */
class SupervisionRepository
{
    /** أعمدة المشرف اللي بنحتاجها في عرض الفريق. */
    private const SUP_COLS = 'sup.user_id, sup.full_name, sup.email, sup.title, sup.department, sup.status AS supervisor_status, sup.permissions AS global_permissions, sup.max_projects';

    /** إسنادات من نوع "مشروع" على المشروع ده (أساسي أو مشارك). */
    public function projectRows(int $projectId): array
    {
        return DB::select(
            "SELECT sa.id AS assignment_id, sa.supervisor_id, sa.scope_type, sa.scope_value, sa.permissions, sa.role,
                    sa.added_by, sa.note, sa.created_at, " . self::SUP_COLS . "
             FROM supervisor_assignments sa
             INNER JOIN supervisors sup ON sup.id = sa.supervisor_id
             WHERE sa.scope_type = 'project' AND sa.project_id = ?
             ORDER BY sa.created_at ASC, sa.id ASC",
            [$projectId]
        );
    }

    /**
     * إسنادات النطاقات العامة (كلية/قسم/مجموعة/سنة) اللي بتغطي صاحب المشروع — نفس شروط
     * SupervisorAssignmentRepository::supervisorsForStudent() بس بترجّع صف الإسناد نفسه.
     */
    public function broadRows(int $ownerUserId): array
    {
        return DB::select(
            "SELECT sa.id AS assignment_id, sa.supervisor_id, sa.scope_type, sa.scope_value, sa.permissions, sa.role,
                    sa.added_by, sa.note, sa.created_at, " . self::SUP_COLS . "
             FROM students s
             INNER JOIN supervisor_assignments sa ON sa.university_id = s.university_id AND sa.scope_type <> 'project' AND (
                 (sa.scope_type = 'faculty'       AND s.faculty_id IS NOT NULL    AND CAST(sa.scope_value AS UNSIGNED) = s.faculty_id) OR
                 (sa.scope_type = 'department'    AND s.department_id IS NOT NULL AND CAST(sa.scope_value AS UNSIGNED) = s.department_id) OR
                 (sa.scope_type = 'group'         AND s.group_id IS NOT NULL      AND CAST(sa.scope_value AS UNSIGNED) = s.group_id) OR
                 (sa.scope_type = 'academic_year' AND s.academic_year IS NOT NULL AND sa.scope_value = CAST(s.academic_year AS CHAR) COLLATE utf8mb4_unicode_ci)
             )
             INNER JOIN supervisors sup ON sup.id = sa.supervisor_id
             WHERE s.user_id = ?
             ORDER BY sa.created_at ASC, sa.id ASC",
            [$ownerUserId]
        );
    }

    /** إسناد مشروع بعينه لمشرف بعينه (لو موجود). */
    public function projectAssignment(int $projectId, int $supervisorId): ?object
    {
        return DB::selectOne(
            "SELECT sa.* FROM supervisor_assignments sa
             WHERE sa.scope_type = 'project' AND sa.project_id = ? AND sa.supervisor_id = ? LIMIT 1",
            [$projectId, $supervisorId]
        );
    }

    /** صف إسناد بالـ id مع صف مشرفه — للتحقق من الملكية. */
    public function assignmentWithSupervisor(int $assignmentId): ?object
    {
        return DB::selectOne(
            "SELECT sa.*, sup.user_id AS supervisor_user_id, sup.university_id AS supervisor_university_id
             FROM supervisor_assignments sa
             INNER JOIN supervisors sup ON sup.id = sa.supervisor_id
             WHERE sa.id = ? LIMIT 1",
            [$assignmentId]
        );
    }

    /**
     * المشاريع اللي المشرف مشارك (co) فيها — للصفحة بتاعته.
     *
     * @return array<int,object>
     */
    public function coProjectsFor(int $supervisorId): array
    {
        return DB::select(
            "SELECT sa.id AS assignment_id, sa.permissions, sa.note, sa.added_by, sa.created_at AS since,
                    p.id, p.uuid, p.status, p.title_ar, p.title_en, u.full_name AS owner_name
             FROM supervisor_assignments sa
             INNER JOIN projects p ON p.id = sa.project_id
             LEFT JOIN users u ON u.id = p.owner_id
             WHERE sa.supervisor_id = ? AND sa.scope_type = 'project' AND sa.role = 'co'
             ORDER BY sa.created_at DESC, sa.id DESC",
            [$supervisorId]
        );
    }

    /** مشاريع طالب (بصاحبها) داخل جامعة معيّنة. */
    public function projectsOwnedBy(int $studentUserId, int $universityId): array
    {
        return DB::select(
            'SELECT p.id, p.uuid, p.status, p.title_ar, p.title_en, p.owner_id
             FROM projects p WHERE p.owner_id = ? AND p.university_id = ? ORDER BY p.created_at DESC',
            [$studentUserId, $universityId]
        );
    }

    public function activeSupervisorsForUniversity(int $universityId, ?int $exceptSupervisorId = null): array
    {
        $sql = "SELECT sup.id, sup.user_id, sup.full_name, sup.email, sup.title, sup.department, sup.max_projects
                FROM supervisors sup
                WHERE sup.university_id = ? AND sup.status = 'active' AND sup.user_id IS NOT NULL";
        $bind = [$universityId];
        if ($exceptSupervisorId !== null) {
            $sql .= ' AND sup.id <> ?';
            $bind[] = $exceptSupervisorId;
        }
        $sql .= ' ORDER BY sup.full_name ASC';

        return DB::select($sql, $bind);
    }

    public function updateAssignment(int $assignmentId, array $fields): void
    {
        DB::table('supervisor_assignments')->where('id', $assignmentId)->update($fields);
    }

    public function deleteAssignment(int $assignmentId): void
    {
        DB::table('supervisor_assignments')->where('id', $assignmentId)->delete();
    }

    public function insertAssignment(array $fields): int
    {
        return (int) DB::table('supervisor_assignments')->insertGetId($fields + ['created_at' => now()]);
    }

    // ------------------------------------------------------------------ transfers

    public function createTransfer(array $data): SupervisorTransfer
    {
        return SupervisorTransfer::create($data);
    }

    public function findTransfer(int $id, int $universityId): ?SupervisorTransfer
    {
        $t = SupervisorTransfer::find($id);

        return ($t && (int) $t->university_id === $universityId) ? $t : null;
    }

    /**
     * قايمة النقل مع أسماء المشرفين والمشروع والطالب.
     * فلاتر: status, supervisor_id (من أو إلى), kind. $supervisorId ثابت = سجل مشرف بعينه (من/إلى).
     *
     * @return array{rows: array<int,array<string,mixed>>, total: int}
     */
    public function searchTransfers(int $universityId, array $filters, int $page, int $perPage): array
    {
        $q = DB::table('supervisor_transfers as t')
            ->leftJoin('supervisors as f', 'f.id', '=', 't.from_supervisor_id')
            ->leftJoin('supervisors as o', 'o.id', '=', 't.to_supervisor_id')
            ->leftJoin('projects as p', 'p.id', '=', 't.project_id')
            ->leftJoin('users as su', 'su.id', '=', 't.student_user_id')
            ->leftJoin('users as rq', 'rq.id', '=', 't.requested_by')
            ->where('t.university_id', $universityId);

        if (!empty($filters['status'])) {
            $q->where('t.status', (string) $filters['status']);
        }
        if (!empty($filters['kind'])) {
            $q->where('t.kind', (string) $filters['kind']);
        }
        if (!empty($filters['supervisor_id'])) {
            $sid = (int) $filters['supervisor_id'];
            $q->where(fn ($w) => $w->where('t.from_supervisor_id', $sid)->orWhere('t.to_supervisor_id', $sid));
        }
        if (!empty($filters['requested_by'])) {
            $q->where('t.requested_by', (int) $filters['requested_by']);
        }
        if (!empty($filters['project_id'])) {
            $q->where('t.project_id', (int) $filters['project_id']);
        }

        $total = (int) (clone $q)->count();
        $rows = $q->orderByDesc('t.id')
            ->limit($perPage)->offset(max(0, $page - 1) * $perPage)
            ->get([
                't.*',
                'f.full_name as from_name', 'o.full_name as to_name',
                'p.uuid as project_uuid', 'p.title_ar as project_title_ar', 'p.title_en as project_title_en',
                'su.full_name as student_name', 'rq.full_name as requested_by_name',
            ])
            ->map(fn ($r) => (array) $r)
            ->all();

        return ['rows' => $rows, 'total' => $total];
    }
}
