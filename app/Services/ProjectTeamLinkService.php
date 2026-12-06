<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Facades\DB;

/**
 * يربط اختيارات فورم الإنشاء/التعديل (من بحث الأشخاص) بحسابات حقيقية كأعضاء فريق رسميين:
 *   supervisor_user_id : الدكتور المشرف (واحد بس) → دور supervisor، ويدخل مسار الموافقات + بيتحدّث supervisor_name باسمه.
 *   ta_user_id         : المعيد (واحد بس) → دور teaching_assistant.
 *   members[]          : {user_id, role?, duties?} زملاء طلبة / متعاونين / هيئة تدريس إضافية.
 * المفتاح الموجود بقيمة فاضية/0 معناه "شيل الاختيار الحالي". المفتاح الغايب معناه "متلمسوش".
 */
class ProjectTeamLinkService
{
    public function __construct(
        private StudentTeamService $team,
        private AuditLogService $auditLog
    ) {
    }

    /**
     * @return array{applied:int[],errors:array<int,array{user_id:int,message:string}>}
     */
    public function apply(Project $project, int $ownerId, array $picks, string $locale = 'ar'): array
    {
        $applied = [];
        $errors = [];
        $uni = $project->university_id ?: DB::table('students')->where('user_id', $ownerId)->value('university_id');

        foreach (['supervisor_user_id' => 'supervisor', 'ta_user_id' => 'teaching_assistant'] as $key => $role) {
            if (!array_key_exists($key, $picks)) {
                continue;
            }
            // تغيير المشرف/المعيد للمالك بس (عضو الفريق ممكن يعدّل البيانات لكن مش مسار الإشراف).
            if ((int) $project->owner_id !== $ownerId) {
                $errors[] = ['user_id' => (int) $picks[$key], 'message' => $locale === 'ar' ? 'تغيير المشرف أو المعيد لمالك المشروع فقط.' : 'Only the project owner can change the supervisor or TA.'];
                continue;
            }
            $uid = (int) $picks[$key];
            try {
                $uid > 0 ? $this->setSingleRole($project, $ownerId, $uid, $role, $uni, $locale) : $this->clearRole($project, $role);
                if ($uid > 0) {
                    $applied[] = $uid;
                }
            } catch (\RuntimeException $e) {
                $errors[] = ['user_id' => $uid, 'message' => $e->getMessage()];
            }
        }

        foreach ((array) ($picks['members'] ?? []) as $row) {
            $uid = (int) ($row['user_id'] ?? 0);
            if ($uid <= 0) {
                continue;
            }
            try {
                $member = $this->team->addUserMember((string) $project->uuid, $ownerId, $uid, (string) ($row['role'] ?? ''), $locale);
                $duties = trim((string) ($row['duties'] ?? ''));
                if ($duties !== '') {
                    DB::table('project_team_members')->where('id', $member->id)->update(['duties' => mb_substr($duties, 0, 2000)]);
                }
                $applied[] = $uid;
            } catch (\RuntimeException $e) {
                // "مضاف بالفعل" مش خطأ حقيقي لو نفس الشخص اتبعت تاني.
                $errors[] = ['user_id' => $uid, 'message' => $e->getMessage()];
            }
        }

        if ($applied || $errors) {
            $this->auditLog->record($ownerId, 'project.team_link', 'Project', $project->id, null, ['applied' => $applied, 'errors' => count($errors)]);
        }
        return ['applied' => $applied, 'errors' => $errors];
    }

    /** مشرف/معيد واحد بس: يشيل أي حد تاني بنفس الدور، وبعدين يضيف المختار أو يرقّي عضو موجود. */
    private function setSingleRole(Project $project, int $ownerId, int $targetUserId, string $role, $uni, string $locale): void
    {
        $staff = DB::table('academic_staff')->where('user_id', $targetUserId)->where('university_id', $uni)->where('status', 'active')->first();
        if (!$staff) {
            throw new \RuntimeException($locale === 'ar' ? 'لازم تختار عضو هيئة تدريس من جامعة المشروع.' : 'Pick an academic staff member from the project\'s university.');
        }
        $name = (string) DB::table('users')->where('id', $targetUserId)->value('full_name');

        DB::transaction(function () use ($project, $ownerId, $targetUserId, $role, $name) {
            DB::table('project_team_members')
                ->where('project_id', $project->id)->where('role', $role)->where('user_id', '!=', $targetUserId)
                ->whereNotNull('user_id')->delete();

            $existing = DB::table('project_team_members')->where('project_id', $project->id)->where('user_id', $targetUserId)->first();
            if ($existing) {
                DB::table('project_team_members')->where('id', $existing->id)->update(['role' => $role, 'status' => 'accepted', 'responded_at' => now()]);
            }
            if ($role === 'supervisor') {
                DB::table('projects')->where('id', $project->id)->update(['supervisor_name' => mb_substr($name, 0, 150)]);
            }
        });

        $exists = DB::table('project_team_members')->where('project_id', $project->id)->where('user_id', $targetUserId)->exists();
        if (!$exists) {
            $this->team->addUserMember((string) $project->uuid, $ownerId, $targetUserId, $role, $locale);
        }
    }

    private function clearRole(Project $project, string $role): void
    {
        $rows = DB::table('project_team_members')->where('project_id', $project->id)->where('role', $role)->whereNotNull('user_id')->get(['id', 'user_id']);
        if ($rows->isEmpty()) {
            return;
        }
        DB::table('project_team_members')->whereIn('id', $rows->pluck('id')->all())->delete();
        if ($role === 'supervisor') {
            DB::table('projects')->where('id', $project->id)->update(['supervisor_name' => null]);
        }
    }
}
