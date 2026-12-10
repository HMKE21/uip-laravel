<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\AcademicStaffRepository;
use App\Repositories\FacultyRepository;
use App\Repositories\StudentRepository;
use App\Repositories\UniversityRepository;
use App\Services\AuditLogService;
use App\Services\FileUploadService;
use App\Services\IdCardFeeFollowService;
use App\Services\IdCardService;
use App\Services\StaffIdCardService;
use App\Support\StudentFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * /api/v1/id-cards — كروت الهوية الجامعية.
 *   الإدارة (جامعة/كلية): الإعدادات والرسوم، قائمة الطلاب بحالة الكارت، إصدار فردي/جماعي، بدل فاقد/تالف (بمطالبة في المصاريف)،
 *   الطباعة، الإلغاء، وسجل الطالب.   الطالب: حالة كارته وطلب البدل.   عام: تحقق الـ QR.
 *   /id-cards/staff/* : نفس الدورة لكروت هيئة التدريس والعاملين (دكتور / معيد / عميد / موظف) من غير رسوم —
 *   الإدارة بتصدر وتطبع وتلغي، والعضو (academic_staff) يشوف كارته ويطلب بدل فاقد/تالف/مسروق.
 */
class IdCardApiController extends Controller
{
    public function __construct(
        private IdCardService $cards,
        private IdCardFeeFollowService $cardFees,
        private StaffIdCardService $staffCards,
        private AcademicStaffRepository $staff,
        private UniversityRepository $universities,
        private FacultyRepository $faculties,
        private StudentRepository $students,
        private FileUploadService $uploads,
        private AuditLogService $auditLog
    ) {
    }

    private function scope(Request $request): ?array
    {
        $role = $request->attributes->get('uip_role');
        $userId = (int) $request->attributes->get('uip_user_id');
        $base = ['role' => $role, 'userId' => $userId, 'facultyId' => null, 'studentId' => null, 'staffId' => null];

        switch ($role) {
            case 'university':
                $user = User::find($userId);
                $u = $this->universities->getOrCreate($userId, (string) ($user->full_name ?? ''));
                return $base + ['universityId' => $u->id];
            case 'faculty':
                $f = $this->faculties->findByUserId($userId);
                return $f ? array_merge($base, ['universityId' => $f->university_id, 'facultyId' => (int) $f->id]) : null;
            case 'student':
                $s = $this->students->findByUserId($userId);
                return ($s && $s->university_id)
                    ? array_merge($base, ['universityId' => $s->university_id, 'facultyId' => $s->faculty_id ? (int) $s->faculty_id : null, 'studentId' => (int) $s->id])
                    : null;
            case 'academic_staff': // دكتور / معيد / عميد / موظف (والمشرف عن طريق uip.staff_alias)
                $m = $this->staff->findByUserId($userId);
                return ($m && $m->university_id)
                    ? array_merge($base, ['universityId' => $m->university_id, 'facultyId' => $m->faculty_id ? (int) $m->faculty_id : null, 'staffId' => (int) $m->id])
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
            // meta (لو موجودة) بتروح في نفس مكان باقي الـ list endpoints: json.meta
            return $this->apiSuccess($res['data'] ?? null, $res['message'] ?? 'OK', $okStatus, $res['meta'] ?? null);
        }
        return $this->apiError($res['message'] ?? 'Error', null, $res['code'] ?? 422);
    }

    private function denied()
    {
        return $this->apiError('Your account is not linked to a university.', null, 403);
    }

    private function check(Request $request, array $rules)
    {
        $v = Validator::make($request->all(), $rules);
        return $v->fails() ? $this->apiError($v->errors()->first(), $v->errors()->toArray(), 422) : null;
    }

    private function with(Request $request, callable $fn)
    {
        $scope = $this->scope($request);
        return $scope ? $this->respond($fn($scope, $this->locale($request))) : $this->denied();
    }

    // ------------------------------------------------------------ management

    /**
     * GET /id-cards — قائمة الطلاب بحالة الكارت. بتقبل نفس فلاتر شاشة الطلاب (App\Support\StudentFilters): faculty_ids / department_ids /
     * group_ids / academic_years / semesters / statuses / invitation / gender / missing / has_photo / created_from|to / gpa_min|max،
     * وفلتر الكارنيه id_card (none | needs_renewal | awaiting_payment | ready | printed | missing_year) وهو اللي بتشتغل بيه تابات الصفحة.
     * البارامترات القديمة (status / faculty_id / academic_year) لسه شغالة.
     */
    public function index(Request $request)
    {
        if ($e = $this->check($request, [
            'status' => 'nullable|in:none,needs_renewal,missing_year,awaiting_payment,ready,printed', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:5|max:100',
            'academic_year' => 'nullable|integer|min:1|max:8', 'faculty_id' => 'nullable|integer',
            'sort' => 'nullable|in:full_name,student_number,academic_year,created_at,gpa,status', 'order' => 'nullable|in:asc,desc',
        ])) {
            return $e;
        }
        $params = $request->only(['q', 'status', 'faculty_id', 'academic_year', 'page', 'per_page', 'sort', 'order']);
        $params['filters'] = StudentFilters::fromRequest($request);

        return $this->with($request, fn ($s, $l) => $this->cards->roster($s, $params, $l));
    }

