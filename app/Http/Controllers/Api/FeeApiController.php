<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Repositories\AcademicStaffRepository;
use App\Repositories\FacultyRepository;
use App\Repositories\StudentRepository;
use App\Repositories\UniversityRepository;
use App\Services\FeeService;
use App\Services\FeeStatementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * /api/v1/fees — المصاريف: بنود الرسوم (ثابت/بالساعة) وإصدارها (جامعة/كلية) + معاينة + إعادة حساب، الخصومات، طرق الدفع، سجل المستحقات، الدفعات، وإيصالات PDF، وصفحة الطالب.
 */
class FeeApiController extends Controller
{
    public function __construct(
        private FeeService $fees,
        private UniversityRepository $universities,
        private FacultyRepository $faculties,
        private AcademicStaffRepository $staff,
        private StudentRepository $students,
        private FeeStatementService $statements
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
            $data = array_diff_key($res, array_flip(['success', 'message', 'code']));
            return $this->apiSuccess($data['data'] ?? ($data ?: null), $res['message'] ?? 'OK', $okStatus);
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

    public function mine(Request $request)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->mine($s, $l));
    }

    public function notice(Request $request, $id)
    {
        // multipart: صورة/PDF الإيصال (proof) إجبارية لأي طريقة غير نقدي — FeeService بيفرض ده وبيرفض النقدي.
        if ($e = $this->check($request, [
            'amount' => 'required|numeric|min:0.01|max:10000000', 'reference' => 'required|string|max:120', 'method_id' => 'nullable|integer',
            'method' => 'nullable|in:cash,bank_transfer,instapay,wallet,card,other', 'note' => 'nullable|string|max:2000',
            'proof' => 'nullable|file|max:5120|mimes:jpg,jpeg,png,webp,pdf',
        ])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->notice($s, $id, $request->only(['amount', 'reference', 'method', 'method_id', 'note']), $l, $request->file('proof')));
    }

    /** صورة/PDF إيصال دفعة: الطالب صاحبها أو الإدارة في نطاقها. ?download=1 للتحميل بدل العرض. */
    public function proof(Request $request, $id)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $res = $this->fees->proofFile($scope, $id, !$request->boolean('download'), $this->locale($request));
        if (!$res['success']) {
            return $this->respond($res);
        }
        $name = (string) $res['name'];
        $disposition = ($res['inline'] ? 'inline' : 'attachment')
            . '; filename="' . addcslashes(preg_replace('/[^\x20-\x7E]/', '_', $name), '"\\') . '"; filename*=UTF-8\'\'' . rawurlencode($name);
        return response()->file($res['path'], [
            'Content-Type' => $res['mime'], 'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=0, must-revalidate',
        ]);
    }

    /** الطالب بيختار خطة أقساطه (plan_id = null → دفعة واحدة). */
    public function choosePlan(Request $request, $id)
    {
        if ($e = $this->check($request, ['plan_id' => 'nullable|integer'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->choosePlan($s, $id, $request->input('plan_id') ? (int) $request->input('plan_id') : null, $l));
    }

    /** الإدارة بتغيّر خطة أقساط مستحق طالب. */
    public function setPlan(Request $request, $id)
    {
        if ($e = $this->check($request, ['plan_id' => 'nullable|integer'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->setPlan($s, $id, $request->input('plan_id') ? (int) $request->input('plan_id') : null, $l));
    }

    /** تطبيق خطة على كل المستحقات غير المسدّدة لبند. */
    public function assignPlan(Request $request, $id)
    {
        if ($e = $this->check($request, ['plan_id' => 'required|integer', 'overwrite' => 'nullable|boolean'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->assignPlanToItem($s, (int) $id, (int) $request->input('plan_id'), $request->boolean('overwrite'), $l));
    }

    public function cancelNotice(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->cancelNotice($s, $id, $l));
    }

    public function manage(Request $request)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->manage($s, $l));
    }

    private function itemRules(): array
    {
        return [
            'name' => 'required|string|max:160', 'kind' => 'nullable|in:tuition,registration,service,other',
            'pricing_mode' => 'nullable|in:fixed,per_credit', 'amount' => 'nullable|numeric|min:0|max:10000000',
            'per_credit_amount' => 'nullable|numeric|min:0|max:1000000', 'min_hours' => 'nullable|integer|min:0|max:60', 'max_hours' => 'nullable|integer|min:0|max:60',
            'due_on' => 'nullable|date', 'due_at' => 'nullable|date', 'faculty_id' => 'nullable|integer', 'department_id' => 'nullable|integer', 'academic_year' => 'nullable|integer|min:1|max:8',
            'description' => 'nullable|string|max:2000', 'apply_discounts' => 'nullable|boolean',
            'late_type' => 'nullable|in:none,fixed,percent,per_day,per_week', 'late_value' => 'nullable|numeric|min:0|max:10000000', 'late_cap' => 'nullable|numeric|min:0|max:10000000',
            'grace_days' => 'nullable|integer|min:0|max:60', 'remind_days' => 'nullable|integer|min:0|max:30', 'send_email' => 'nullable|boolean',
            'method_ids' => 'nullable|array|max:50', 'method_ids.*' => 'integer',
            'allow_plan_choice' => 'nullable|boolean',
            // خطط الأقساط: FeeService بيتحقق من النسب (=100) والمواعيد (مرتّبة) وعدد الأقساط (2–12)
            'plans' => 'nullable|array|max:' . FeeService::MAX_PLANS, 'plans.*.id' => 'nullable|integer', 'plans.*.name' => 'required|string|max:120',
            'plans.*.is_default' => 'nullable|boolean', 'plans.*.rows' => 'required|array|min:2|max:12',
            'plans.*.rows.*.pct' => 'required|numeric|min:0.01|max:100', 'plans.*.rows.*.due_at' => 'required|date',
        ];
    }

    public function createItem(Request $request)
    {
        if ($e = $this->check($request, $this->itemRules())) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->saveItem($s, null, $request->all(), $l));
    }

    public function updateItem(Request $request, $id)
    {
        if ($e = $this->check($request, $this->itemRules())) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->saveItem($s, (int) $id, $request->all(), $l));
    }

    public function deleteItem(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->deleteItem($s, (int) $id, $l));
    }

    public function options(Request $request)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->options($s, $l));
    }

    public function preview(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->preview($s, (int) $id, $l));
    }

    public function recalculate(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->recalculate($s, (int) $id, $l));
    }

    // ---- طرق الدفع
    private function methodRules(): array
    {
        return ['label' => 'required|string|max:120', 'kind' => 'nullable|in:bank_transfer,instapay,wallet,cash,card,other', 'account_name' => 'nullable|string|max:160',
            'account_number' => 'nullable|string|max:120', 'instructions' => 'nullable|string|max:2000', 'active' => 'nullable|boolean', 'sort_order' => 'nullable|integer|min:0|max:1000'];
    }

    public function methods(Request $request)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->methods($s, $l));
    }

    public function createMethod(Request $request)
    {
        if ($e = $this->check($request, $this->methodRules())) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->saveMethod($s, null, $request->all(), $l));
    }

    public function updateMethod(Request $request, $id)
    {
        if ($e = $this->check($request, $this->methodRules())) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->saveMethod($s, (int) $id, $request->all(), $l));
    }

    public function deleteMethod(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->deleteMethod($s, (int) $id, $l));
    }

    // ---- الخصومات
    private function discountRules(): array
    {
        return ['name' => 'required|string|max:160', 'type' => 'nullable|in:percent,fixed', 'value' => 'required|numeric|min:0.01|max:10000000',
            'applies_kind' => 'nullable|in:tuition,registration,service,other', 'condition' => 'nullable|in:none,min_gpa,academic_year,department,manual',
            'condition_value' => 'nullable|string|max:40', 'department_id' => 'nullable|integer', 'active' => 'nullable|boolean',
            'item_ids' => 'nullable|array|max:100', 'item_ids.*' => 'integer', 'note' => 'nullable|string|max:500'];
    }

    public function discounts(Request $request)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->discounts($s, $l));
    }

    public function createDiscount(Request $request)
    {
        if ($e = $this->check($request, $this->discountRules())) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->saveDiscount($s, null, $request->all(), $l));
    }

    public function updateDiscount(Request $request, $id)
    {
        if ($e = $this->check($request, $this->discountRules())) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->saveDiscount($s, (int) $id, $request->all(), $l));
    }

    public function deleteDiscount(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->deleteDiscount($s, (int) $id, $l));
    }

    /** تطبيق الخصم على المستحقات غير المسدّدة الموجودة. */
    public function applyDiscount(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->applyDiscount($s, (int) $id, $l));
    }

    public function discountStudents(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->discountStudents($s, (int) $id, $l));
    }

    public function grantDiscount(Request $request, $id)
    {
        if ($e = $this->check($request, ['numbers' => 'nullable|string|max:20000', 'student_ids' => 'nullable|array|max:500', 'student_ids.*' => 'integer'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->grantDiscount($s, (int) $id, (string) $request->input('numbers', ''), $l, (array) $request->input('student_ids', [])));
    }

    /** بحث لايف عن طالب (اسم / رقم جامعي) لمنح خصم يدوي. */
    public function searchDiscountStudents(Request $request)
    {
        if ($e = $this->check($request, ['q' => 'required|string|max:100', 'discount_id' => 'nullable|integer'])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->searchStudents($s, (string) $request->input('q'), $request->input('discount_id') ? (int) $request->input('discount_id') : null, $l));
    }

    /** مين المستفيد من الخصم (بالاسم والرقم الجامعي). */
    public function discountEligible(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->discountEligible($s, (int) $id, (string) $request->query('q', ''), $l));
    }

    public function revokeDiscount(Request $request, $id, $sid)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->revokeDiscount($s, (int) $id, (int) $sid, $l));
    }

    public function issue(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->issue($s, (int) $id, $l));
    }

    public function ledger(Request $request)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->ledger($s, $request->only(['status', 'item_id', 'q', 'overdue', 'faculty_id', 'department_id', 'student_id']), $l));
    }

    public function record(Request $request, $id)
    {
        if ($e = $this->check($request, [
            'amount' => 'required|numeric|min:0.01|max:10000000', 'method' => 'nullable|in:cash,bank_transfer,instapay,wallet,card,other',
            'reference' => 'nullable|string|max:120', 'note' => 'nullable|string|max:2000', 'proof' => 'nullable|file|max:5120|mimes:jpg,jpeg,png,webp,pdf',
        ])) {
            return $e;
        }
        return $this->with($request, fn ($s, $l) => $this->fees->recordPayment($s, $id, $request->only(['amount', 'method', 'reference', 'note']), $l, $request->file('proof')));
    }

    public function waive(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->waive($s, $id, $request->input('note'), $l));
    }

    public function confirm(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->confirm($s, $id, $l));
    }

    public function reject(Request $request, $id)
    {
        return $this->with($request, fn ($s, $l) => $this->fees->reject($s, $id, $request->input('note'), $l));
    }

    public function receipt(Request $request, $id)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $res = $this->fees->receipt($scope, $id, $this->locale($request));
        if (!$res['success']) {
            return $this->respond($res);
        }
        return \App\Support\SafeFile::download((string) $res['data']['path'], basename((string) $res['data']['filename']), ['Content-Type' => 'application/pdf'], true);
    }
    /**
     * المطالبة المالية الاحترافية لمستحق: ?format=html (عرض/طباعة — inline، أو download=1 لتنزيل ملف .html) أو ?format=pdf (PDF حقيقي).
     * الطالب يشوف مطالباته بس، والإدارة في نطاقها.
     */
    public function statement(Request $request, $id)
    {
        $scope = $this->scope($request);
        if (!$scope) {
            return $this->denied();
        }
        $l = $this->locale($request);
        $res = $this->fees->statementData($scope, $id, $l);
        if (!$res['success']) {
            return $this->respond($res);
        }
        $d = $res['data'];
        if ($request->input('format') === 'pdf') {
            $path = $this->statements->pdf($d, $l === 'ar');
            return \App\Support\SafeFile::download($path, $d['number'] . '.pdf', ['Content-Type' => 'application/pdf'], true);
        }
        $html = $this->statements->html($d, $l === 'ar', true);
        $disp = $request->boolean('download') ? 'attachment' : 'inline';
        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => $disp . '; filename="' . $d['number'] . '.html"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'",
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ]);
    }
}
