<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * الحوكمة (المرحلة D — البند 10): سياسات الجامعة على موظفيها.
 *  - 2FA إجباري: لموظفي الأمن، ولأي وظيفة مالية (require_2fa أو فيها fees.manage / idcards.fees)، حسب إعدادات الجامعة.
 *  - عمر الباسورد: بعد N يوم الموظف لازم يغيّره (نفس شاشة تغيير الباسورد المؤقت).
 *  - فصل المهام: الموظف اللي أنشأ كارت (له رسوم) مايقدرش يأكد دفعه، والعكس. بيتطبق على الموظف المفوَّض (اللي بيشتغل بالنيابة)
 *    لأن حساب الجامعة نفسه شخص واحد ومينفعش يتفصل.
 * الإعدادات: صف لكل جامعة، وصف university_id = null هو الافتراضي (الأدمن).
 */
class StaffGovernanceService
{
    public const DEFAULTS = ['password_max_age_days' => 0, 'separation_of_duties' => true, 'mfa_finance' => true, 'mfa_security' => true];
    private const CONFLICTS = ['card_issue' => 'payment_confirm', 'payment_confirm' => 'card_issue'];
    private const FINANCE_PERMS = ['fees.manage', 'idcards.fees'];

    public function __construct(private AuditLogService $audit)
    {
    }

    public static function tablesReady(): bool
    {
        static $ready = null;
        return $ready ??= Schema::hasTable('staff_governance_settings') && Schema::hasTable('staff_duty_events');
    }

    // ------------------------------------------------------------------ الإعدادات

    /** الإعدادات السارية لجامعة (صفها، وإلا الافتراضي، وإلا القيم الثابتة). */
    public static function settingsFor(?int $universityId): array
    {
        if (!self::tablesReady()) {
            return self::DEFAULTS;
        }
        $ver = (int) Cache::get('sgs:ver', 1);
        return Cache::remember("sgs:{$ver}:" . (int) $universityId, 30, function () use ($universityId) {
            $row = null;
            if ($universityId) {
                $row = DB::table('staff_governance_settings')->where('university_id', $universityId)->first();
            }
            $row ??= DB::table('staff_governance_settings')->whereNull('university_id')->first();
            return $row ? [
                'password_max_age_days' => (int) $row->password_max_age_days,
                'separation_of_duties' => (bool) $row->separation_of_duties,
                'mfa_finance' => (bool) $row->mfa_finance,
                'mfa_security' => (bool) $row->mfa_security,
            ] : self::DEFAULTS;
        });
    }

    /** مين يقدر يعدّل: أدمن (أي جامعة أو الافتراضي) / جامعة (جامعتها). @return int|null|false  university_id للتعديل، false = ممنوع */
    private function target(array $actor, ?int $universityId)
    {
        if ($actor['kind'] === 'admin') {
            return $universityId ?: null;
        }
        if ($actor['kind'] === 'university' && $actor['universityId']) {
            return (int) $actor['universityId'];
        }
        return false;
    }

    public function getSettings(array $actor, ?int $universityId, string $locale = 'ar'): array
    {
        $t = $this->target($actor, $universityId);
        if ($t === false) {
            return $this->fail($locale === 'ar' ? 'هذه الإعدادات للجامعة والمسؤول فقط.' : 'These settings are for the university and admin only.', 403);
        }
        return ['success' => true, 'data' => ['university_id' => $t, 'settings' => self::settingsFor($t), 'defaults' => self::DEFAULTS]];
    }

    public function saveSettings(array $actor, ?int $universityId, array $in, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        $t = $this->target($actor, $universityId);
        if ($t === false) {
            return $this->fail($ar ? 'هذه الإعدادات للجامعة والمسؤول فقط.' : 'These settings are for the university and admin only.', 403);
        }
        if ($t && !DB::table('universities')->where('id', $t)->exists()) {
            return $this->fail($ar ? 'الجامعة غير موجودة.' : 'University not found.', 404);
        }
        $cur = self::settingsFor($t);
        $days = array_key_exists('password_max_age_days', $in) ? (int) $in['password_max_age_days'] : $cur['password_max_age_days'];
        if ($days < 0 || $days > 365) {
            return $this->fail($ar ? 'عمر الباسورد من 0 (بدون انتهاء) لـ 365 يوم.' : 'Password age must be 0 (never) to 365 days.', 422);
        }
        $new = [
            'password_max_age_days' => $days,
            'separation_of_duties' => array_key_exists('separation_of_duties', $in) ? (bool) $in['separation_of_duties'] : $cur['separation_of_duties'],
            'mfa_finance' => array_key_exists('mfa_finance', $in) ? (bool) $in['mfa_finance'] : $cur['mfa_finance'],
            'mfa_security' => array_key_exists('mfa_security', $in) ? (bool) $in['mfa_security'] : $cur['mfa_security'],
        ];
        $q = DB::table('staff_governance_settings');
        $t ? $q->where('university_id', $t) : $q->whereNull('university_id');
        $vals = ['password_max_age_days' => $days, 'separation_of_duties' => (int) $new['separation_of_duties'], 'mfa_finance' => (int) $new['mfa_finance'],
            'mfa_security' => (int) $new['mfa_security'], 'updated_by' => $actor['userId']];
        if ($q->exists()) {
            $q->update($vals);
        } else {
            DB::table('staff_governance_settings')->insert($vals + ['university_id' => $t]);
        }
        Cache::forever('sgs:ver', (int) Cache::get('sgs:ver', 1) + 1);
        $this->audit->record($actor['userId'], 'staff.governance_settings', 'University', $t, $cur, $new, $ip);
        return ['success' => true, 'message' => $ar ? 'تم حفظ سياسات الحوكمة.' : 'Governance policy saved.', 'data' => ['university_id' => $t, 'settings' => $new]];
    }

