<?php

namespace App\Services;

use App\Repositories\SupervisorAssignmentRepository;
use App\Repositories\SupervisorRepository;

/**
 * نقطة القرار الوحيدة لصلاحيات المشرف — الدفعة 1.
 *
 * قبل كده كل كنترولر كان بيفحص in_array('manage_projects', permissionsForUser()) على مستوى
 * المشرف كله، يعني نفس الصلاحيات على كل نطاقاته. دلوقتي الصلاحية الفعلية بتتحسب على
 * المشروع/الطالب نفسه: اتحاد صلاحيات الإسنادات اللي بتغطيه (إسناد ليه صلاحيات خاصة بيه
 * بياخدها، وإسناد من غير صلاحيات خاصة بيورّث صلاحيات المشرف العامة).
 * برا النطاق = [] = ممنوع، حتى لو المشرف عنده الصلاحية عمومًا.
 *
 * كل الدوال بتاخد user id من التوكن (uip_user_id) — عمره ما يجي من العميل.
 */
class SupervisorAccessService
{
    public function __construct(
        private SupervisorRepository $supervisors,
        private SupervisorAssignmentRepository $assignments
    ) {
    }

    /** صلاحيات المشرف العامة (supervisors.permissions). [] لو مش مشرف شغال. */
    public function globalPermissions(int $userId): array
    {
        return $this->supervisors->permissionsForUser($userId);
    }

    /** @return string[] الصلاحيات الفعلية على مشروع بعينه. */
    public function forProject(int $userId, int $projectId): array
    {
        $supervisor = $this->supervisors->findActiveByUserId($userId);
        if (!$supervisor) {
            return [];
        }
        return $this->assignments->permissionsForProject(
            $supervisor->id,
            $supervisor->university_id,
            $this->globalPermissions($userId),
            $projectId
        );
    }

    /** @return string[] الصلاحيات الفعلية على طالب بعينه (user id بتاعه). */
    public function forStudent(int $userId, int $studentUserId): array
    {
        $supervisor = $this->supervisors->findActiveByUserId($userId);
        if (!$supervisor) {
            return [];
        }
        return $this->assignments->permissionsForStudent(
            $supervisor->id,
            $supervisor->university_id,
            $this->globalPermissions($userId),
            $studentUserId
        );
    }

    public function canOnProject(int $userId, string $permission, int $projectId): bool
    {
        return in_array($permission, $this->forProject($userId, $projectId), true);
    }

    public function canOnStudent(int $userId, string $permission, int $studentUserId): bool
    {
        return in_array($permission, $this->forStudent($userId, $studentUserId), true);
    }

    /** المشروع ده داخل نطاق المشرف (أي إسناد بيغطيه) بغض النظر عن الصلاحيات. */
    public function projectInScope(int $userId, int $projectId): bool
    {
        $supervisor = $this->supervisors->findActiveByUserId($userId);
        return $supervisor
            ? $this->assignments->projectInScope($supervisor->id, $supervisor->university_id, $projectId)
            : false;
    }
}
