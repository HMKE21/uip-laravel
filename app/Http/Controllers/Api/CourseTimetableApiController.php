<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\AcademicStaffRepository;
use App\Repositories\FacultyRepository;
use App\Repositories\StudentRepository;
use App\Repositories\UniversityRepository;
use App\Services\CourseGroupService;
use App\Services\CourseTimetableService;
use App\Services\TimetableSettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * جدول المحاضرات — Study Time Table
 *
 *  GET    /courses/timetable                 — الجدول الأسبوعي حسب الدور، مفلتر بالدفعة والدكتور والقاعة
 *                                              (?faculty_id= &department_id= &academic_year= &semester= &group_id= &course_id=
 *                                               &staff_id= &room= &student_id= &day= &kind=) + options للفلاتر
 *  GET    /courses/{id}/sessions             — حصص مادة واحدة
 *  POST   /courses/{id}/sessions             — إضافة حصة  [مديرو المادة]
 *  PATCH  /courses/{id}/sessions/{sid}       — تعديل حصة  [مديرو المادة]
 *  DELETE /courses/{id}/sessions/{sid}       — حذف حصة    [مديرو المادة]
 *
 *  GET    /courses/timetable/coverage        — المواد اللي ناقصها جدول / مجموعات [مديرو المواد]
 *  GET|PUT /courses/timetable/settings       — نافذة الدراسة وأيام الدراسة [قراءة: الكل — كتابة: الجامعة والكلية]
 *  GET    /courses/{id}/groups               — مجموعات المادة وأعدادها وحصصها [مديرو المادة]
 *  POST   /courses/{id}/groups               — إضافة مجموعة
 *  PATCH  /courses/{id}/groups/{gid}         — تعديل (اسم / سعة)
 *  DELETE /courses/{id}/groups/{gid}         — حذف مجموعة فاضية
 *  GET    /courses/{id}/groups/roster        — طلاب المادة ومجموعاتهم
 *  POST   /courses/{id}/groups/assign        — نقل طلاب لمجموعة (group_id = null لإزالتهم)
 *  POST   /courses/{id}/groups/auto-distribute — توزيع الطلاب غير الموزّعين تلقائيًا
 *
 * الصلاحيات وتعارض القاعة/المدرّس كلها في CourseTimetableService.
 */
class CourseTimetableApiController extends Controller
{
    public function __construct(
        private CourseTimetableService $timetable,
        private CourseGroupService $groups,
        private TimetableSettingsService $settings,
        private UniversityRepository $universities,
        private FacultyRepository $faculties,
        private AcademicStaffRepository $staff,
        private StudentRepository $students
    ) {
    }

