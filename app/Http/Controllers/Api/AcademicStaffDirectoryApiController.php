<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Repositories\FacultyRepository;
use App\Repositories\UniversityRepository;
use App\Services\AcademicStaffDirectoryService;
use Illuminate\Http\Request;

/**
 * /api/v1/academic-staff/directory* — صفحة أعضاء هيئة التدريس الكاملة لحساب الجامعة (كل الجامعة) أو الكلية (كليتها بس).
 *
 *   GET    /academic-staff/directory                     قايمة بإحصائيات وفلاتر وصور
 *   GET    /academic-staff/directory/{id}                الملف الكامل (بيانات + مواد + مناصب + إحصائيات)
 *   PATCH  /academic-staff/directory/{id}/details        الاسم/الهاتف/رقم العضو/التخصص/المكتب/الساعات/نوع التعيين
 *   PUT    /academic-staff/directory/{id}/personal       البيانات الشخصية والوظيفية والعلمية (الرقم القومي، الميلاد، المؤهل، التعيين...)
 *   POST   /academic-staff/directory/{id}/avatar         صورة العضو (multipart: avatar)
 *   GET    /academic-staff/directory/{id}/course-candidates?search=
 *   POST   /academic-staff/directory/{id}/courses        {course_id}
 *   DELETE /academic-staff/directory/{id}/courses/{courseId}
 *
 * الجامعة/الكلية بتتحدد من uip_user_id دايمًا — أبدًا id من العميل (نفس AcademicStaffApiController::resolveScope()).
 */
class AcademicStaffDirectoryApiController extends Controller
{
    public function __construct(
        private AcademicStaffDirectoryService $directory,
        private UniversityRepository $universities,
        private FacultyRepository $faculties
    ) {
    }

