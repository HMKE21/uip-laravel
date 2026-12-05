<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\AcademicStaffRepository;
use App\Repositories\FacultyRepository;
use App\Repositories\StudentRepository;
use App\Repositories\UniversityRepository;
use App\Services\AdvisingService;
use App\Services\ScheduleRegistrationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * تسجيل الجدول بالجروبات + الإرشاد الأكاديمي (كله تحت /api/v1/registration).
 *
 *  الطالب:
 *   GET  schedule/builder                    — المواد المتاحة بجروباتها وسعتها وتعارضاتها + حالة جدولي + المرشد
 *   POST schedule/submit                     — إرسال الجدول للمراجعة  { items:[{course_id,group_id}], note }
 *   POST schedule/{id}/cancel                — إلغاء طلب معلّق
 *   GET  schedule/official                   — الجدول الرسمي (الطالب: جدوله — الإدارة/المرشد: ?student_id=)
 *  المراجعة (الجامعة / الكلية / المرشد / دكاترة المواد):
 *   GET  schedule/review                     — الطلبات (?status=pending|approved|rejected|all &q= &term= &advising_group_id= &page=)
 *   GET  schedule/review/{id}                — تفاصيل + حصص + مشاكل
 *   GET  schedule/review/{id}/catalog        — مواد وجروبات لتعديل الجدول
 *   POST schedule/review/{id}/approve|reject — قرار
 *   PUT  schedule/review/{id}/items          — تعديل الجدول (تعارض/سعة بتتفحص)
 *  الإرشاد:
 *   GET|POST advising · PUT|DELETE advising/{id} · GET|POST advising/{id}/students · DELETE advising/{id}/students/{sid} · GET advising/candidates
 */
class ScheduleRegistrationApiController extends Controller
{
    public function __construct(
        private ScheduleRegistrationService $schedule,
        private AdvisingService $advising,
        private UniversityRepository $universities,
        private FacultyRepository $faculties,
        private AcademicStaffRepository $staff,
        private StudentRepository $students
    ) {
    }

    /** نفس CourseApiController::scope(). */
    private function scope(Request $request): ?array
    {
        $role = $request->attributes->get('uip_role');
        $userId = (int) $request->attributes->get('uip_user_id');
        $base = ['role' => $role, 'userId' => $userId, 'facultyId' => null, 'staffId' => null, 'studentId' => null];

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
            return $this->apiSuccess($res['data'] ?? null, $res['message'] ?? 'OK', $okStatus);
        }
        return $this->apiError($res['message'] ?? 'Error', $res['data'] ?? null, $res['code'] ?? 422);
    }

    private function denied()
    {
        return $this->apiError('Your account is not linked to a university.', null, 403);
    }

    private function itemsRules(): array
    {
        return [
            'items'              => 'required|array|min:1|max:30',
            'items.*.course_id'  => 'required|integer|min:1',
            'items.*.group_id'   => 'nullable|integer|min:1',
            'note'               => 'nullable|string|max:1000',
        ];
    }

    // ------------------------------------------------------------------ student

    public function builder(Request $request)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->schedule->builder($scope, $this->locale($request))) : $this->denied();
    }

    public function submit(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), $this->itemsRules());
        if ($v->fails()) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->respond($this->schedule->submit($scope, (array) $request->input('items'), $request->input('note'), $this->locale($request)), 201);
    }

    public function cancel(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->schedule->cancel($scope, $id, $this->locale($request))) : $this->denied();
    }

    public function official(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $sid = $request->filled('student_id') ? (int) $request->input('student_id') : null;
        return $this->respond($this->schedule->official($scope, $sid, $this->locale($request)));
    }

    // ------------------------------------------------------------------ review

    public function reviewIndex(Request $request)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->schedule->reviewList($scope, $request->only(['status', 'q', 'term', 'advising_group_id', 'page']), $this->locale($request))) : $this->denied();
    }

    public function reviewShow(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->schedule->reviewShow($scope, $id, $this->locale($request))) : $this->denied();
    }

    public function reviewCatalog(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->schedule->editorCatalog($scope, $id, $this->locale($request))) : $this->denied();
    }

    public function approve(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->schedule->approve($scope, $id, $request->input('note'), $this->locale($request))) : $this->denied();
    }

    public function reject(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->schedule->reject($scope, $id, $request->input('note'), $this->locale($request))) : $this->denied();
    }

    public function editItems(Request $request, $id)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), $this->itemsRules());
        if ($v->fails()) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->respond($this->schedule->editItems($scope, $id, (array) $request->input('items'), $request->input('note'), $this->locale($request)));
    }

    // ------------------------------------------------------------------ advising

    public function advisingIndex(Request $request)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->advising->list($scope, $this->locale($request))) : $this->denied();
    }

    public function advisingSave(Request $request, $id = null)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), ['name' => 'required|string|max:120', 'advisor_staff_id' => 'nullable|integer|min:1', 'faculty_id' => 'nullable|integer|min:1']);
        if ($v->fails()) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->respond($this->advising->save($scope, $id ? (int) $id : null, $request->only(['name', 'advisor_staff_id', 'faculty_id']), $this->locale($request)), $id ? 200 : 201);
    }

    public function advisingDelete(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->advising->delete($scope, $id, $this->locale($request))) : $this->denied();
    }

    public function advisingMembers(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->advising->members($scope, $id, $this->locale($request))) : $this->denied();
    }

    public function advisingAdd(Request $request, $id)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), ['student_ids' => 'required|array|min:1|max:1000', 'student_ids.*' => 'integer|min:1']);
        if ($v->fails()) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->respond($this->advising->addStudents($scope, $id, (array) $request->input('student_ids'), $this->locale($request)));
    }

    public function advisingRemove(Request $request, $id, $sid)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->advising->removeStudent($scope, $id, $sid, $this->locale($request))) : $this->denied();
    }

    public function advisingCandidates(Request $request)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->advising->candidates($scope, (string) $request->input('q', ''), $this->locale($request))) : $this->denied();
    }
}
