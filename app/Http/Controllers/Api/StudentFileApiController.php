<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\FacultyRepository;
use App\Repositories\UniversityRepository;
use App\Services\FeeService;
use App\Services\StudentFileService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * /api/v1/students/{id}/... — «ملف الطالب» للجامعة والكلية:
 *  GET  /{id}/file                       كل بيانات الطالب (هوية، شخصي/قانوني، أكاديمي، مواد، مصاريف، خصومات)
 *  PUT  /{id}/personal                   حفظ البيانات الشخصية والقانونية (الرقم القومي بيحدّد الميلاد/النوع/المحافظة)
 *  GET  /{id}/discounts                  خصومات الطالب + المتاح يتمنحله
 *  POST /{id}/discounts                  منح خصم (موجود أو جديد مخصّص) مباشرة من لوحة الطلبة
 *  DELETE /{id}/discounts/{did}          سحب خصم
 */
class StudentFileApiController extends Controller
{
    public function __construct(
        private StudentFileService $files,
        private FeeService $fees,
        private UniversityRepository $universities,
        private FacultyRepository $faculties
    ) {
    }

    private function scope(Request $request): ?array
    {
        $role = $request->attributes->get('uip_role');
        $userId = (int) $request->attributes->get('uip_user_id');
        if ($role === 'university') {
            $user = User::find($userId);
            $u = $this->universities->getOrCreate($userId, (string) ($user->full_name ?? ''));
            return ['role' => 'university', 'userId' => $userId, 'universityId' => $u->id, 'facultyId' => null];
        }
        if ($role === 'faculty') {
            $f = $this->faculties->findByUserId($userId);
            return $f ? ['role' => 'faculty', 'userId' => $userId, 'universityId' => $f->university_id, 'facultyId' => (int) $f->id] : null;
        }
        return null;
    }

    private function locale(Request $r): string
    {
        return $r->input('locale') === 'en' ? 'en' : 'ar';
    }

    private function respond(array $res)
    {
        if ($res['success']) {
            $data = array_diff_key($res, array_flip(['success', 'message', 'code']));
            return $this->apiSuccess($data['data'] ?? ($data ?: null), $res['message'] ?? 'OK');
        }
        return $this->apiError($res['message'] ?? 'Error', null, $res['code'] ?? 422);
    }

    private function with(Request $request, callable $fn)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can open student files.', null, 403);
        }
        return $this->respond($fn($scope, $this->locale($request)));
    }

    public function show(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->files->show($s, (int) $id, $l));
    }

    public function savePersonal(Request $request, $id)
    {
        $v = Validator::make($request->all(), [
            'national_id' => 'nullable|string|max:30', 'father_national_id' => 'nullable|string|max:30', 'birth_date' => 'nullable|date_format:Y-m-d',
            'secondary_year' => 'nullable|integer', 'secondary_score' => 'nullable|numeric', 'secondary_percentage' => 'nullable|numeric',
            'phone' => 'nullable|string|max:30', 'notes' => 'nullable|string|max:3000',
        ]);
        if ($v->fails()) {
            return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
        }
        return $this->with($request, fn ($s, $l) => $this->files->savePersonal($s, (int) $id, $request->except(['locale']), $l));
    }

    public function discounts(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->studentDiscounts($s, (int) $id, $l));
    }

    public function grantDiscount(Request $request, $id)
    {
        $v = Validator::make($request->all(), [
            'discount_id' => 'nullable|integer', 'name' => 'nullable|string|max:160', 'type' => 'nullable|in:percent,fixed', 'value' => 'nullable|numeric',
            'applies_kind' => 'nullable|string|max:20', 'item_ids' => 'nullable|array|max:100', 'item_ids.*' => 'integer', 'note' => 'nullable|string|max:500',
        ]);
        if ($v->fails()) {
            return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
        }
        return $this->with($request, fn ($s, $l) => $this->fees->grantStudentDiscount($s, (int) $id, $request->only(['discount_id', 'name', 'type', 'value', 'applies_kind', 'item_ids', 'note']), $l));
    }

    public function revokeDiscount(Request $request, $id, $did)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->revokeStudentDiscount($s, (int) $id, (int) $did, $l));
    }
}
