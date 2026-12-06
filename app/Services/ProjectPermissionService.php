<?php

namespace App\Services;

use App\Models\Project;
use App\Models\ProjectFile;
use App\Repositories\ProjectTeamMemberRepository;
use Illuminate\Support\Facades\DB;

/**
 * مصفوفة صلاحيات سايكل المشروع — مكان واحد بس بيحدد "مين يقدر يعمل إيه" على المشروع.
 *
 * الأدوار: owner (طالب صاحب المشروع) | student_member | collaborator | external_collaborator
 *          | supervisor | professor | principal_investigator (هيئة تدريس رسمية) | teaching_assistant (معيد).
 *
 * الصلاحيات (abilities):
 *   view              فتح المشروع وقراءته
 *   edit_details      تعديل بيانات المشروع (عنوان/ملخص/تاجات...)
 *   upload            رفع ملفات ونسخ جديدة
 *   delete_any_file   مسح أي ملف (غير ده: العضو بيمسح اللي رفعه هو بس)
 *   manage_team       إضافة/إزالة أعضاء
 *   manage_tasks      إنشاء وتوزيع المهام وتعديل أي مهمة (غير ده: العضو بيحدّث المهام المسندة له بس)
 *   manage_permissions تعديل مسؤوليات وصلاحيات الأعضاء
 *   comment           نقاش/تعليقات
 *   view_team_files   ملفات مستواها "الفريق"
 *   view_staff_files  ملفات مستواها "هيئة التدريس فقط"
 *   grade             تقييم المشروع
 *
 * المالك أو المشرف يقدر يمنح/يسحب (edit_details, upload, delete_any_file, manage_team, manage_tasks,
 * view_team_files, view_staff_files) لعضو بعينه عن طريق project_team_members.permissions.
 */
class ProjectPermissionService
{
    public const STAFF_ROLES    = ['supervisor', 'professor', 'principal_investigator', 'teaching_assistant'];
    public const OFFICIAL_ROLES = ['supervisor', 'professor', 'principal_investigator'];

    /** الصلاحيات اللي ينفع تتعدّل لعضو بعينه (whitelist). */
    public const GRANTABLE = ['edit_details', 'upload', 'delete_any_file', 'manage_team', 'manage_tasks', 'view_team_files', 'view_staff_files'];

    public const FILE_LEVELS = ['everyone', 'team', 'staff'];

    private const ALL = ['view', 'edit_details', 'upload', 'delete_any_file', 'manage_team', 'manage_tasks', 'manage_permissions', 'comment', 'view_team_files', 'view_staff_files', 'grade'];

    /** القيم الافتراضية لكل دور (قبل أي تجاوز). */
    private const DEFAULTS = [
        'student_member' => ['view', 'upload', 'manage_team', 'manage_tasks', 'comment', 'view_team_files'],
        'collaborator'   => ['view', 'upload', 'comment', 'view_team_files'],
        'external_collaborator' => ['view', 'comment'],
        'supervisor'     => ['view', 'manage_tasks', 'manage_permissions', 'comment', 'view_team_files', 'view_staff_files', 'grade'],
        'professor'      => ['view', 'manage_tasks', 'manage_permissions', 'comment', 'view_team_files', 'view_staff_files', 'grade'],
        'principal_investigator' => ['view', 'manage_tasks', 'manage_permissions', 'comment', 'view_team_files', 'view_staff_files', 'grade'],
        'teaching_assistant' => ['view', 'manage_tasks', 'comment', 'view_team_files', 'view_staff_files', 'grade'],
    ];

    public function __construct(private ProjectTeamMemberRepository $team)
    {
    }

    /**
     * @return array{role:?string,abilities:array<string,bool>,member_id:?int}
     */
    public function forUser(Project $project, int $userId): array
    {
        if ((int) $project->owner_id === $userId) {
            return ['role' => 'owner', 'member_id' => null, 'abilities' => array_merge(array_fill_keys(self::ALL, true), ['grade' => false])];
        }
        $member = $this->team->findAcceptedMember($project->id, $userId);
        if (!$member) {
            return ['role' => null, 'member_id' => null, 'abilities' => array_fill_keys(self::ALL, false)];
        }
        $granted = self::DEFAULTS[$member->role] ?? ['view', 'comment'];
        $abilities = array_fill_keys(self::ALL, false);
        foreach ($granted as $a) {
            $abilities[$a] = true;
        }
        foreach ((array) ($member->permissions ?? []) as $key => $value) {
            if (in_array($key, self::GRANTABLE, true)) {
                $abilities[$key] = (bool) $value;
            }
        }
        // لو اتمنح صلاحية الإدارة/ملفات الهيئة يبقى لازم يشوف ملفات الفريق كمان.
        if ($abilities['view_staff_files']) {
            $abilities['view_team_files'] = true;
        }
        return ['role' => (string) $member->role, 'member_id' => (int) $member->id, 'abilities' => $abilities];
    }

    public function can(Project $project, int $userId, string $ability): bool
    {
        return (bool) ($this->forUser($project, $userId)['abilities'][$ability] ?? false);
    }

