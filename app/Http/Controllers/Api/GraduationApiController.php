<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Repositories\FacultyRepository;
use App\Repositories\StudentRepository;
use App\Repositories\UniversityRepository;
use App\Services\AcademicProgressService;
use App\Services\GraduationCertificateService;
use App\Services\GraduationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * منقولة من app/Controllers/Api/GraduationApiController.php القديمة —
 * بند 14 (Graduation). سطح REST واحد /api/v1/graduation/* لأهلية/سجل/
 * transcript/شهادة التخرج (`graduation_records`، migration 109)، بيعيد
 * استخدام GraduationService بالظبط زي القديمة (Student/University/
 * Faculty GraduationController).
 *
 * RBAC، ثلاث أدوار، نفس نطاق القديمة بالظبط:
 *   - student: قراءة فقط، سجله هو بس (getOrCreate() من uip_user_id).
 *     مفيش approve/revoke/update.
 *   - university: قائمة مراجعة كاملة + approve/revoke/edit-certificate
 *     لأي طالب في جامعته هي (university_id من getOrCreate()، مش من
 *     العميل أبدًا).
 *   - faculty: نفس الأفعال، محكومة بكلية الحساب (FacultyRepository::
 *     findByUserId())، عبر StudentRepository::findOwned($id,
 *     $universityId, $facultyId) وargument $facultyId الاختياري بتاع
 *     GraduationService في كل ميثود — دفاع إضافي.
 */
class GraduationApiController extends Controller
{
    public function __construct(
        private StudentRepository $students,
        private UniversityRepository $universities,
        private FacultyRepository $faculties,
        private GraduationService $graduation,
        private AcademicProgressService $academic
    ) {
    }

    /**
     * GET /api/v1/graduation
     * student: أهليته هو (سجل واحد). university/faculty: قوائم
     * eligible/graduated/revoked/pending (+meta) لمراجعة القائمة.
     */
    public function index(Request $request)
    {
        if ($this->role($request) === 'student') {
            $student = $this->students->getOrCreate($this->userId($request));
            return $this->apiSuccess(
                $this->eligibilityForApi((int) $student->id),
                'Graduation eligibility retrieved successfully.'
            );
        }

        if ($scope = $this->universityOrFacultyScope($request)) {
            $lists = $this->graduation->listForUniversity($scope['university_id'], $scope['faculty_id']);
            $lists['eligible'] = array_map(
                fn (array $entry) => $this->serializeEligibility($entry),
                $lists['eligible']
            );
            $pendingTotal = (int) ($lists['pending_total'] ?? count($lists['pending'] ?? []));
            unset($lists['pending_total']);
            // كل صف بياخد `info` (كلية/قسم/معدل/سنة دراسية) بـ query واحد — الفرونت بيفلتر ويرتّب ويصدّر عليها.
            $lists = $this->attachStudentInfo($lists);
            $lists['meta'] = [
                'pending_total' => $pendingTotal,
                'pending_cap'   => GraduationService::PENDING_CAP,
                'generated_at'  => now()->toIso8601String(),
                'scope'         => $scope['faculty_id'] !== null ? 'faculty' : 'university',
            ];
            return $this->apiSuccess($lists, 'Graduation lists retrieved successfully.');
        }

        return $this->apiError('Only student, university, or faculty accounts can view graduation data.', null, 403);
    }

    /**
     * GET /api/v1/graduation/{studentId}
     * student: بس رقمه هو. university/faculty: أي طالب في نطاقهم.
     * بترجع الأهلية + transcript كامل (بروفايل + تقييمات نهائية + سجل
     * التخرج لو موجود).
     */
    public function show(Request $request, string $studentId)
    {
        $studentId = (int) $studentId;

        if ($this->role($request) === 'student') {
            $own = $this->students->getOrCreate($this->userId($request));
            if ((int) $own->id !== $studentId) {
                return $this->apiError('Graduation record not found.', null, 404);
            }
        } elseif ($scope = $this->universityOrFacultyScope($request)) {
            if (!$this->students->findOwned($studentId, $scope['university_id'], $scope['faculty_id'])) {
                return $this->apiError('Student not found within your scope.', null, 404);
            }
        } else {
            return $this->apiError('Only student, university, or faculty accounts can view graduation data.', null, 403);
        }

        return $this->apiSuccess([
            'eligibility' => $this->eligibilityForApi($studentId),
            'transcript'  => $this->transcriptForApi($studentId),
        ], 'Graduation record retrieved successfully.');
    }