    /**
     * GET /id-cards/fees — متابعة رسوم الكروت (idcards.fees): مين دفع ومين لسه ومين متأخر. قراءة فقط؛ تأكيد الدفع للمالية.
     * فلاتر: q (اسم/رقم جامعي/رقم كارت) · status (unpaid|partial|paid|waived) · reason · overdue=1 · faculty_id (للجامعة) · page · per_page.
     */
    public function fees(Request $request)
    {
        if ($e = $this->check($request, [
            'status' => 'nullable|in:unpaid,partial,paid,waived', 'reason' => 'nullable|in:' . implode(',', IdCardService::REASONS),
            'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:5|max:100', 'faculty_id' => 'nullable|integer', 'overdue' => 'nullable|boolean',
        ])) {
            return $e;
        }
        $params = $request->only(['q', 'status', 'reason', 'faculty_id', 'page', 'per_page']);
        $params['overdue'] = $request->boolean('overdue');
        // موظف مقيّد بأقسام: الـ middleware (uip.acting) بيحط أقسامه، والفلترة بيها إجبارية مهما بعت.
        $params['department_ids'] = (array) $request->attributes->get('uip_staff_department_ids', []);
        $scope = $this->scope($request);
        if (!$scope || !in_array($scope['role'], ['university', 'faculty'], true)) {
            return $this->denied();
        }

        return $this->respond($this->cardFees->list($scope, $params, $this->locale($request)));
    }

    public function settings(Request $request)
    {
        return $this->with($request, fn ($s, $l) => $this->cards->settings($s, $request->integer('faculty_id') ?: null, $l));
    }