    public function index(Request $request)
    {
        [$universityId, $facultyId, $error] = $this->scope($request);
        if ($error) {
            return $error;
        }

        $page = max(1, (int) $request->input('page', 1));
        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));

        $res = $this->directory->listing($universityId, $facultyId, [
            'search'        => trim((string) $request->input('search', (string) $request->input('q', ''))),
            'faculty_id'    => $request->input('faculty_id'),
            'department_id' => $request->input('department_id'),
            'rank_id'       => $request->input('rank_id'),
            'status'        => (string) $request->input('status', ''),
            'sort'          => (string) $request->input('sort', 'full_name'),
            'order'         => (string) $request->input('order', 'asc'),
        ], $page, $perPage);

        return $this->apiSuccess($res['rows'], 'Academic staff retrieved successfully.', 200, [
            'page'       => $page,
            'perPage'    => $perPage,
            'total'      => $res['total'],
            'totalPages' => (int) ceil($res['total'] / $perPage),
            'counts'     => $res['counts'],
        ]);
    }

    public function show(Request $request, $id)
    {
        [$universityId, $facultyId, $error] = $this->scope($request);
        if ($error) {
            return $error;
        }
        $profile = $this->directory->profile((int) $id, $universityId, $facultyId);

        return $profile
            ? $this->apiSuccess($profile, 'Academic staff profile retrieved successfully.')
            : $this->apiError('Staff member not found.', null, 404);
    }

    public function updateDetails(Request $request, $id)
    {
        [$universityId, $facultyId, $error] = $this->scope($request);
        if ($error) {
            return $error;
        }
        $keys = ['name_ar', 'name_en', 'phone', 'staff_number', 'specialization', 'office_location', 'office_hours', 'employment_type'];
        $data = [];
        foreach ($keys as $k) {
            if ($request->has($k)) {
                $data[$k] = $request->input($k);
            }
        }

        $r = $this->directory->updateDetails((int) $id, $universityId, $facultyId, (int) $request->attributes->get('uip_user_id'), $data, \App\Support\BilingualName::localeOf($request));

        return $r['success'] ? $this->apiSuccess(null, $r['message']) : $this->apiError($r['message'], null, 422);
    }

    public function savePersonal(Request $request, $id)
    {
        [$universityId, $facultyId, $error] = $this->scope($request);
        if ($error) {
            return $error;
        }
        $v = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'national_id' => 'nullable|string|max:30', 'birth_date' => 'nullable|date_format:Y-m-d',
            'hire_date' => 'nullable|date_format:Y-m-d', 'contract_end_date' => 'nullable|date_format:Y-m-d',
            'degree_year' => 'nullable|integer', 'notes' => 'nullable|string|max:3000', 'research_interests' => 'nullable|string|max:3000',
        ]);
        if ($v->fails()) {
            return $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422);
        }
        $locale = \App\Support\BilingualName::localeOf($request);
        $r = $this->directory->savePersonal((int) $id, $universityId, $facultyId, (int) $request->attributes->get('uip_user_id'), $request->except(['locale']), $locale);
        if (!$r['success']) {
            return $this->apiError($r['message'], null, $r['code'] ?? 422);
        }
        $profile = $this->directory->profile((int) $id, $universityId, $facultyId);

        return $this->apiSuccess($profile, $r['message']);
    }

    public function avatar(Request $request, $id)
    {
        [$universityId, $facultyId, $error] = $this->scope($request);
        if ($error) {
            return $error;
        }
        $r = $this->directory->storeAvatar((int) $id, $universityId, $facultyId, (int) $request->attributes->get('uip_user_id'), $request->file('avatar'));

        return $r['success'] ? $this->apiSuccess(['avatar_path' => $r['avatar_path']], $r['message']) : $this->apiError($r['message'], null, 422);
    }

    public function courseCandidates(Request $request, $id)
    {
        [$universityId, $facultyId, $error] = $this->scope($request);
        if ($error) {
            return $error;
        }
        $rows = $this->directory->courseCandidates((int) $id, $universityId, $facultyId, trim((string) $request->input('search', '')));

        return $rows === null ? $this->apiError('Staff member not found.', null, 404) : $this->apiSuccess($rows, 'Courses retrieved successfully.');
    }

    public function attachCourse(Request $request, $id)
    {
        [$universityId, $facultyId, $error] = $this->scope($request);
        if ($error) {
            return $error;
        }
        $r = $this->directory->attachCourse((int) $id, (int) $request->input('course_id'), $universityId, $facultyId, (int) $request->attributes->get('uip_user_id'));

        return $r['success'] ? $this->apiSuccess(['courses' => $this->directory->courses((int) $id)], $r['message'], 201) : $this->apiError($r['message'], null, 422);
    }

    public function detachCourse(Request $request, $id, $courseId)
    {
        [$universityId, $facultyId, $error] = $this->scope($request);
        if ($error) {
            return $error;
        }
        $r = $this->directory->detachCourse((int) $id, (int) $courseId, $universityId, $facultyId, (int) $request->attributes->get('uip_user_id'));

        return $r['success'] ? $this->apiSuccess(['courses' => $this->directory->courses((int) $id)], $r['message']) : $this->apiError($r['message'], null, 422);
    }

    /** @return array{0:?int,1:?int,2:mixed} [universityId, facultyId, earlyErrorResponse] */
    private function scope(Request $request): array
    {
        $role = $request->attributes->get('uip_role');
        $userId = (int) $request->attributes->get('uip_user_id');

        if ($role === 'university') {
            return [(int) $this->universities->getOrCreate($userId)->id, null, null];
        }
        if ($role === 'faculty') {
            $faculty = $this->faculties->findByUserId($userId);
            if (!$faculty) {
                return [null, null, $this->apiError('This login is not linked to a faculty.', null, 422)];
            }
            return [(int) $faculty->university_id, (int) $faculty->id, null];
        }

        return [null, null, $this->apiError('Only university or faculty accounts can manage academic staff.', null, 403)];
    }
}
