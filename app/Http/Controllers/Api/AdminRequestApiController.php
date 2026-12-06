<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\AcademicStaffRepository;
use App\Repositories\FacultyRepository;
use App\Repositories\StudentRepository;
use App\Repositories\UniversityRepository;
use App\Services\AdminRequestService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * /api/v1/admin-requests — الطلبات الإدارية (إثبات قيد / بيان درجات / إفادة / إفادة تجنيد / حسن سير وسلوك / إخلاء طرف).
 * الدورة: طلب ← مطالبة دفع (نظام المصاريف) ← مراجعة الكلية/الجامعة ← إصدار مستند PDF رسمي بـ QR للتحقق.
 * + /api/v1/public/admin-document[/{token}] — تحقق عام من أي مستند صادر (من غير تسجيل دخول).
 */
class AdminRequestApiController extends Controller
{
    public function __construct(
        private AdminRequestService $requests,
        private UniversityRepository $universities,
        private FacultyRepository $faculties,
        private AcademicStaffRepository $staff,
        private StudentRepository $students
    ) {
    }

    private function scope(Request $request): ?array
    {
        $role = $request->attributes->get('uip_role');
        $userId = (int) $request->attributes->get('uip_user_id');
        // actorUserId = الإنسان اللي بيتصرف فعلاً (الموظف لو شغال بالنيابة عن الجامعة/الكلية عن طريق uip.acting)، userId = صاحب النطاق.
        $base = ['role' => $role, 'userId' => $userId, 'actorUserId' => (int) ($request->attributes->get('uip_actor_user_id') ?: $userId), 'facultyId' => null, 'staffId' => null, 'studentId' => null];

        switch ($role) {
            case 'university':
                $user = User::find($userId);
                $u = $this->universities->getOrCreate($userId, (string) ($user->full_name ?? ''));
                return $base + ['universityId' => $u->id];
            case 'faculty':
                $f = $this->faculties->findByUserId($userId);
                return $f ? array_merge($base, ['universityId' => $f->university_id, 'facultyId' => (int) $f->id]) : null;
            case 'academic_staff':
                $a = $this->staff->findByUserId($userId);
                return $a ? array_merge($base, ['universityId' => $a->university_id, 'facultyId' => $a->faculty_id ? (int) $a->faculty_id : null, 'staffId' => (int) $a->id]) : null;
            case 'student':
                $s = $this->students->findByUserId($userId);
                return ($s && $s->university_id)
                    ? array_merge($base, ['universityId' => $s->university_id, 'facultyId' => $s->faculty_id ? (int) $s->faculty_id : null, 'studentId' => (int) $s->id])
                    : null;
        }
        return null;
    }

    private function locale(Request $r): string
    {
        return $r->input('locale') === 'en' ? 'en' : 'ar';
    }

    private function respond(array $res, int $okStatus = 200)
    {
        if ($res['success']) {
            $data = array_key_exists('data', $res) ? $res['data'] : null;
            return $this->apiSuccess($data, $res['message'] ?? 'OK', $okStatus, isset($res['meta']) ? (array) $res['meta'] : null);
        }
        return $this->apiError($res['message'] ?? 'Error', null, $res['code'] ?? 422);
    }

    private function denied()
    {
        return $this->apiError('Your account is not linked to a university.', null, 403);
    }

    public function index(Request $request)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->requests->list($scope, $request->only(['status', 'type', 'q', 'queue', 'id']), $this->locale($request))) : $this->denied();
    }

    public function catalog(Request $request)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->requests->catalog($scope, $this->locale($request))) : $this->denied();
    }

    public function saveType(Request $request, string $key)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), [
            'enabled' => 'sometimes|boolean',
            'price' => 'sometimes|numeric|min:0|max:100000',
            'approval' => 'sometimes|in:faculty,university,faculty_university',
            'validity_days' => 'sometimes|nullable|integer|min:1|max:3650',
            'processing_days' => 'sometimes|integer|min:1|max:60',
            'payment_days' => 'sometimes|integer|min:1|max:30',
            'max_copies' => 'sometimes|integer|min:1|max:10',
            'requires_purpose' => 'sometimes|boolean',
            'wet_stamp' => 'sometimes|boolean',
        ]);
        if ($v->fails()) {
            return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
        }
        return $this->respond($this->requests->saveType($scope, $key, $request->only(['enabled', 'price', 'approval', 'validity_days', 'processing_days', 'payment_days', 'max_copies', 'requires_purpose', 'wet_stamp']), $this->locale($request)));
    }

    public function stats(Request $request)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->requests->stats($scope, $this->locale($request))) : $this->denied();
    }

    public function store(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), [
            'type' => 'required|in:enrollment_certificate,transcript,statement,military_deferment,good_conduct,clearance',
            'purpose' => 'nullable|string|max:200',
            'message' => 'nullable|string|max:2000',
            'copies' => 'nullable|integer|min:1|max:10',
            'doc_lang' => 'nullable|in:ar,en,both',
        ]);
        if ($v->fails()) {
            return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
        }
        return $this->respond($this->requests->create(
            $scope, (string) $request->input('type'), $request->input('purpose'), $request->input('message'),
            (int) ($request->input('copies') ?: 1), $request->input('doc_lang'), $this->locale($request)
        ), 201);
    }

    public function cancel(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->requests->cancel($scope, $id, $this->locale($request))) : $this->denied();
    }

    public function approve(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->requests->approve($scope, $id, $request->input('note'), $this->locale($request))) : $this->denied();
    }

    public function reject(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->requests->reject($scope, $id, $request->input('note'), $this->locale($request))) : $this->denied();
    }

    public function revoke(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->requests->revoke($scope, $id, $request->input('reason'), $this->locale($request))) : $this->denied();
    }

    public function refund(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->requests->markRefunded($scope, $id, $request->input('note'), $this->locale($request))) : $this->denied();
    }

    public function document(Request $request, $id)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $res = $this->requests->document($scope, $id, $this->locale($request), $request->input('lang'));
        if (!$res['success']) {
            return $this->respond($res);
        }
        return \App\Support\SafeFile::download((string) $res['data']['path'], basename((string) $res['data']['filename']), ['Content-Type' => 'application/pdf'], true);
    }

    /** GET /api/v1/public/admin-document/{token} أو ?code=DOC-EC-2028-000012 (من غير تسجيل دخول). */
    public function verify(Request $request, ?string $token = null)
    {
        $res = $this->requests->publicVerify($token, $request->input('code'), $this->locale($request));
        return $this->respond($res);
    }
}