    // ------------------------------------------------------------------ 2FA الإجباري

    /** هل الموظف ده لازم يفعّل 2FA؟ (MfaPolicyService::status بيسأل). كاش 60 ثانية. */
    public static function mfaRequired(int $userId): bool
    {
        if (!StaffAccountService::tablesReady() || !self::tablesReady()) {
            return false;
        }
        return Cache::remember("sgs:mfa:{$userId}:" . (int) Cache::get('sgs:ver', 1), 60, function () use ($userId) {
            $acc = DB::table('staff_accounts as sa')->leftJoin('staff_job_templates as t', 't.id', '=', 'sa.job_template_id')
                ->where('sa.user_id', $userId)->first(['sa.scope_type', 'sa.university_id', 'sa.job_template_id', 't.require_2fa']);
            if (!$acc) {
                return false;
            }
            $s = self::settingsFor($acc->university_id ? (int) $acc->university_id : null);
            if ($acc->scope_type === 'security' && $s['mfa_security']) {
                return true;
            }
            if (!$s['mfa_finance']) {
                return false;
            }
            if (!empty($acc->require_2fa)) {
                return true;
            }
            return $acc->job_template_id && DB::table('staff_job_template_permissions as tp')->join('permissions as p', 'p.id', '=', 'tp.permission_id')
                ->where('tp.template_id', $acc->job_template_id)->whereIn('p.slug', self::FINANCE_PERMS)->exists();
        });
    }

    // ------------------------------------------------------------------ عمر الباسورد

    /** @return int|null  عدد أيام عمر الباسورد لو عدّى الحد، وإلا null. */
    public static function passwordExpiredDays(int $userId, ?int $universityId): ?int
    {
        $max = self::settingsFor($universityId)['password_max_age_days'];
        if ($max < 1) {
            return null;
        }
        $changed = DB::table('users')->where('id', $userId)->value('password_changed_at');
        if (!$changed) {
            return null; // باسورد مؤقت لسه (must_change_password بيغطيه)
        }
        $age = (int) floor(now()->diffInDays(\Carbon\Carbon::parse($changed), true));
        return $age >= $max ? $age : null;
    }

    // ------------------------------------------------------------------ فصل المهام

    /** الشخص الفعلي: الموظف اللي شغّال بالنيابة عن حساب الجامعة، وإلا صاحب الحساب. */
    public static function realActor(array $scope): int
    {
        $uid = (int) ($scope['userId'] ?? 0);
        $real = (int) ($scope['actorUserId'] ?? 0);
        if (!$real) {
            try {
                $real = (int) request()->attributes->get('uip_actor_user_id', 0);
            } catch (\Throwable $e) {
                $real = 0;
            }
        }
        return $real ?: $uid;
    }

    /** بيسجّل إن الشخص الفعلي عمل المهمة دي على الموضوع ده (للفصل). بيفشل بهدوء. */
    public function recordDuty(array $scope, string $duty, string $subjectType, int $subjectId): void
    {
        if (!self::tablesReady() || !isset(self::CONFLICTS[$duty])) {
            return;
        }
        try {
            DB::table('staff_duty_events')->insert([
                'university_id' => $scope['universityId'] ?? null, 'duty' => $duty, 'subject_type' => $subjectType, 'subject_id' => $subjectId,
                'user_id' => self::realActor($scope),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * فيه تعارض مهام؟ true = الشخص ده عمل المهمة المقابلة على نفس الموضوع، وفصل المهام شغّال، وهو موظف مفوَّض.
     */
    public function conflicts(array $scope, string $duty, string $subjectType, int $subjectId): bool
    {
        if (!self::tablesReady() || !isset(self::CONFLICTS[$duty])) {
            return false;
        }
        $real = self::realActor($scope);
        if ($real === (int) ($scope['userId'] ?? 0)) {
            return false; // مش بالنيابة: حساب الجامعة/الكلية نفسه
        }
        if (!(self::settingsFor(isset($scope['universityId']) ? (int) $scope['universityId'] : null)['separation_of_duties'])) {
            return false;
        }
        return DB::table('staff_duty_events')->where('subject_type', $subjectType)->where('subject_id', $subjectId)
            ->where('duty', self::CONFLICTS[$duty])->where('user_id', $real)->exists();
    }

    private function fail(string $message, int $code = 400): array
    {
        return ['success' => false, 'message' => $message, 'code' => $code, 'errors' => null];
    }
}
