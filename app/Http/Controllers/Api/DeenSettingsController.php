<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Deen\DeenSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * قسم الدين — بند 3: التحكم في الأقسام والإعدادات من الصفحة. /api/v1/deen/admin/settings
 *
 * القراءة: deen.manage أو deen.review (نفس مجموعة admin).
 * التعديل (الصلاحية محدّدة على الـ routes):
 *   PUT settings/general ← deen.manage (تشغيل/إيقاف الأقسام + الموديل الافتراضي للتسميع)
 *   PUT settings/review  ← deen.review (اشتراط الاعتماد + مراجعة الحلقات + اعتماد المعلّمين)
 * القيمة null لمفتاح = رجوع لقيمة .env.
 */
class DeenSettingsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return $this->apiSuccess(DeenSettings::describe())->header('Cache-Control', 'no-store');
    }

    public function updateGeneral(Request $request): JsonResponse
    {
        return $this->save($request, DeenSettings::GROUP_GENERAL);
    }

    public function updateReview(Request $request): JsonResponse
    {
        return $this->save($request, DeenSettings::GROUP_REVIEW);
    }

    private function save(Request $request, string $group): JsonResponse
    {
        if (!DeenSettings::tableReady()) {
            return $this->apiError('Settings table is missing. Run php artisan migrate.', ['code' => 'deen_settings_not_ready'], 503);
        }

        $input = $request->input('settings');
        if (!is_array($input) || $input === [] || array_is_list($input)) {
            return $this->apiError('Invalid settings.', ['settings' => ['must be an object of key => value']], 422);
        }

        try {
            $data = DeenSettings::update(
                $group,
                $input,
                (int) $request->attributes->get('uip_user_id') ?: null,
                $request->ip()
            );
        } catch (\InvalidArgumentException $e) {
            $errors = json_decode($e->getMessage(), true);

            return $this->apiError('Invalid settings.', is_array($errors) ? $errors : ['settings' => ['invalid']], 422);
        }

        return $this->apiSuccess($data, 'OK')->header('Cache-Control', 'no-store');
    }
}