    public function saveSettings(Request $request)
    {
        if ($e = $this->check($request, [
            'faculty_id' => 'nullable|integer',
            'first_issue_fee' => 'nullable|numeric|min:0|max:100000', 'lost_fee' => 'nullable|numeric|min:0|max:100000',
            'damaged_fee' => 'nullable|numeric|min:0|max:100000', 'stolen_fee' => 'nullable|numeric|min:0|max:100000',
            'require_payment' => 'nullable|boolean', 'payment_due_days' => 'nullable|integer|min:1|max:60', 'validity_years' => 'nullable|integer|min:1|max:8',
            'primary_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'], 'accent_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'back_text_ar' => 'nullable|string|max:600', 'back_text_en' => 'nullable|string|max:600', 'return_address' => 'nullable|string|max:300',
        ])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->cards->saveSettings($s, $request->all(), $l));
    }

    /** قواعد الكارت: اسم ولون كل سنة دراسية (1..7) + هل الفرقة الناقصة بتمنع الطباعة. */
    public function saveRules(Request $request)
    {
        if ($e = $this->check($request, [
            'faculty_id' => 'nullable|integer',
            'require_academic_year' => 'nullable|boolean',
            'levels' => 'required|array',
            'levels.*.en' => 'nullable|string|max:40',
            'levels.*.ar' => 'nullable|string|max:40',
            'levels.*.color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'card_design' => 'nullable|in:classic,holo',
            'primary_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'], 'accent_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'design_opts' => 'nullable|array',
            'design_opts.short_name' => 'nullable|string|max:20',
            'design_opts.tagline_en' => 'nullable|string|max:80', 'design_opts.tagline_ar' => 'nullable|string|max:80',
            'design_opts.slogan' => 'nullable|string|max:80', 'design_opts.website' => 'nullable|string|max:120', 'design_opts.email' => 'nullable|string|max:120',
        ])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->cards->saveRules($s, $request->all(), $l));
    }

    public function history(Request $request, $studentId)
    {
        return $this->with($request, fn ($s, $l) => $this->cards->history($s, (int) $studentId, $l));
    }

    /** طلب كارت لطالب (إدارة) أو بدل لكارت الطالب نفسه. */
    public function request(Request $request, $studentId)
    {
        if ($e = $this->check($request, ['reason' => 'required|in:' . implode(',', IdCardService::REASONS), 'note' => 'nullable|string|max:500'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->cards->request($s, (int) $studentId, (string) $request->input('reason'), $request->input('note'), $l));
    }

    public function bulkIssue(Request $request)
    {
        if ($e = $this->check($request, ['student_ids' => 'nullable|array|max:2000', 'student_ids.*' => 'integer', 'all_needing' => 'nullable|boolean', 'reason' => 'nullable|in:initial,new_year'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->cards->bulkIssue($s, (array) $request->input('student_ids', []), (bool) $request->boolean('all_needing'), (string) $request->input('reason', 'new_year'), $l));
    }

    /** POST /id-cards/prepare — طلاب محددين → إصدار الناقص + IDs الكروت الجاهزة للطباعة (الواجهة بتبعتها لـ /print). */
    public function prepare(Request $request)
    {
        if ($e = $this->check($request, ['student_ids' => 'required|array|min:1|max:2000', 'student_ids.*' => 'integer', 'reason' => 'nullable|in:initial,new_year', 'include_printed' => 'nullable|boolean'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->cards->prepare($s, (array) $request->input('student_ids'), (string) $request->input('reason', 'new_year'), (bool) $request->boolean('include_printed'), $l));
    }

    public function print(Request $request)
    {
        if ($e = $this->check($request, ['card_ids' => 'required|array|min:1|max:500', 'card_ids.*' => 'integer'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->cards->print($s, (array) $request->input('card_ids'), $l));
    }

    public function preview(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->cards->preview($s, (int) $id, $l));
    }

    public function void(Request $request, $id)
    {
        if ($e = $this->check($request, ['reason' => 'nullable|string|max:300'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->cards->void($s, (int) $id, $request->input('reason'), $l));
    }

    // ------------------------------------------------------------ logos (بتتطبع على الكارت)

    /** يحدد مين اللي هيتغيّر شعاره: الجامعة (حساب جامعة بس) أو كلية (الكلية نفسها، أو الجامعة لأي كلية تابعة لها). */
    private function resolveLogoTarget(Request $request)
    {
        $scope = $this->scope($request);
        if (!$scope || !in_array($scope['role'], ['university', 'faculty'], true)) {
            return $this->apiError('للجامعة والكلية فقط.', null, 403);
        }
        if ($request->input('target') === 'university') {
            if ($scope['role'] !== 'university') {
                return $this->apiError('يتغيّر شعار الجامعة من حساب الجامعة فقط.', null, 403);
            }
            return ['universities', (int) $scope['universityId'], $scope, 'university.logo_update', 'University'];
        }
        $fid = $scope['role'] === 'faculty' ? (int) $scope['facultyId'] : (int) $request->input('faculty_id');
        if (!$fid || !DB::table('faculties')->where('id', $fid)->where('university_id', $scope['universityId'])->exists()) {
            return $this->apiError('اختار الكلية الأول.', null, 422);
        }
        return ['faculties', $fid, $scope, 'faculty.logo_update', 'Faculty'];
    }

    public function uploadLogo(Request $request)
    {
        if ($e = $this->check($request, ['logo' => 'required|file|max:4096', 'target' => 'required|in:university,faculty', 'faculty_id' => 'nullable|integer'])) {
            return $e;
        }
        $t = $this->resolveLogoTarget($request);
        if ($t instanceof JsonResponse) {
            return $t;
        }
        [$table, $id, $scope, $action, $subject] = $t;
        $old = DB::table($table)->where('id', $id)->value('logo_path');
        try {
            $stored = $this->uploads->store($request->file('logo'), 'logos', (string) $id);
        } catch (\RuntimeException $ex) {
            return $this->apiError($ex->getMessage(), null, 422);
        }
        if ($old) {
            $this->uploads->delete($old);
        }
        DB::table($table)->where('id', $id)->update(['logo_path' => $stored['stored_path']]);
        $this->auditLog->record((int) $scope['userId'], $action, $subject, $id, null, ['logo_path' => $stored['stored_path'], 'via' => 'id_cards']);
        return $this->apiSuccess(['logo_path' => $stored['stored_path']], 'تم تحديث الشعار.');
    }

    public function deleteLogo(Request $request)
    {
        if ($e = $this->check($request, ['target' => 'required|in:university,faculty', 'faculty_id' => 'nullable|integer'])) {
            return $e;
        }
        $t = $this->resolveLogoTarget($request);
        if ($t instanceof JsonResponse) {
            return $t;
        }
        [$table, $id, $scope, $action, $subject] = $t;
        $old = DB::table($table)->where('id', $id)->value('logo_path');
        if ($old) {
            $this->uploads->delete($old);
            DB::table($table)->where('id', $id)->update(['logo_path' => null]);
            $this->auditLog->record((int) $scope['userId'], $action, $subject, $id, ['logo_path' => $old], ['logo_path' => null, 'via' => 'id_cards']);
        }
        return $this->apiSuccess(['logo_path' => null], 'تم حذف الشعار.');
    }

    // ------------------------------------------------------------ student

    public function mine(Request $request)
    {
        return $this->with($request, fn ($s, $l) => $this->cards->mine($s, $l));
    }

    public function requestMine(Request $request)
    {
        if ($e = $this->check($request, ['reason' => 'required|in:lost,damaged,stolen', 'note' => 'nullable|string|max:500'])) {
            return $e;
        }
        return $this->with($request, function ($s, $l) use ($request) {
            if (($s['role'] ?? null) !== 'student' || empty($s['studentId'])) {
                return ['success' => false, 'message' => $l === 'ar' ? 'للطلاب فقط.' : 'Students only.', 'code' => 403];
            }
            return $this->cards->request($s, (int) $s['studentId'], (string) $request->input('reason'), $request->input('note'), $l);
        });
    }

    // ------------------------------------------------------------ staff cards (دكتور / معيد / عميد / موظف)

    public function staffIndex(Request $request)
    {
        if ($e = $this->check($request, ['kind' => 'nullable|in:doctor,ta,dean,employee', 'status' => 'nullable|in:none,needs_renewal,ready,printed', 'page' => 'nullable|integer|min:1', 'per_page' => 'nullable|integer|min:5|max:100', 'faculty_id' => 'nullable|integer'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->staffCards->roster($s, $request->only(['q', 'kind', 'status', 'faculty_id', 'page', 'per_page']), $l));
    }

    public function staffMine(Request $request)
    {
        return $this->with($request, fn ($s, $l) => $this->staffCards->mine($s, $l));
    }

    public function staffRequestMine(Request $request)
    {
        if ($e = $this->check($request, ['reason' => 'required|in:lost,damaged,stolen', 'note' => 'nullable|string|max:500'])) {
            return $e;
        }
        return $this->with($request, function ($s, $l) use ($request) {
            if (($s['role'] ?? null) !== 'academic_staff' || empty($s['staffId'])) {
                return ['success' => false, 'message' => $l === 'ar' ? 'لأعضاء هيئة التدريس والعاملين فقط.' : 'Faculty and staff only.', 'code' => 403];
            }
            return $this->staffCards->request($s, (int) $s['staffId'], (string) $request->input('reason'), $request->input('note'), $l);
        });
    }

    public function staffRequest(Request $request, $staffId)
    {
        if ($e = $this->check($request, ['reason' => 'required|in:' . implode(',', StaffIdCardService::REASONS), 'note' => 'nullable|string|max:500'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->staffCards->request($s, (int) $staffId, (string) $request->input('reason'), $request->input('note'), $l));
    }

    public function staffBulkIssue(Request $request)
    {
        if ($e = $this->check($request, ['staff_ids' => 'nullable|array|max:2000', 'staff_ids.*' => 'integer', 'all_needing' => 'nullable|boolean', 'reason' => 'nullable|in:initial,new_year'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->staffCards->bulkIssue($s, (array) $request->input('staff_ids', []), (bool) $request->boolean('all_needing'), (string) $request->input('reason', 'new_year'), $l));
    }

    public function staffPrint(Request $request)
    {
        if ($e = $this->check($request, ['card_ids' => 'required|array|min:1|max:500', 'card_ids.*' => 'integer'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->staffCards->print($s, (array) $request->input('card_ids'), $l));
    }

    public function staffPreview(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->staffCards->preview($s, (int) $id, $l));
    }

    public function staffVoid(Request $request, $id)
    {
        if ($e = $this->check($request, ['reason' => 'nullable|string|max:300'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->staffCards->void($s, (int) $id, $request->input('reason'), $l));
    }

    public function staffHistory(Request $request, $staffId)
    {
        return $this->with($request, fn ($s, $l) => $this->staffCards->history($s, (int) $staffId, $l));
    }

    // ------------------------------------------------------------ public

    public function verify(Request $request, string $token)
    {
        $res = $this->cards->verify($token, $this->locale($request));
        return $this->respond($res);
    }

    /** GET /public/id-card?code=IDC-2026-000004 (أو الكود/اللينك من الـ QR) */
    public function verifyManual(Request $request)
    {
        $code = (string) $request->query('code', '');
        if ($code === '' || mb_strlen($code) > 200) {
            return $this->respond($this->cards->verifyManual('', $this->locale($request)));
        }
        return $this->respond($this->cards->verifyManual($code, $this->locale($request)));
    }
}
