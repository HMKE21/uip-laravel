<?php
namespace App\Services;
use Illuminate\Http\Request;

/** العضو العام: ممنوع افتراضيًا من أي API، ما عدا الأقسام المسموحة في config/member.php. */
class MemberAccess
{
    public static function blocks(Request $request, string $role): bool
    {
        if ($role !== 'member') return false;
        // خدمات بالطلب: المكالمات لوحدها حتى لو الشات متوافق عليه.
        $uid = (int) $request->attributes->get('uip_user_id');
        $path = (string) preg_replace('#^api/(v1/)?#', '', $request->path());
        $service = match (true) {
            (bool) preg_match('#^messaging/calls(/|$)#', $path) => 'calls',
            (bool) preg_match('#^messaging/uploads(/|$)#', $path) => null,
            (bool) preg_match('#^messaging(/|$)#', $path) => 'chat',
            (bool) preg_match('#^meetings(/|$)#', $path) => 'meetings',
            (bool) preg_match('#^posts(/(?!media|follow)|$)#', $path) => 'posts',
            default => null,
        };
        if ($service) {
            return !\Illuminate\Support\Facades\DB::table('member_service_requests')
                ->where(['user_id' => $uid, 'service' => $service, 'status' => 'approved'])
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now())) // الاشتراك المنتهي مقفول فورًا حتى قبل ما الأمر الدوري يحدّث الحالة
                ->exists();
        }
        $allowed = implode('|', array_map(fn ($p) => preg_quote($p, '#'), config('member.free_sections', [])));
        return $allowed === '' || !preg_match("#^api/(v1/)?($allowed)(/|$)#", $request->path());
    }
}