    /** يشيل أي مفتاح مش في الـ whitelist ويحوّل القيم لـ bool. */
    public function sanitizeOverrides($input): array
    {
        $out = [];
        foreach ((array) $input as $key => $value) {
            if (in_array($key, self::GRANTABLE, true)) {
                $out[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            }
        }
        return $out;
    }

    /**
     * هل المستخدم (ممكن يكون مراجع جامعة/كلية/أدمن مش عضو فريق) يقدر يفتح ملفات المشروع المقيّدة؟
     * الأدمن دايمًا، الجامعة لو المشروع في جامعتها، الكلية لو صاحب المشروع طالب في كليتها.
     */
    public function isReviewer(Project $project, int $userId, string $role): bool
    {
        if ($role === 'admin') {
            return true;
        }
        if ($role === 'university') {
            $uni = DB::table('universities')->where('user_id', $userId)->value('id');
            $projectUni = $project->university_id ?: DB::table('students')->where('user_id', $project->owner_id)->value('university_id');
            return $uni && $projectUni && (int) $uni === (int) $projectUni;
        }
        if ($role === 'faculty') {
            $facultyId = DB::table('faculties')->where('user_id', $userId)->value('id');
            $ownerFaculty = DB::table('students')->where('user_id', $project->owner_id)->value('faculty_id');
            return $facultyId && $ownerFaculty && (int) $facultyId === (int) $ownerFaculty;
        }
        // الدكتور/المعيد المربوط بالمشروع من شاشة هيئة التدريس (نفس شروط AcademicStaffProjectService::linkMap):
        // اسمه مكتوب كمشرف على المشروع بنفس الجامعة. عضويته في الفريق بتتغطى في forUser().
        if ($role === 'academic_staff') {
            $staff = DB::table('academic_staff')->where('user_id', $userId)->where('status', 'active')->first(['university_id']);
            if (!$staff || !$project->supervisor_name) {
                return false;
            }
            $projectUni = $project->university_id ?: DB::table('students')->where('user_id', $project->owner_id)->value('university_id');
            if (!$projectUni || (int) $projectUni !== (int) $staff->university_id) {
                return false;
            }
            $fullName = (string) DB::table('users')->where('id', $userId)->value('full_name');
            return \App\Support\PersonName::matches((string) $project->supervisor_name, $fullName);
        }
        return false;
    }

    /**
     * فحص مستوى الوصول للملف (بدون الباسورد). المالك ورافع الملف دايمًا يقدروا.
     * @param string $role دور حساب المستخدم على المنصة (uip_role)
     */
    public function canAccessFile(Project $project, ProjectFile $file, int $userId, string $role): bool
    {
        if ((int) $project->owner_id === $userId || (int) $file->uploaded_by === $userId) {
            return true;
        }
        if ($this->isReviewer($project, $userId, $role)) {
            return true;
        }
        $abilities = $this->forUser($project, $userId)['abilities'];
        if (!$abilities['view']) {
            return false;
        }
        return match ((string) ($file->access_level ?: 'everyone')) {
            'staff' => $abilities['view_staff_files'],
            'team'  => $abilities['view_team_files'],
            default => true,
        };
    }

    /** هل المستخدم يقدر يغيّر مستوى/باسورد ملف: المالك، رافع الملف، أو مشرف رسمي. */
    public function canManageFile(Project $project, ProjectFile $file, int $userId): bool
    {
        if ((int) $project->owner_id === $userId || (int) $file->uploaded_by === $userId) {
            return true;
        }
        $f = $this->forUser($project, $userId);
        return in_array($f['role'], self::OFFICIAL_ROLES, true);
    }
    /**
     * تعديل مسؤوليات (duties) وصلاحيات عضو. المالك أو صاحب صلاحية manage_permissions (مشرف/دكتور).
     * مالك المشروع نفسه مبيتعدلش. $permissions=null يعني سيبها.
     */
    public function updateMember(Project $project, int $actorId, int $memberId, ?string $duties, ?array $permissions): \App\Models\ProjectTeamMember
    {
        if (!$this->can($project, $actorId, 'manage_permissions')) {
            throw new \RuntimeException('Only the owner or the supervisor can change member duties and permissions.', 403);
        }
        $member = $this->team->findForProject($memberId, $project->id);
        if (!$member || $member->status === 'removed') {
            throw new \RuntimeException('Team member not found.', 404);
        }
        if ($member->user_id !== null && (int) $member->user_id === (int) $project->owner_id) {
            throw new \RuntimeException('The project owner always has full access.', 422);
        }
        $update = [];
        if ($duties !== null) {
            $update['duties'] = mb_substr(trim($duties), 0, 2000) ?: null;
        }
        if ($permissions !== null) {
            $clean = $this->sanitizeOverrides($permissions);
            // الدكتور/المعيد مبيتمنحش تعديل/إدارة فريق من هنا — دوره إشرافي.
            if (in_array($member->role, self::STAFF_ROLES, true)) {
                unset($clean['edit_details'], $clean['manage_team'], $clean['delete_any_file']);
            }
            $update['permissions'] = $clean ?: null;
        }
        if ($update) {
            \Illuminate\Support\Facades\DB::table('project_team_members')->where('id', $member->id)->update(
                array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $update)
            );
        }
        return $this->team->findForProject($memberId, $project->id);
    }
}