    /** نفس CourseApiController::scope() بالظبط. */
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
        return $this->apiError($res['message'] ?? 'Error', isset($res['errors']) ? (array) $res['errors'] : null, $res['code'] ?? 422);
    }

    private function denied()
    {
        return $this->apiError('Your account is not linked to a university.', null, 403);
    }

    private function rules(bool $partial): array
    {
        $req = $partial ? 'sometimes|required' : 'required';
        $reqArr = $partial ? ['sometimes', 'required'] : ['required'];
        $time = ['regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'];
        return [
            'kind'              => ($partial ? 'sometimes|' : 'nullable|') . 'in:' . implode(',', CourseTimetableService::KINDS),
            'day_of_week'       => $req . '|integer|between:1,7',
            'start_time'        => array_merge($reqArr, $time),
            'end_time'          => array_merge($reqArr, $time),
            'room'              => 'nullable|string|max:120',
            'group_label'       => 'nullable|string|max:60',
            'group_id'          => 'nullable|integer|min:1',
            'academic_staff_id' => 'nullable|integer|min:1',
            'starts_on'         => 'nullable|date_format:Y-m-d',
            'ends_on'           => 'nullable|date_format:Y-m-d',
            'notes'             => 'nullable|string|max:500',
            'allow_cohort_overlap' => 'nullable|boolean',
        ];
    }

    private const FIELDS = ['kind', 'day_of_week', 'start_time', 'end_time', 'room', 'group_label', 'group_id', 'academic_staff_id', 'starts_on', 'ends_on', 'notes'];

    public function index(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $filters = $request->only(['course_id', 'day', 'kind', 'group_id', 'faculty_id', 'department_id', 'academic_year', 'semester', 'staff_id', 'room', 'student_id']);
        return $this->respond($this->timetable->timetable($scope, $filters, $this->locale($request)));
    }

    public function forCourse(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->timetable->listForCourse($scope, $id, $this->locale($request))) : $this->denied();
    }

    public function store(Request $request, $id)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), $this->rules(false));
        if ($v->fails()) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        $data = $request->only(self::FIELDS) + ['kind' => 'lecture'];
        return $this->respond($this->timetable->create($scope, $id, $data, $this->locale($request), ['allow_cohort_overlap' => $request->boolean('allow_cohort_overlap')]), 201);
    }

    public function update(Request $request, $id, $sid)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), $this->rules(true));
        if ($v->fails()) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->respond($this->timetable->update($scope, $id, $sid, $request->only(self::FIELDS), $this->locale($request), ['allow_cohort_overlap' => $request->boolean('allow_cohort_overlap')]));
    }

    public function destroy(Request $request, $id, $sid)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->timetable->delete($scope, $id, $sid, $this->locale($request))) : $this->denied();
    }

    // ------------------------------------------------------------------ coverage + settings

    public function coverage(Request $request)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->timetable->coverage($scope, $this->locale($request))) : $this->denied();
    }

    public function settingsShow(Request $request)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->settings->show($scope, $this->locale($request))) : $this->denied();
    }

    public function settingsSave(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $time = ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'];
        $v = Validator::make($request->all(), [
            'day_start'    => $time,
            'day_end'      => $time,
            'study_days'   => 'nullable|array|max:7',
            'study_days.*' => 'integer|between:1,7',
            'min_minutes'  => 'nullable|integer|min:15|max:600',
            'max_minutes'  => 'nullable|integer|min:15|max:600',
        ]);
        if ($v->fails()) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->respond($this->settings->save($scope, $request->only(['day_start', 'day_end', 'study_days', 'min_minutes', 'max_minutes']), $this->locale($request)));
    }

    // ------------------------------------------------------------------ groups

    public function groupsIndex(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->groups->list($scope, $id, $this->locale($request))) : $this->denied();
    }

    public function groupsRoster(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->groups->roster($scope, $id, $this->locale($request))) : $this->denied();
    }

    public function groupsStore(Request $request, $id)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), ['name' => 'required|string|max:60', 'capacity' => 'nullable|integer|min:1|max:5000']);
        if ($v->fails()) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->respond($this->groups->create($scope, $id, $request->only(['name', 'capacity']), $this->locale($request)), 201);
    }

    public function groupsUpdate(Request $request, $id, $gid)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), ['name' => 'sometimes|required|string|max:60', 'capacity' => 'nullable|integer|min:1|max:5000']);
        if ($v->fails()) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->respond($this->groups->update($scope, $id, $gid, $request->only(['name', 'capacity']), $this->locale($request)));
    }

    public function groupsDestroy(Request $request, $id, $gid)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->groups->delete($scope, $id, $gid, $this->locale($request))) : $this->denied();
    }

    public function groupsAssign(Request $request, $id)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $v = Validator::make($request->all(), ['group_id' => 'nullable|integer|min:1', 'student_ids' => 'required|array|min:1|max:1000', 'student_ids.*' => 'integer|min:1']);
        if ($v->fails()) {
            return $this->apiError('Validation failed.', $v->errors()->toArray(), 422);
        }
        return $this->respond($this->groups->assign($scope, $id, $request->input('group_id'), (array) $request->input('student_ids', []), $this->locale($request)));
    }

    public function groupsAutoDistribute(Request $request, $id)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($this->groups->autoDistribute($scope, $id, $this->locale($request))) : $this->denied();
    }
}
