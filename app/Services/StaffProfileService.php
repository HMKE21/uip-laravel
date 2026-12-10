<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * بروفايل الموظف نفسه: بيانات الحساب اللي الجهة حددتها (للقراءة بس: الوظيفة، النطاق، رقم الموظف، مين أنشأه)
 * + حاجات الموظف يعدّلها بنفسه (نبذة، المكتب، مواعيد التواجد، التليفون، الصورة).
 * الاسم والإيميل والوظيفة والنطاق والصلاحيات بتتغيّر من الجهة المسؤولة بس.
 */
class StaffProfileService
{
    public const BIO_MAX = 500;

    public function __construct(private StaffAccountService $accounts, private AuditLogService $audit)
    {
    }

    public static function ready(): bool
    {
        static $ready = null;
        return $ready ??= Schema::hasTable('staff_profiles') && StaffAccountService::tablesReady();
    }

    public function show(int $userId, string $locale = 'ar'): ?array
    {
        $base = $this->accounts->profile($userId, $locale);
        if (!$base) {
            return null;
        }
        $user = DB::table('users')->where('id', $userId)->first(['phone', 'avatar_path', 'created_at']);
        $acc = DB::table('staff_accounts as sa')->leftJoin('users as cb', 'cb.id', '=', 'sa.created_by')
            ->where('sa.user_id', $userId)->first(['sa.employee_number', 'sa.created_at', 'cb.full_name as created_by_name']);
        $extra = self::ready() ? DB::table('staff_profiles')->where('user_id', $userId)->first() : null;
        $requests = Schema::hasTable('staff_access_requests')
            ? DB::table('staff_access_requests')->where('user_id', $userId)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->all()
            : [];

        return $base + [
            'phone' => $user->phone ?? null,
            'avatar_path' => $user->avatar_path ?? null,
            'employee_number' => $acc->employee_number ?? null,
            'member_since' => $acc->created_at ?? ($user->created_at ?? null),
            'created_by_name' => $acc->created_by_name ?? null,
            'bio' => $extra->bio ?? null,
            'office' => $extra->office ?? null,
            'office_hours' => $extra->office_hours ?? null,
            'access_requests' => [
                'pending' => (int) ($requests['pending'] ?? 0), 'approved' => (int) ($requests['approved'] ?? 0), 'rejected' => (int) ($requests['rejected'] ?? 0),
            ],
        ];
    }

    /** تعديل الحقول الشخصية بس. القيم الفاضية بتمسح الحقل. */
    public function update(int $userId, array $in, string $locale = 'ar', ?string $ip = null): array
    {
        $ar = $locale === 'ar';
        if (!self::ready()) {
            return $this->fail($ar ? 'الملف الشخصي غير جاهز بعد (شغّل php artisan migrate).' : 'Profile is not ready yet (run php artisan migrate).', 503);
        }
        if (!DB::table('staff_accounts')->where('user_id', $userId)->exists()) {
            return $this->fail($ar ? 'هذا الحساب ليس حساب موظف.' : 'This is not a staff account.', 404);
        }
        $clean = fn ($v, int $max) => ($v = trim((string) $v)) === '' ? null : mb_substr($v, 0, $max);
        $new = [];
        foreach (['bio' => self::BIO_MAX, 'office' => 120, 'office_hours' => 160] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $new[$k] = $clean($in[$k], $max);
            }
        }
        $phone = null;
        $hasPhone = array_key_exists('phone', $in);
        if ($hasPhone) {
            $phone = $clean($in['phone'], 30);
            if ($phone !== null && !preg_match('/^[0-9+\-\s()]{5,30}$/', $phone)) {
                return $this->fail($ar ? 'رقم التليفون غير صالح.' : 'Invalid phone number.', 422, ['phone' => 'invalid']);
            }
        }

        $old = DB::table('staff_profiles')->where('user_id', $userId)->first();
        if ($new) {
            DB::table('staff_profiles')->updateOrInsert(['user_id' => $userId], $new + ['updated_at' => now()]);
        }
        if ($hasPhone) {
            DB::table('users')->where('id', $userId)->update(['phone' => $phone]);
        }
        $this->audit->record($userId, 'staff.profile_updated', 'StaffProfile', $userId,
            $old ? ['bio' => $old->bio, 'office' => $old->office, 'office_hours' => $old->office_hours] : null, $new + ($hasPhone ? ['phone' => $phone] : []), $ip);
        return ['success' => true, 'message' => $ar ? 'تم حفظ بروفايلك.' : 'Profile saved.', 'data' => $this->show($userId, $locale)];
    }

    private function fail(string $message, int $code = 400, array $errors = []): array
    {
        return ['success' => false, 'message' => $message, 'code' => $code, 'errors' => $errors ?: null];
    }
}