    /** PATCH /api/v1/graduation/{studentId} — university/faculty بس (تعديل بيانات شهادة صادرة). */
    public function update(Request $request, string $studentId)
    {
        $scope = $this->universityOrFacultyScope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can edit a graduation certificate.', null, 403);
        }

        $studentId = (int) $studentId;
        $result = $this->graduation->editCertificate(
            $studentId,
            $scope['university_id'],
            $this->userId($request),
            [
                'graduation_date'    => (string) $request->input('graduation_date', ''),
                'final_gpa'          => $request->input('final_gpa', ''),
                'degree_title_ar'    => (string) $request->input('degree_title_ar', ''),
                'degree_title_en'    => (string) $request->input('degree_title_en', ''),
                'faculty_name_ar'    => (string) $request->input('faculty_name_ar', ''),
                'faculty_name_en'    => (string) $request->input('faculty_name_en', ''),
                'department_name_ar' => (string) $request->input('department_name_ar', ''),
                'department_name_en' => (string) $request->input('department_name_en', ''),
                'notes'              => (string) $request->input('notes', ''),
            ],
            'en',
            $scope['faculty_id']
        );

        if (!$result['success']) {
            return $this->apiError($result['message'], null, 422);
        }

        return $this->apiSuccess($this->transcriptForApi($studentId), $result['message']);
    }

    /** POST /api/v1/graduation/{studentId}/approve — university/faculty بس. */
    public function approve(Request $request, string $studentId)
    {
        $scope = $this->universityOrFacultyScope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can approve a graduation.', null, 403);
        }

        $studentId = (int) $studentId;
        $result = $this->graduation->approve(
            $studentId,
            $scope['university_id'],
            $this->userId($request),
            (string) $request->input('degree_title_ar', ''),
            (string) $request->input('degree_title_en', ''),
            (string) $request->input('notes', ''),
            'en',
            $scope['faculty_id'],
            (bool) $request->input('manual_override', false),
            (string) $request->input('override_reason', ''),
            [
                'graduation_date'    => (string) $request->input('graduation_date', ''),
                'final_gpa'          => $request->input('final_gpa', ''),
                'faculty_name_ar'    => (string) $request->input('faculty_name_ar', ''),
                'faculty_name_en'    => (string) $request->input('faculty_name_en', ''),
                'department_name_ar' => (string) $request->input('department_name_ar', ''),
                'department_name_en' => (string) $request->input('department_name_en', ''),
            ]
        );

        if (!$result['success']) {
            return $this->apiError($result['message'], null, 422);
        }

        return $this->apiSuccess($this->transcriptForApi($studentId), $result['message'], 201);
    }

    /**
     * POST /api/v1/graduation/bulk-approve — اعتماد مجموعة طلاب مؤهلين مرة واحدة (university/faculty).
     * body: student_ids[] (حد أقصى 200)، graduation_date (YYYY-MM-DD اختياري)، notes (اختياري).
     * كل طالب بيعدّي على نفس GraduationService::approve() (نفس شروط الأهلية والنطاق والإشعار والتدقيق)،
     * وفشل طالب مابيوقفش الباقي — بيرجع approved_ids + failed[{student_id,message}].
     */
    public function bulkApprove(Request $request)
    {
        $scope = $this->universityOrFacultyScope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can approve a graduation.', null, 403);
        }
        $ids = $this->bulkIds($request);
        if ($ids === null) {
            return $this->apiError('Select between 1 and 200 students.', ['student_ids' => ['Select between 1 and 200 students.']], 422);
        }

        $date = trim((string) $request->input('graduation_date', ''));
        $notes = trim((string) $request->input('notes', ''));
        $approved = [];
        $failed = [];
        foreach ($ids as $studentId) {
            $result = $this->graduation->approve(
                $studentId, $scope['university_id'], $this->userId($request),
                '', '', $notes, 'en', $scope['faculty_id'], false, '',
                ['graduation_date' => $date]
            );
            if ($result['success']) {
                $approved[] = $studentId;
            } else {
                $failed[] = ['student_id' => $studentId, 'message' => $result['message']];
            }
        }

        return $this->apiSuccess([
            'approved'     => count($approved),
            'approved_ids' => $approved,
            'failed'       => $failed,
        ], count($approved) . ' graduation(s) approved' . ($failed ? ', ' . count($failed) . ' failed' : '') . '.');
    }

    /** POST /api/v1/graduation/bulk-revoke — إلغاء تخرج مجموعة بسبب واحد (university/faculty). */
    public function bulkRevoke(Request $request)
    {
        $scope = $this->universityOrFacultyScope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can revoke a graduation.', null, 403);
        }
        $reason = trim((string) $request->input('reason', ''));
        if ($reason === '') {
            return $this->apiError('The reason field is required.', ['reason' => ['The reason field is required.']], 422);
        }
        $ids = $this->bulkIds($request);
        if ($ids === null) {
            return $this->apiError('Select between 1 and 200 students.', ['student_ids' => ['Select between 1 and 200 students.']], 422);
        }

        $revoked = [];
        $failed = [];
        foreach ($ids as $studentId) {
            $result = $this->graduation->revoke($studentId, $scope['university_id'], $this->userId($request), $reason, 'en', $scope['faculty_id']);
            if ($result['success']) {
                $revoked[] = $studentId;
            } else {
                $failed[] = ['student_id' => $studentId, 'message' => $result['message']];
            }
        }

        return $this->apiSuccess([
            'revoked'     => count($revoked),
            'revoked_ids' => $revoked,
            'failed'      => $failed,
        ], count($revoked) . ' graduation(s) revoked' . ($failed ? ', ' . count($failed) . ' failed' : '') . '.');
    }

    /** POST /api/v1/graduation/bulk-restore — سحب إلغاء مجموعة (بنفس الشهادات القديمة) — university/faculty. */
    public function bulkRestore(Request $request)
    {
        $scope = $this->universityOrFacultyScope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can restore a graduation.', null, 403);
        }
        $ids = $this->bulkIds($request);
        if ($ids === null) {
            return $this->apiError('Select between 1 and 200 students.', ['student_ids' => ['Select between 1 and 200 students.']], 422);
        }

        $restored = [];
        $failed = [];
        foreach ($ids as $studentId) {
            $result = $this->graduation->restore($studentId, $scope['university_id'], $this->userId($request), 'en', $scope['faculty_id']);
            if ($result['success']) {
                $restored[] = $studentId;
            } else {
                $failed[] = ['student_id' => $studentId, 'message' => $result['message']];
            }
        }

        return $this->apiSuccess([
            'restored'     => count($restored),
            'restored_ids' => $restored,
            'failed'       => $failed,
        ], count($restored) . ' graduation(s) restored' . ($failed ? ', ' . count($failed) . ' failed' : '') . '.');
    }

    /**
     * GET /api/v1/graduation/{studentId}/history — سجل نشاط التخرج لطالب (university/faculty، في نطاقهم بس).
     */
    public function history(Request $request, string $studentId)
    {
        $scope = $this->universityOrFacultyScope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can view graduation history.', null, 403);
        }

        $studentId = (int) $studentId;
        if (!$this->students->findOwned($studentId, $scope['university_id'], $scope['faculty_id'])) {
            return $this->apiError('Student not found within your scope.', null, 404);
        }

        return $this->apiSuccess($this->graduation->historyFor($studentId), 'Graduation history retrieved successfully.');
    }

    /** POST /api/v1/graduation/{studentId}/revoke — university/faculty بس. */
    public function revoke(Request $request, string $studentId)
    {
        $scope = $this->universityOrFacultyScope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can revoke a graduation.', null, 403);
        }

        $reason = trim((string) $request->input('reason', ''));
        if ($reason === '') {
            return $this->apiError('The reason field is required.', ['reason' => ['The reason field is required.']], 422);
        }

        $studentId = (int) $studentId;
        $result = $this->graduation->revoke(
            $studentId,
            $scope['university_id'],
            $this->userId($request),
            $reason,
            'en',
            $scope['faculty_id']
        );

        if (!$result['success']) {
            return $this->apiError($result['message'], null, 422);
        }

        return $this->apiSuccess($this->transcriptForApi($studentId), $result['message']);
    }

    /**
     * POST /api/v1/graduation/{studentId}/restore — university/faculty بس.
     * بيسحب الإلغاء ويرجّع الطالب متخرج بنفس الشهادة ونفس البيانات القديمة.
     */
    public function restore(Request $request, string $studentId)
    {
        $scope = $this->universityOrFacultyScope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can restore a graduation.', null, 403);
        }

        $studentId = (int) $studentId;
        $result = $this->graduation->restore(
            $studentId,
            $scope['university_id'],
            $this->userId($request),
            'en',
            $scope['faculty_id']
        );

        if (!$result['success']) {
            return $this->apiError($result['message'], null, 422);
        }

        return $this->apiSuccess($this->transcriptForApi($studentId), $result['message']);
    }

    /** GET /api/v1/graduation/{studentId}/certificate */
    public function certificate(Request $request, string $studentId)
    {
        $studentId = (int) $studentId;

        if ($this->role($request) === 'student') {
            $own = $this->students->getOrCreate($this->userId($request));
            if ((int) $own->id !== $studentId) {
                return $this->apiError('Certificate not found.', null, 404);
            }
        } elseif ($scope = $this->universityOrFacultyScope($request)) {
            if (!$this->students->findOwned($studentId, $scope['university_id'], $scope['faculty_id'])) {
                return $this->apiError('Student not found within your scope.', null, 404);
            }
        } else {
            return $this->apiError('Only student, university, or faculty accounts can view a certificate.', null, 403);
        }

        $data = $this->graduation->transcriptFor($studentId);
        if (!$data['graduation'] || $data['graduation']->status !== 'graduated') {
            return $this->apiError('No approved graduation certificate yet.', null, 404);
        }

        $university = $this->universities->find($data['graduation']->university_id);

        // الشهادة بتاخد كل بياناتها أوتوماتيك: الطالب (كود/رقم قومي/صورة)، شعار الجامعة والكلية،
        // توقيع وختم العميد، والقالب الجاهز لاسم الدرجة.
        return $this->apiSuccess(
            app(GraduationCertificateService::class)->payload($data['student'], $data['graduation'], $university),
            'Certificate retrieved successfully.'
        );
    }

    /**
     * POST /api/v1/graduation/{studentId}/certificate-preview — معاينة الشهادة قبل الاعتماد (university/faculty بس).
     * بتاخد نفس حقول نموذج الاعتماد وبترجع شكل الشهادة بالظبط من غير ما تحفظ أي حاجة أو تصدر رقم.
     */
    public function certificatePreview(Request $request, string $studentId)
    {
        $scope = $this->universityOrFacultyScope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can preview a certificate.', null, 403);
        }

        $studentId = (int) $studentId;
        if (!$this->students->findOwned($studentId, $scope['university_id'], $scope['faculty_id'])) {
            return $this->apiError('Student not found within your scope.', null, 404);
        }

        $data = $this->graduation->transcriptFor($studentId);
        if (empty($data['student'])) {
            return $this->apiError('Student not found within your scope.', null, 404);
        }

        $university = $this->universities->find($scope['university_id']);

        return $this->apiSuccess(
            app(GraduationCertificateService::class)->previewPayload(
                $data['student'],
                $request->only([
                    'graduation_date', 'final_gpa', 'degree_title_ar', 'degree_title_en',
                    'faculty_name_ar', 'faculty_name_en', 'department_name_ar', 'department_name_en',
                ]),
                $university
            ),
            'Certificate preview generated successfully.'
        );
    }

    // -- الدورة الأكاديمية (progress / requirements / status / sync) ----------------

    /** يتأكد إن الطالب في نطاق المستخدم (طالب = نفسه). @return int|\Illuminate\Http\JsonResponse رقم الطالب أو رد خطأ */
    private function authorizeStudent(Request $request, int $studentId)
    {
        if ($this->role($request) === 'student') {
            $own = $this->students->getOrCreate($this->userId($request));
            return (int) $own->id === $studentId ? $studentId : $this->apiError('Student not found.', null, 404);
        }
        if ($scope = $this->universityOrFacultyScope($request)) {
            return $this->students->findOwned($studentId, $scope['university_id'], $scope['faculty_id'])
                ? $studentId : $this->apiError('Student not found within your scope.', null, 404);
        }
        return $this->apiError('Only student, university, or faculty accounts can view graduation data.', null, 403);
    }

    /** GET /api/v1/graduation/progress — الطالب: تقدّمه هو. */
    public function myProgress(Request $request)
    {
        if ($this->role($request) !== 'student') {
            return $this->apiError('Students only.', null, 403);
        }
        $own = $this->students->getOrCreate($this->userId($request));
        return $this->progressResponse((int) $own->id, $request);
    }

    /** GET /api/v1/graduation/{studentId}/progress */
    public function progress(Request $request, string $studentId)
    {
        $id = $this->authorizeStudent($request, (int) $studentId);
        return is_int($id) ? $this->progressResponse($id, $request) : $id;
    }

    private function progressResponse(int $studentId, Request $request)
    {
        $l = $request->header('X-Locale') === 'en' ? 'en' : 'ar';
        $p = $this->academic->progress($studentId, $l);
        if (!$p) {
            return $this->apiError('Student not found.', null, 404);
        }
        $p['events'] = $this->academic->timeline($studentId);
        return $this->apiSuccess($p, 'Academic progress retrieved successfully.');
    }

    /** POST /api/v1/graduation/{studentId}/status — {status: active|suspended|withdrawn|dismissed, reason, terms?} */
    public function setStatus(Request $request, string $studentId)
    {
        if (!$this->universityOrFacultyScope($request)) {
            return $this->apiError('Only university or faculty accounts can change enrolment status.', null, 403);
        }
        $id = $this->authorizeStudent($request, (int) $studentId);
        if (!is_int($id)) {
            return $id;
        }
        $res = $this->academic->setStatus($id, (string) $request->input('status'), $request->input('reason'), $this->userId($request), (int) $request->input('terms', 1));
        if (!$res['success']) {
            return $this->apiError($res['message'], null, $res['code'] ?? 422);
        }
        $this->academic->sync($id);
        return $this->apiSuccess($res['data'], 'Enrolment status updated successfully.');
    }

    /** POST /api/v1/graduation/sync — يعيد حساب GPA/الساعات/الموقف لكل طلاب النطاق (لتحديث البيانات القديمة). */
    public function syncAll(Request $request)
    {
        $scope = $this->universityOrFacultyScope($request);
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can run a sync.', null, 403);
        }
        $q = DB::table('students')->where('university_id', $scope['university_id']);
        if ($scope['faculty_id'] !== null) {
            $q->where('faculty_id', $scope['faculty_id']);
        }
        $n = 0;
        $q->orderBy('id')->chunkById(200, function ($rows) use (&$n) {
            foreach ($rows as $r) {
                $this->academic->sync((int) $r->id);
                $n++;
            }
        });
        return $this->apiSuccess(['synced' => $n], 'Academic records synced successfully.');
    }

    /** مستوى (scope) مسموح للمستخدم يقراه/يعدّله؟ @return array{0:string,1:int}|null */
    private function requirementScope(Request $request, string $type, int $id): ?array
    {
        $role = $this->role($request);
        if ($role === 'admin') {
            return $type === 'global' ? ['global', 0] : null;
        }
        $scope = $this->universityOrFacultyScope($request);
        if (!$scope) {
            return null;
        }
        if ($type === 'university') {
            return $scope['faculty_id'] === null && $id === $scope['university_id'] ? ['university', $id] : null;
        }
        if ($type === 'faculty') {
            $f = DB::table('faculties')->where('id', $id)->first(['university_id']);
            if (!$f || (int) $f->university_id !== $scope['university_id']) {
                return null;
            }
            return $scope['faculty_id'] === null || $scope['faculty_id'] === $id ? ['faculty', $id] : null;
        }
        if ($type === 'department') {
            $d = DB::table('departments as d')->join('faculties as f', 'f.id', '=', 'd.faculty_id')->where('d.id', $id)->first(['f.id as fid', 'f.university_id']);
            if (!$d || (int) $d->university_id !== $scope['university_id']) {
                return null;
            }
            return $scope['faculty_id'] === null || $scope['faculty_id'] === (int) $d->fid ? ['department', $id] : null;
        }
        return null;
    }

    /** GET /api/v1/graduation/requirements/scopes — المستويات اللي المستخدم يقدر يضبط شروطها (جامعة/كليات/أقسام) + أسماؤها. */
    public function requirementScopes(Request $request)
    {
        $scope = $this->universityOrFacultyScope($request);
        if ($this->role($request) === 'admin') {
            return $this->apiSuccess(['global' => true, 'university' => null, 'faculties' => [], 'departments' => []], 'OK');
        }
        if (!$scope) {
            return $this->apiError('Only university or faculty accounts can view this.', null, 403);
        }
        $fq = DB::table('faculties')->where('university_id', $scope['university_id']);
        if ($scope['faculty_id'] !== null) {
            $fq->where('id', $scope['faculty_id']);
        }
        $faculties = $fq->orderBy('name_en')->get(['id', 'name_ar', 'name_en'])->map(fn ($f) => (array) $f)->all();
        $departments = DB::table('departments')->whereIn('faculty_id', array_column($faculties, 'id') ?: [0])
            ->orderBy('name_en')->get(['id', 'faculty_id', 'name_ar', 'name_en'])->map(fn ($d) => (array) $d)->all();
        $uni = $scope['faculty_id'] === null ? ['id' => $scope['university_id']] : null;

        return $this->apiSuccess(['global' => false, 'university' => $uni, 'faculties' => $faculties, 'departments' => $departments], 'OK');
    }

    /** GET /api/v1/graduation/requirements?scope_type=&scope_id= */
    public function requirements(Request $request)
    {
        $type = (string) $request->query('scope_type', $this->role($request) === 'faculty' ? 'faculty' : ($this->role($request) === 'admin' ? 'global' : 'university'));
        $id = (int) $request->query('scope_id', 0);
        if ($id === 0 && $type !== 'global') {
            $scope = $this->universityOrFacultyScope($request);
            $id = $type === 'university' ? (int) ($scope['university_id'] ?? 0) : (int) ($scope['faculty_id'] ?? 0);
        }
        $ok = $this->requirementScope($request, $type, $id);
        if (!$ok) {
            return $this->apiError('You can\'t view the requirements of this level.', null, 403);
        }
        return $this->apiSuccess($this->academic->requirementEditor($ok[0], $ok[1]), 'Graduation requirements retrieved successfully.');
    }

    /** PUT /api/v1/graduation/requirements — {scope_type, scope_id, ...fields} (null = يورّث) | {reset:true} */
    public function saveRequirements(Request $request)
    {
        $type = (string) $request->input('scope_type', '');
        $ok = $this->requirementScope($request, $type, (int) $request->input('scope_id', 0));
        if (!$ok) {
            return $this->apiError('You can\'t edit the requirements of this level.', null, 403);
        }
        if ($request->boolean('reset')) {
            $this->academic->resetRequirement($ok[0], $ok[1]);
            return $this->apiSuccess($this->academic->requirementEditor($ok[0], $ok[1]), 'Graduation requirements reset successfully.');
        }
        $res = $this->academic->saveRequirement($ok[0], $ok[1], $request->all(), $this->userId($request), $request->header('X-Locale') === 'en' ? 'en' : 'ar');
        if (!$res['success']) {
            return $this->apiError($res['message'], null, $res['code'] ?? 422);
        }
        return $this->apiSuccess($res['data'], 'Graduation requirements saved successfully.');
    }

    // -- helpers --------------------------------------------------------------

    private function role(Request $request): string
    {
        return (string) $request->attributes->get('uip_role');
    }

    private function userId(Request $request): int
    {
        return (int) $request->attributes->get('uip_user_id');
    }

    /** @return int[]|null null لو القايمة فاضية أو أكتر من 200. */
    private function bulkIds(Request $request): ?array
    {
        $raw = $request->input('student_ids', []);
        if (!is_array($raw)) {
            return null;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $raw), fn ($v) => $v > 0)));

        return ($ids === [] || count($ids) > 200) ? null : $ids;
    }

    /**
     * بيضيف `info` لكل صف في eligible/graduated/revoked: faculty_id/department_id + أسماءهم + gpa +
     * academic_year + student_number. استعلام واحد (على دفعات) بدل ما كل شاشة تعمل N استعلام.
     */
    private function attachStudentInfo(array $lists): array
    {
        $ids = [];
        foreach (['eligible', 'pending'] as $key) {
            foreach ($lists[$key] ?? [] as $entry) {
                if (!empty($entry['student']['id'])) {
                    $ids[] = (int) $entry['student']['id'];
                }
            }
        }
        foreach (['graduated', 'revoked'] as $key) {
            foreach ($lists[$key] as $row) {
                $ids[] = (int) ($row['student_id'] ?? 0);
            }
        }
        $ids = array_values(array_unique(array_filter($ids)));

        $info = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = DB::table('students as s')
                ->leftJoin('faculties as f', 'f.id', '=', 's.faculty_id')
                ->leftJoin('departments as d', 'd.id', '=', 's.department_id')
                ->whereIn('s.id', $chunk)
                ->get([
                    's.id', 's.student_number', 's.gpa', 's.academic_year', 's.faculty_id', 's.department_id',
                    'f.name_ar as faculty_name_ar', 'f.name_en as faculty_name_en',
                    'd.name_ar as department_name_ar', 'd.name_en as department_name_en',
                ]);
            foreach ($rows as $r) {
                $info[(int) $r->id] = [
                    'student_number'     => $r->student_number,
                    'gpa'                => $r->gpa !== null ? (float) $r->gpa : null,
                    'academic_year'      => $r->academic_year !== null ? (int) $r->academic_year : null,
                    'faculty_id'         => $r->faculty_id !== null ? (int) $r->faculty_id : null,
                    'faculty_name_ar'    => $r->faculty_name_ar,
                    'faculty_name_en'    => $r->faculty_name_en,
                    'department_id'      => $r->department_id !== null ? (int) $r->department_id : null,
                    'department_name_ar' => $r->department_name_ar,
                    'department_name_en' => $r->department_name_en,
                ];
            }
        }

        foreach (['eligible', 'pending'] as $key) {
            foreach ($lists[$key] ?? [] as $i => $entry) {
                $lists[$key][$i]['info'] = $info[(int) ($entry['student']['id'] ?? 0)] ?? null;
            }
        }
        foreach (['graduated', 'revoked'] as $key) {
            foreach ($lists[$key] as $i => $row) {
                $lists[$key][$i]['info'] = $info[(int) ($row['student_id'] ?? 0)] ?? null;
            }
        }

        return $lists;
    }

    private function eligibilityForApi(int $studentId): array
    {
        return $this->serializeEligibility($this->graduation->checkEligibility($studentId));
    }

    private function serializeEligibility(array $eligibility): array
    {
        if (!empty($eligibility['existing_record'])) {
            $eligibility['existing_record'] = $eligibility['existing_record']->toArray();
        }
        return $eligibility;
    }

    private function transcriptForApi(int $studentId): array
    {
        $transcript = $this->graduation->transcriptFor($studentId);
        if ($transcript['graduation']) {
            $transcript['graduation'] = $transcript['graduation']->toArray();
        }
        return $transcript;
    }

    /** @return array{university_id:int, faculty_id:?int}|null null لو الحساب مش جامعة ولا كلية. */
    private function universityOrFacultyScope(Request $request): ?array
    {
        $role = $this->role($request);

        if ($role === 'university') {
            $university = $this->universities->getOrCreate($this->userId($request));
            return ['university_id' => (int) $university->id, 'faculty_id' => null];
        }

        if ($role === 'faculty') {
            $faculty = $this->faculties->findByUserId($this->userId($request));
            if (!$faculty) {
                return null;
            }
            return ['university_id' => (int) $faculty->university_id, 'faculty_id' => (int) $faculty->id];
        }

        return null;
    }
}
