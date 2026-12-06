<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\MessagingService;
use App\Services\StaffProfileService;
use Illuminate\Http\Request;

/**
 * بروفايل الموظف نفسه.
 *   GET    /staff/me/profile        بياناتي الكاملة (الحقول اللي الجهة حددتها للقراءة بس + الحقول الشخصية)
 *   PUT    /staff/me/profile        { bio?, office?, office_hours?, phone? }
 *   POST   /staff/me/avatar         avatar (ملف صورة)
 *   DELETE /staff/me/avatar
 */
class StaffProfileApiController extends Controller
{
    public function __construct(private StaffProfileService $profiles, private MessagingService $messaging)
    {
    }

    private function locale(Request $r): string
    {
        return $r->header('X-Locale', $r->input('locale', 'ar')) === 'en' ? 'en' : 'ar';
    }

    private function uid(Request $r): int
    {
        return (int) $r->attributes->get('uip_user_id');
    }

    public function show(Request $request)
    {
        $p = $this->profiles->show($this->uid($request), $this->locale($request));
        return $p ? $this->apiSuccess($p, 'Profile retrieved successfully.')->header('Cache-Control', 'no-store')
            : $this->apiError('This account is not a staff account.', ['code' => 'not_staff'], 404);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'bio' => 'nullable|string|max:' . StaffProfileService::BIO_MAX, 'office' => 'nullable|string|max:120',
            'office_hours' => 'nullable|string|max:160', 'phone' => 'nullable|string|max:30',
        ]);
        $res = $this->profiles->update($this->uid($request), $data, $this->locale($request), $request->ip());
        return $res['success'] ? $this->apiSuccess($res['data'] ?? null, $res['message'] ?? 'OK')
            : $this->apiError($res['message'] ?? 'Error', $res['errors'] ?? null, $res['code'] ?? 422);
    }

    public function uploadAvatar(Request $request)
    {
        $request->validate(['avatar' => 'required|file|image|max:5120']);
        try {
            $path = $this->messaging->setMyAvatar($this->uid($request), $request->file('avatar'));
        } catch (\Throwable $e) {
            report($e);
            return $this->apiError($this->locale($request) === 'ar' ? 'تعذّر رفع الصورة.' : 'Could not upload the photo.', null, 422);
        }
        return $this->apiSuccess(['avatar_path' => $path], $this->locale($request) === 'ar' ? 'تم تحديث صورتك.' : 'Photo updated.');
    }

    public function removeAvatar(Request $request)
    {
        try {
            $this->messaging->removeMyAvatar($this->uid($request));
        } catch (\Throwable $e) {
            report($e);
            return $this->apiError($this->locale($request) === 'ar' ? 'تعذّر حذف الصورة.' : 'Could not remove the photo.', null, 422);
        }
        return $this->apiSuccess(['avatar_path' => null], $this->locale($request) === 'ar' ? 'تم حذف صورتك.' : 'Photo removed.');
    }
}
