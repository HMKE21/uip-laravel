<?php

namespace App\Services;

use App\Repositories\SettingRepository;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * وضع الصيانة — إنفاذ كامل (مش بس منع اللوجين):
 *
 *  1) isOn()              : قراءة الإعداد بكاش قصير (5 ث) عشان الميدلوير يفحصه في كل ريكوست من غير استعلام كل مرة.
 *  2) blocksRole($role)   : الأدمن بس هو المستثنى (نفس منطق LoginController) عشان يقدر يدخل ويطفي الصيانة.
 *  3) response($locale)   : رد 503 موحّد (errors.code = maintenance_mode) الفرونت بيلقطه ويطلّع المستخدم لصفحة الدخول.
 *  4) endNonAdminSessions : لحظة التفعيل بيقفل كل جلسات + refresh tokens + access tokens القديمة لأي حساب مش أدمن،
 *                           فمفيش حد (حتى لو معاه ألف جلسة مفتوحة) يفضل شغال، ومفيش تجديد توكن بعد كده.
 */
class MaintenanceModeService
{
    public const CODE = 'maintenance_mode';

    public function __construct(private SettingRepository $settings)
    {
    }

    private static function cacheKey(): string
    {
        return 'maint:on:' . TenantContext::ns();
    }

    public function isOn(): bool
    {
        try {
            return (bool) Cache::remember(self::cacheKey(), 5, function () {
                return $this->settings->get('maintenance_mode', 'global', null, '0') === '1';
            });
        } catch (\Throwable) {
            // الكاش واقع: نقرأ من الداتابيز مباشرة بدل ما نفتح المنصة غلط.
            try {
                return $this->settings->get('maintenance_mode', 'global', null, '0') === '1';
            } catch (\Throwable) {
                return false;
            }
        }
    }

    public function forgetCache(): void
    {
        try {
            Cache::forget(self::cacheKey());
        } catch (\Throwable) {
            // مش مهم
        }
    }

    /** True لو الدور ده ممنوع وقت الصيانة (كل الأدوار ما عدا الأدمن). */
    public function blocksRole(?string $role): bool
    {
        return $this->isOn() && (string) $role !== 'admin';
    }

    public function message(string $locale): string
    {
        return $locale === 'ar' ? 'المنصة تحت الصيانة حالياً' : 'The platform is under maintenance';
    }

    public function response(string $locale = 'en'): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $this->message($locale),
            'data'    => ['maintenance_mode' => true],
            'errors'  => ['code' => self::CODE],
            'meta'    => (object) [],
        ], 503);
    }

    /**
     * بيقفل كل جلسات الحسابات غير الأدمن فورًا.
     * - أي حساب بيمسك دور admin (حتى الجوكر) بيتساب زي ما هو.
     * - user_sessions → is_active=0 ، refresh_tokens → revoked_at ، users.tokens_valid_after → دلوقتي
     *   (عشان أي access token قديم يبطل حتى لو من غير sid).
     *
     * @return array{users:int,sessions:int,refresh_tokens:int}
     */
    public function endNonAdminSessions(?int $by = null): array
    {
        $adminIds = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.slug', 'admin')
            ->pluck('user_roles.user_id')
            ->map(fn ($v) => (int) $v)
            ->all();

        $notAdmin = function ($q, string $col) use ($adminIds) {
            if ($adminIds) {
                $q->whereNotIn($col, $adminIds);
            }
            return $q;
        };

        $now = now();
        $sessions = 0;

        // 1) الجلسات النشطة — على دفعات عشان الكاش بتاع كل جلسة يتمسح.
        $notAdmin(DB::table('user_sessions')->where('is_active', 1), 'user_id')
            ->orderBy('id')
            ->select('id')
            ->chunkById(500, function ($rows) use (&$sessions, $now, $by) {
                $ids = $rows->pluck('id')->all();
                DB::table('user_sessions')->whereIn('id', $ids)->update([
                    'is_active'     => 0,
                    'revoked_by'    => $by,
                    'revoked_at'    => $now,
                    'revoke_reason' => 'maintenance',
                ]);
                foreach ($ids as $id) {
                    Cache::forget('sess:row:' . (int) $id);
                }
                $sessions += count($ids);
            });

        // 2) كل الـ refresh tokens اللي لسه شغالة (حتى اللي من غير صف في user_sessions).
        $refresh = (int) $notAdmin(DB::table('refresh_tokens')->whereNull('revoked_at'), 'user_id')
            ->update(['revoked_at' => $now]);

        // 3) أي access token اتصدر قبل الوقت ده يبطل.
        $users = 0;
        if (Schema::hasColumn('users', 'tokens_valid_after')) {
            $users = (int) $notAdmin(DB::table('users'), 'id')->update(['tokens_valid_after' => $now]);
        }

        return ['users' => $users, 'sessions' => $sessions, 'refresh_tokens' => $refresh];
    }
}
