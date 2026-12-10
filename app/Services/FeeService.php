<?php

namespace App\Services;

use App\Support\SearchLike;
use App\Services\Export\PdfWriter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * (محرك المصروفات الموسّع: تسعير بالساعة + خصومات + غرامات + طرق دفع + رسائل بريد — انظر FeePricingService / FeeMailer.)
 * المصروفات: بنود رسوم (جامعة/كلية) ← تُصدر لجميع طلاب النطاق ← يرسل الطالب إخطار دفع (مرجع تحويل) ← تؤكده الإدارة أو ترفضه
 * أو تسجّل دفعة مباشرة ← إيصال PDF لكل دفعة مؤكَّدة. تُحسب المبالغ بالقروش (int) لتفادي أخطاء الـ float.
 * `$scope` هي مصفوفة CourseApiController::scope() نفسها.
 */
class FeeService
{
    public const KINDS = ['tuition', 'registration', 'service', 'other'];
    public const METHODS = ['cash', 'bank_transfer', 'instapay', 'wallet', 'card', 'other'];
    public const METHOD_KINDS = ['bank_transfer', 'instapay', 'wallet', 'cash', 'card', 'other'];
    /** أي طريقة غير النقدي تتطلب صورة الإيصال (تحويل/إنستاباي/محفظة/بطاقة...). النقدي: الدفع في الخزينة والموظف هو من يصدر الإيصال. */
    public const PROOF_REQUIRED_FOR_NON_CASH = true;
    public const MAX_PLANS = 6;

    /** @var array<int,string> */
    private array $planNames = [];

    public function __construct(
        private NotificationService $notifications,
        private FeePricingService $pricing,
        private FeeMailer $mailer,
        private FileUploadService $uploader
    ) {
    }

    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function fail(string $l, string $ar, string $en, int $code = 422): array
    {
        return ['success' => false, 'message' => $this->ar($l) ? $ar : $en, 'code' => $code];
    }

    /** يضع رسالة النجاح الحقيقية في الرد (كان استخدام + يجعل «OK» هي التي تظهر دائمًا). */
    private function msg(array $r, string $message): array
    {
        $r['message'] = $message;
        return $r;
    }

    private function cents($v): int
    {
        return (int) round(((float) $v) * 100);
    }

    private function money(int $cents): float
    {
        return round($cents / 100, 2);
    }

    private function isManager(array $scope): bool
    {
        return ($scope['role'] ?? null) === 'university' || (($scope['role'] ?? null) === 'faculty' && !empty($scope['facultyId']));
    }

    private function items(array $scope)
    {
        $q = DB::table('fee_items')->where('university_id', $scope['universityId']);
        return $scope['role'] === 'faculty' ? $q->where('faculty_id', (int) $scope['facultyId']) : $q;
    }

    /** مستحقات الطلاب التي تراها الإدارة. */
    private function ledgerQuery(array $scope)
    {
        $q = DB::table('student_fees as f')
            ->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')
            ->join('students as s', 's.id', '=', 'f.student_id')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('i.university_id', $scope['universityId']);
        return $scope['role'] === 'faculty' ? $q->where('s.faculty_id', (int) $scope['facultyId']) : $q;
    }

    private function recompute(int $studentFeeId): void
    {
        $f = DB::table('student_fees')->where('id', $studentFeeId)->first();
        if (!$f || $f->status === 'waived') {
            return;
        }
        $paid = $this->cents(DB::table('fee_payments')->where('student_fee_id', $studentFeeId)->where('status', 'confirmed')->sum('amount'));
        $total = $this->cents($f->amount);
        $status = $paid <= 0 ? 'unpaid' : ($paid >= $total ? 'paid' : 'partial');
        DB::table('student_fees')->where('id', $studentFeeId)->update(['paid_amount' => $this->money($paid), 'status' => $status, 'updated_at' => now()]);
        $this->pricing->refreshDue($studentFeeId);   // مستحق بأقساط: ينتقل الموعد إلى القسط التالي بعد سداد السابق
        if ($status === 'paid') {
            $this->notifyAdminRequests($studentFeeId);   // سُدّدت مطالبة طلب إداري ← يدخل الطلب مرحلة المراجعة فورًا
        }
    }

    /** إذا كان المستحق مطالبةَ طلب إداري: يحرّك الطلب بعد السداد/الإعفاء. فشله لا يُعطّل السداد. */
    private function notifyAdminRequests(int $studentFeeId): void
    {
        try {
            app(AdminRequestService::class)->onFeePaid($studentFeeId);
        } catch (\Throwable $e) {
            @error_log('[Fees] admin-request hook failed: ' . $e->getMessage());
        }
    }

    /** سطور تفصيل المبلغ مترجمة. @param array<int,int> $ids @return array<int,array> fee_id => lines */
    private function linesMap(array $ids, string $l): array
    {
        if (!$ids) {
            return [];
        }
        $ar = $this->ar($l);
        $out = [];
        foreach (DB::table('fee_lines')->whereIn('student_fee_id', $ids)->orderBy('id')->get() as $ln) {
            $m = $ln->meta ? json_decode($ln->meta, true) : [];
            $label = match ($ln->kind) {
                'base' => ($m['part'] ?? '') === 'credit'
                    ? ($ar ? "{$m['hours']} ساعة × {$m['rate']}" : "{$m['hours']} credit hours × {$m['rate']}")
                    : ($ar ? 'الرسوم الأساسية' : 'Base fee'),
                'discount' => $ln->label ?: ($ar ? 'خصم' : 'Discount'),
                'penalty' => $ar ? 'غرامة تأخير' : 'Late fee',
                default => $ln->label ?: ($ar ? 'تعديل' : 'Adjustment'),
            };
            $out[(int) $ln->student_fee_id][] = ['kind' => $ln->kind, 'label' => $label, 'amount' => (float) $ln->amount] + ($ln->kind === 'discount' && !empty($m['note']) ? ['note' => (string) $m['note']] : []);
        }
        return $out;
    }

    private function utcStr(?string $s): ?string
    {
        return $s ? gmdate('Y-m-d H:i:s', strtotime($s . ' UTC')) : null;
    }

    private function presentFee(object $f, string $l, ?array $lines = null): array
    {
        $balance = max(0, $this->cents($f->amount) - $this->cents($f->paid_amount));
        $ts = $this->pricing->dueTs((object) ['f_due_at' => $f->due_at ?? null, 'due_at' => $f->item_due_at ?? null, 'due_on' => $f->due_on]);
        $open = in_array($f->status, ['unpaid', 'partial'], true);
        $overdue = $open && $ts && $ts < time();
        $late = ($f->late_type ?? 'none') !== 'none' && (float) ($f->late_value ?? 0) > 0
            ? ['type' => $f->late_type, 'value' => (float) $f->late_value, 'cap' => $f->late_cap !== null ? (float) $f->late_cap : null, 'grace_days' => (int) $f->grace_days]
            : null;
        $penalty = 0.0;
        $gross = 0.0;
        $discount = 0.0;
        $discountNames = [];
        foreach (($lines ?? []) as $ln) {
            if ($ln['kind'] === 'penalty') {
                $penalty += $ln['amount'];
            } elseif ($ln['kind'] === 'discount') {
                $discount += abs($ln['amount']);
                $discountNames[] = $ln['label'];
            } elseif ($ln['kind'] === 'base') {
                $gross += $ln['amount'];
            }
        }
        $planId = !empty($f->plan_id) ? (int) $f->plan_id : null;
        $installments = ($planId && $f->status !== 'waived') ? $this->pricing->installmentsView((int) $f->id) : [];
        $nextInst = null;
        foreach ($installments as $in) {
            if ($in['balance'] > 0) {
                $nextInst = $in;
                break;
            }
        }
        return [
            'plan_id' => $planId, 'plan_name' => $planId ? $this->planName($planId) : null, 'installments' => $installments, 'next_installment' => $nextInst,
            'gross' => round($gross, 2), 'discount' => round($discount, 2), 'discount_names' => $discountNames,
            'id' => (int) $f->id, 'item_id' => (int) $f->fee_item_id, 'name' => $f->item_name, 'kind' => $f->item_kind, 'currency' => $f->currency,
            'amount' => (float) $f->amount, 'paid' => (float) $f->paid_amount, 'balance' => $f->status === 'waived' ? 0.0 : $this->money($balance),
            'due_on' => $f->due_on, 'due_at' => $ts ? gmdate('Y-m-d H:i:s', $ts) : null, 'status' => $f->status, 'overdue' => $overdue, 'waive_note' => $f->waive_note,
            'description' => $f->item_description ?? null, 'hours' => $f->credit_hours !== null ? (int) $f->credit_hours : null,
            'lines' => $lines ?? [], 'penalty' => round($penalty, 2), 'late_policy' => $late,
            'server_now' => gmdate('Y-m-d H:i:s'),
        ];
    }

    private function planName(int $planId): ?string
    {
        if (!array_key_exists($planId, $this->planNames)) {
            $this->planNames[$planId] = (string) DB::table('fee_plans')->where('id', $planId)->value('name');
        }
        return $this->planNames[$planId] !== '' ? $this->planNames[$planId] : null;
    }

    private const FEE_COLS = ['f.*', 'i.allow_plan_choice', 'i.name as item_name', 'i.kind as item_kind', 'i.currency', 'i.due_at as item_due_at', 'i.description as item_description',
        'i.late_type', 'i.late_value', 'i.late_cap', 'i.grace_days', 'i.method_ids', 'i.university_id as item_university_id', 'i.faculty_id as item_faculty_id'];

    // ---------------------------------------------------------------- management: items

    public function manage(array $scope, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $items = $this->items($scope)->whereNull('source')->orderByDesc('id')->get(); // بنود بطاقات الهوية (source = id_card) تظهر في سجل المستحقات لا هنا
        $stats = DB::table('student_fees')->whereIn('fee_item_id', $items->pluck('id'))
            ->selectRaw("fee_item_id, count(*) as n, sum(amount) as total, sum(paid_amount) as paid, sum(status = 'paid') as paid_n, sum(status in ('unpaid','partial') and (due_at < ? or (due_at is null and due_on < ?))) as late_n", [gmdate('Y-m-d H:i:s'), gmdate('Y-m-d')])
            ->groupBy('fee_item_id')->get()->keyBy('fee_item_id');
        $fac = DB::table('faculties')->where('university_id', $scope['universityId'])->get(['id', 'name_ar', 'name_en'])->keyBy('id');
        $dep = DB::table('departments')->whereIn('id', $items->pluck('department_id')->filter()->unique())->get(['id', 'name_ar', 'name_en'])->keyBy('id');
        $nm = fn ($o) => $o ? ($this->ar($l) ? ($o->name_ar ?: $o->name_en) : ($o->name_en ?: $o->name_ar)) : null;
        $plansByItem = $this->plansByItem($items->pluck('id')->map(fn ($v) => (int) $v)->all(), false);
        return ['success' => true, 'message' => 'OK', 'data' => $items->map(function ($i) use ($stats, $fac, $dep, $nm, $plansByItem) {
            $s = $stats->get($i->id);
            return [
                'allow_plan_choice' => (bool) ($i->allow_plan_choice ?? false), 'plans' => $plansByItem[(int) $i->id] ?? [],
                'id' => (int) $i->id, 'name' => $i->name, 'kind' => $i->kind, 'amount' => (float) $i->amount, 'currency' => $i->currency,
                'due_on' => $i->due_on, 'due_at' => $i->due_at ? $this->utcStr($i->due_at) : null, 'faculty_id' => $i->faculty_id ? (int) $i->faculty_id : null,
                'faculty_name' => $nm($fac->get($i->faculty_id)), 'department_id' => $i->department_id ? (int) $i->department_id : null, 'department_name' => $nm($dep->get($i->department_id)),
                'academic_year' => $i->academic_year !== null ? (int) $i->academic_year : null, 'description' => $i->description,
                'pricing_mode' => $i->pricing_mode ?: 'fixed', 'per_credit_amount' => $i->per_credit_amount !== null ? (float) $i->per_credit_amount : null,
                'min_hours' => $i->min_hours !== null ? (int) $i->min_hours : null, 'max_hours' => $i->max_hours !== null ? (int) $i->max_hours : null,
                'apply_discounts' => (bool) $i->apply_discounts, 'late_type' => $i->late_type ?: 'none', 'late_value' => (float) $i->late_value,
                'late_cap' => $i->late_cap !== null ? (float) $i->late_cap : null, 'grace_days' => (int) $i->grace_days, 'remind_days' => (int) $i->remind_days,
                'send_email' => (bool) $i->send_email, 'method_ids' => $i->method_ids ? array_map('intval', (array) json_decode($i->method_ids, true)) : [],
                'issued' => $s ? (int) $s->n : 0, 'paid_students' => $s ? (int) $s->paid_n : 0, 'late_students' => $s ? (int) $s->late_n : 0,
                'total' => $s ? (float) $s->total : 0.0, 'collected' => $s ? (float) $s->paid : 0.0, 'server_now' => gmdate('Y-m-d H:i:s'),
            ];
        })->values()->all()];
    }

    /** خيارات نموذج البند: الكليات والأقسام (بحسب صلاحية المدير) وطرق الدفع المفعّلة. */
    public function options(array $scope, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $faculties = DB::table('faculties')->where('university_id', $scope['universityId'])
            ->when($scope['role'] === 'faculty', fn ($q) => $q->where('id', (int) $scope['facultyId']))->get(['id', 'name_ar', 'name_en']);
        $departments = DB::table('departments')->whereIn('faculty_id', $faculties->pluck('id'))->get(['id', 'faculty_id', 'name_ar', 'name_en']);
        $nm = fn ($o) => $this->ar($l) ? ($o->name_ar ?: $o->name_en) : ($o->name_en ?: $o->name_ar);
        return ['success' => true, 'message' => 'OK', 'data' => [
            'faculties' => $faculties->map(fn ($f) => ['id' => (int) $f->id, 'name' => $nm($f)])->values()->all(),
            'departments' => $departments->map(fn ($d) => ['id' => (int) $d->id, 'faculty_id' => (int) $d->faculty_id, 'name' => $nm($d)])->values()->all(),
            'methods' => $this->methodsQuery($scope)->where('active', true)->orderBy('sort_order')->orderBy('id')->get()->map(fn ($m) => $this->presentMethod($m))->values()->all(),
            'items' => $this->items($scope)->orderByDesc('id')->get(['id', 'name', 'kind'])->map(fn ($i) => ['id' => (int) $i->id, 'name' => $i->name, 'kind' => $i->kind])->values()->all(),
            'server_now' => gmdate('Y-m-d H:i:s'),
        ]];
    }

    // ---------------------------------------------------------------- installment plans

    /**
     * خطط الأقساط لمجموعة بنود. @param array<int,int> $itemIds @return array<int,array> item_id => plans
     */
    private function plansByItem(array $itemIds, bool $onlyActive = true): array
    {
        if (!$itemIds) {
            return [];
        }
        $q = DB::table('fee_plans')->whereIn('fee_item_id', $itemIds)->orderBy('sort_order')->orderBy('id');
        if ($onlyActive) {
            $q->where('active', true);
        }
        $rows = $q->get();
        $used = DB::table('student_fees')->whereIn('plan_id', $rows->pluck('id'))->selectRaw('plan_id, count(*) as n')->groupBy('plan_id')->pluck('n', 'plan_id');
        $out = [];
        foreach ($rows as $p) {
            $r = (array) json_decode((string) $p->rows, true);
            $out[(int) $p->fee_item_id][] = [
                'id' => (int) $p->id, 'name' => $p->name, 'is_default' => (bool) $p->is_default, 'active' => (bool) $p->active, 'count' => count($r),
                'rows' => array_map(fn ($x) => ['pct' => (float) ($x['pct'] ?? 0), 'due_at' => $x['due_at'] ?? null], $r),
                'students' => (int) ($used[$p->id] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * يتحقق من خطط الأقساط الواردة من النموذج ويُرجعها بعد تنقيتها. @return array{0:?array,1:?array} [plans, errorResponse]
     */
    private function normalizePlans($raw, string $l): array
    {
        if ($raw === null) {
            return [null, null];   // لا تغيير في الخطط
        }
        $raw = is_array($raw) ? array_values($raw) : [];
        if (count($raw) > self::MAX_PLANS) {
            return [null, $this->fail($l, 'أقصى عدد خطط أقساط ' . self::MAX_PLANS . '.', 'At most ' . self::MAX_PLANS . ' installment plans.')];
        }
        $out = [];
        $defaults = 0;
        foreach ($raw as $pi => $p) {
            $name = trim((string) ($p['name'] ?? ''));
            if ($name === '') {
                return [null, $this->fail($l, 'اكتب اسم لكل خطة أقساط (مثلًا: 4 أقساط).', 'Give every installment plan a name (e.g. 4 installments).')];
            }
            $rows = is_array($p['rows'] ?? null) ? array_values($p['rows']) : [];
            if (count($rows) < 2 || count($rows) > 12) {
                return [null, $this->fail($l, "الخطة «{$name}»: يجب أن يكون عدد الأقساط من 2 إلى 12.", "Plan \"{$name}\": 2 to 12 installments.")];
            }
            $sum = 0.0;
            $clean = [];
            $prev = 0;
            foreach ($rows as $r) {
                $pct = round((float) ($r['pct'] ?? 0), 2);
                if ($pct <= 0 || $pct > 100) {
                    return [null, $this->fail($l, "الخطة «{$name}»: يجب أن تكون نسبة كل قسط بين 0 و 100.", "Plan \"{$name}\": each installment percentage must be between 0 and 100.")];
                }
                $ts = !empty($r['due_at']) ? strtotime((string) $r['due_at'] . ' UTC') : false;
                if (!$ts) {
                    return [null, $this->fail($l, "الخطة «{$name}»: حدّد موعد سداد لكل قسط.", "Plan \"{$name}\": set a due date for every installment.")];
                }
                if ($ts < $prev) {
                    return [null, $this->fail($l, "الخطة «{$name}»: يجب أن تكون مواعيد الأقساط مرتّبة من الأقدم إلى الأحدث.", "Plan \"{$name}\": installment dates must be in chronological order.")];
                }
                $prev = $ts;
                $sum += $pct;
                $clean[] = ['pct' => $pct, 'due_at' => gmdate('Y-m-d H:i:s', $ts)];
            }
            if (abs($sum - 100) > 0.01) {
                return [null, $this->fail($l, "الخطة «{$name}»: يجب أن يساوي مجموع النسب 100% (الحالي " . rtrim(rtrim(number_format($sum, 2, '.', ''), '0'), '.') . '%).', "Plan \"{$name}\": percentages must add up to 100% (now " . rtrim(rtrim(number_format($sum, 2, '.', ''), '0'), '.') . '%).')];
            }
            $isDef = !empty($p['is_default']);
            $defaults += $isDef ? 1 : 0;
            $out[] = ['id' => !empty($p['id']) ? (int) $p['id'] : null, 'name' => mb_substr($name, 0, 120), 'rows' => $clean, 'is_default' => $isDef, 'sort_order' => $pi];
        }
        if ($defaults > 1) {
            return [null, $this->fail($l, 'لا يمكن تعيين أكثر من خطة افتراضية واحدة.', 'Only one plan can be the default.')];
        }
        return [$out, null];
    }

    /** يحفظ خطط البند: تعديل/إضافة، ويُحذف ما أُزيل (أو يُوقَف إذا كان عليه طلاب). تعديل الخطة يُطبَّق على المشتركين فيها غير المسدّدين. */
    private function syncPlans(int $itemId, array $plans): void
    {
        $existing = DB::table('fee_plans')->where('fee_item_id', $itemId)->get()->keyBy('id');
        $keep = [];
        foreach ($plans as $p) {
            $json = json_encode($p['rows']);
            $row = ['name' => $p['name'], 'rows' => $json, 'is_default' => $p['is_default'], 'active' => true, 'sort_order' => $p['sort_order'], 'updated_at' => now()];
            if ($p['id'] && $existing->has($p['id'])) {
                $old = $existing->get($p['id']);
                DB::table('fee_plans')->where('id', $p['id'])->update($row);
                $keep[] = (int) $p['id'];
                if ((string) $old->rows !== $json) {
                    $feeIds = DB::table('student_fees')->where('plan_id', $p['id'])->whereIn('status', ['unpaid', 'partial'])->pluck('id');
                    foreach ($feeIds as $fid) {
                        $this->pricing->syncInstallments((int) $fid, true);
                    }
                }
            } else {
                $keep[] = (int) DB::table('fee_plans')->insertGetId($row + ['fee_item_id' => $itemId, 'created_at' => now()]);
            }
        }
        foreach ($existing as $pid => $old) {
            if (in_array((int) $pid, $keep, true)) {
                continue;
            }
            if (DB::table('student_fees')->where('plan_id', $pid)->exists()) {
                DB::table('fee_plans')->where('id', $pid)->update(['active' => false, 'is_default' => false, 'updated_at' => now()]);
            } else {
                DB::table('fee_plans')->where('id', $pid)->delete();
            }
        }
    }

    /** تغيّر الإدارة خطة أقساط مستحق طالب (أو تعيده إلى دفعة واحدة). */
    public function setPlan(array $scope, $feeId, ?int $planId, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $f = $this->ledgerQuery($scope)->where('f.id', (int) $feeId)->first(['f.*']);
        if (!$f) {
            return $this->fail($l, 'المستحق غير موجود.', 'Fee not found.', 404);
        }
        if (in_array($f->status, ['paid', 'waived'], true)) {
            return $this->fail($l, 'هذا المستحق مسدّد أو مُعفى منه.', 'This fee is already settled.', 409);
        }
        if ($planId && !DB::table('fee_plans')->where('id', $planId)->where('fee_item_id', $f->fee_item_id)->where('active', true)->exists()) {
            return $this->fail($l, 'الخطة غير موجودة لهذا البند.', 'Plan not found for this item.', 404);
        }
        $this->pricing->assignPlan((int) $f->id, $planId);
        $this->notifyStudent((int) $f->student_id, $planId ? 'تم تغيير خطة سداد مصروفاتك' : 'تم تحويل مصروفاتك إلى دفعة واحدة', null, '/student/fees');
        return ['success' => true, 'message' => $planId ? ($this->ar($l) ? 'تم تطبيق خطة الأقساط على الطالب.' : 'Installment plan applied to the student.') : ($this->ar($l) ? 'تم تحويل المستحق إلى دفعة واحدة.' : 'Fee switched to a single payment.')];
    }

    /** يختار الطالب خطة أقساطه (إذا كان البند يسمح) قبل دفع أي مبلغ. */
    public function choosePlan(array $scope, $feeId, ?int $planId, string $l): array
    {
        if (($scope['role'] ?? null) !== 'student' || empty($scope['studentId'])) {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        return DB::transaction(function () use ($scope, $feeId, $planId, $l) {
            $f = DB::table('student_fees as f')->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')
                ->where('f.id', (int) $feeId)->where('f.student_id', $scope['studentId'])->lockForUpdate()->first(['f.*', 'i.allow_plan_choice']);
            if (!$f) {
                return $this->fail($l, 'المستحق غير موجود.', 'Fee not found.', 404);
            }
            if (!$f->allow_plan_choice) {
                return $this->fail($l, 'اختيار خطة الأقساط غير متاح لهذا البند — تواصل مع الإدارة.', 'Choosing a plan is not enabled for this item — contact the administration.', 403);
            }
            if ($f->status !== 'unpaid' || DB::table('fee_payments')->where('student_fee_id', $f->id)->whereIn('status', ['pending', 'confirmed'])->exists()) {
                return $this->fail($l, 'لا يمكن تغيير الخطة بعد أول دفعة أو إخطار دفع.', 'The plan cannot be changed after a payment or payment notice.', 409);
            }
            if ($planId && !DB::table('fee_plans')->where('id', $planId)->where('fee_item_id', $f->fee_item_id)->where('active', true)->exists()) {
                return $this->fail($l, 'الخطة غير موجودة.', 'Plan not found.', 404);
            }
            $this->pricing->assignPlan((int) $f->id, $planId);
            return ['success' => true, 'message' => $planId ? ($this->ar($l) ? 'تم اختيار خطة الأقساط.' : 'Installment plan selected.') : ($this->ar($l) ? 'ستدفع على دفعة واحدة.' : 'You will pay in one payment.')];
        });
    }

    /** يطبّق خطة على جميع المستحقات غير المسدّدة (التي لا دفعات عليها) لبند — إلى أن تعدّل الإدارة لطالب بعينه. */
    public function assignPlanToItem(array $scope, int $itemId, int $planId, bool $overwrite, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $item = $this->items($scope)->where('id', $itemId)->first();
        if (!$item) {
            return $this->fail($l, 'البند غير موجود.', 'Fee item not found.', 404);
        }
        if (!DB::table('fee_plans')->where('id', $planId)->where('fee_item_id', $itemId)->where('active', true)->exists()) {
            return $this->fail($l, 'الخطة غير موجودة لهذا البند.', 'Plan not found for this item.', 404);
        }
        $ids = DB::table('student_fees as f')->where('f.fee_item_id', $itemId)->where('f.status', 'unpaid')
            ->when(!$overwrite, fn ($q) => $q->whereNull('f.plan_id'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('fee_payments as p')->whereColumn('p.student_fee_id', 'f.id')->whereIn('p.status', ['pending', 'confirmed']))
            ->pluck('f.id');
        foreach ($ids as $fid) {
            $this->pricing->assignPlan((int) $fid, $planId);
        }
        $n = $ids->count();
        return $this->msg($this->manage($scope, $l), $this->ar($l) ? "تم تطبيق الخطة على {$n} من المستحقات غير المسدّدة." : "Plan applied to {$n} unpaid fees.");
    }

    public function saveItem(array $scope, ?int $id, array $d, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $existing = null;
        if ($id) {
            $existing = $this->items($scope)->where('id', $id)->first();
            if (!$existing) {
                return $this->fail($l, 'البند غير موجود.', 'Fee item not found.', 404);
            }
        }

        $mode = ($d['pricing_mode'] ?? 'fixed') === 'per_credit' ? 'per_credit' : 'fixed';
        $amount = round((float) ($d['amount'] ?? 0), 2);
        $perCredit = $mode === 'per_credit' ? round((float) ($d['per_credit_amount'] ?? 0), 2) : null;
        if ($mode === 'fixed' && $amount <= 0) {
            return $this->fail($l, 'يجب أن يكون المبلغ أكبر من صفر.', 'The amount must be greater than zero.');
        }
        if ($mode === 'per_credit' && $perCredit <= 0) {
            return $this->fail($l, 'اكتب سعر الساعة المعتمدة (أكبر من صفر).', 'Enter the price per credit hour (above zero).');
        }
        if ($mode === 'per_credit' && $amount < 0) {
            return $this->fail($l, 'لا يمكن أن يكون الجزء الثابت سالبًا.', 'The fixed part cannot be negative.');
        }
        $minH = isset($d['min_hours']) && $d['min_hours'] !== '' && $d['min_hours'] !== null ? (int) $d['min_hours'] : null;
        $maxH = isset($d['max_hours']) && $d['max_hours'] !== '' && $d['max_hours'] !== null ? (int) $d['max_hours'] : null;
        if ($mode !== 'per_credit') {
            $minH = $maxH = null;
        }
        if ($minH !== null && $maxH !== null && $minH > $maxH) {
            return $this->fail($l, 'الحد الأدنى للساعات أكبر من الأقصى.', 'Minimum hours exceed maximum hours.');
        }

        // الاستهداف
        $facultyId = $scope['role'] === 'faculty' ? (int) $scope['facultyId'] : (!empty($d['faculty_id']) ? (int) $d['faculty_id'] : null);
        if ($facultyId && !DB::table('faculties')->where('id', $facultyId)->where('university_id', $scope['universityId'])->exists()) {
            return $this->fail($l, 'الكلية غير موجودة.', 'Faculty not found.', 404);
        }
        $deptId = !empty($d['department_id']) ? (int) $d['department_id'] : null;
        if ($deptId && (!$facultyId || !DB::table('departments')->where('id', $deptId)->where('faculty_id', $facultyId)->exists())) {
            return $this->fail($l, 'يجب أن يكون القسم تابعًا للكلية المختارة.', 'The department must belong to the selected faculty.');
        }
        $year = !empty($d['academic_year']) ? (int) $d['academic_year'] : null;
        if ($year !== null && ($year < 1 || $year > 8)) {
            return $this->fail($l, 'الفرقة بين 1 و 8.', 'Academic year must be between 1 and 8.');
        }

        // موعد الاستحقاق (UTC): لا يمكن أن يكون في الماضي (عند الإنشاء أو إذا تغيّر)
        $dueAt = null;
        if (!empty($d['due_at'])) {
            $ts = strtotime((string) $d['due_at'] . ' UTC');
            if (!$ts) {
                return $this->fail($l, 'موعد السداد غير صالح.', 'Invalid payment deadline.');
            }
            $dueAt = gmdate('Y-m-d H:i:s', $ts);
            $changed = !$existing || $this->utcStr($existing->due_at) !== $dueAt;
            if ($changed && $ts < time() - 300) {
                return $this->fail($l, 'لا يمكن أن يكون موعد السداد في الماضي — اختر وقتًا من الآن فصاعدًا.', 'The payment deadline cannot be in the past — pick now or later.');
            }
        }
        $dueOn = $dueAt ? substr($dueAt, 0, 10) : (!empty($d['due_on']) ? $d['due_on'] : null);

        // الغرامة
        $lateType = in_array($d['late_type'] ?? 'none', FeePricingService::LATE_TYPES, true) ? ($d['late_type'] ?? 'none') : 'none';
        $lateValue = round((float) ($d['late_value'] ?? 0), 2);
        $lateCap = isset($d['late_cap']) && $d['late_cap'] !== '' && $d['late_cap'] !== null ? round((float) $d['late_cap'], 2) : null;
        if ($lateType !== 'none') {
            if ($lateValue <= 0) {
                return $this->fail($l, 'اكتب قيمة غرامة التأخير.', 'Enter the late-fee value.');
            }
            if ($lateType === 'percent' && $lateValue > 100) {
                return $this->fail($l, 'لا يمكن أن تتجاوز نسبة الغرامة 100%.', 'The late-fee percentage cannot exceed 100%.');
            }
            if (!$dueAt && !$dueOn) {
                return $this->fail($l, 'تتطلب الغرامة تحديد موعد سداد.', 'A late fee needs a payment deadline.');
            }
        } else {
            $lateValue = 0;
            $lateCap = null;
        }

        // طرق الدفع المسموحة للبند
        $methodIds = null;
        if (!empty($d['method_ids']) && is_array($d['method_ids'])) {
            $ids = array_values(array_unique(array_map('intval', $d['method_ids'])));
            $valid = $this->methodsQuery($scope)->whereIn('id', $ids)->pluck('id')->map(fn ($v) => (int) $v)->all();
            $methodIds = $valid ? json_encode(array_values($valid)) : null;
        }

        // خطط الأقساط (null = لا تغيير)
        [$plans, $planErr] = $this->normalizePlans($d['plans'] ?? null, $l);
        if ($planErr) {
            return $planErr;
        }

        $row = [
            'allow_plan_choice' => array_key_exists('allow_plan_choice', $d) ? (bool) $d['allow_plan_choice'] : (bool) ($existing->allow_plan_choice ?? false),
            'name' => trim($d['name']), 'kind' => in_array($d['kind'] ?? 'tuition', self::KINDS, true) ? ($d['kind'] ?? 'tuition') : 'other',
            'amount' => $amount, 'due_on' => $dueOn, 'due_at' => $dueAt, 'department_id' => $deptId, 'academic_year' => $year,
            'description' => isset($d['description']) && trim((string) $d['description']) !== '' ? mb_substr(trim((string) $d['description']), 0, 2000) : null,
            'pricing_mode' => $mode, 'per_credit_amount' => $perCredit, 'min_hours' => $minH, 'max_hours' => $maxH,
            'apply_discounts' => array_key_exists('apply_discounts', $d) ? (bool) $d['apply_discounts'] : true,
            'late_type' => $lateType, 'late_value' => $lateValue, 'late_cap' => $lateCap,
            'grace_days' => max(0, min(60, (int) ($d['grace_days'] ?? 0))), 'remind_days' => max(0, min(30, (int) ($d['remind_days'] ?? 3))),
            'send_email' => array_key_exists('send_email', $d) ? (bool) $d['send_email'] : true, 'method_ids' => $methodIds, 'updated_at' => now(),
        ];

        if ($id) {
            // الاستهداف لا يتغيّر بعد الإصدار حتى تبقى المستحقات الموجودة صحيحة
            $issued = DB::table('student_fees')->where('fee_item_id', $id)->exists();
            if (!$issued) {
                $row['faculty_id'] = $facultyId;
            }
            DB::table('fee_items')->where('id', $id)->update($row);
            if ($plans !== null) {
                $this->syncPlans($id, $plans);
            }
            $extend = '';
            if ($issued && $dueAt && $this->utcStr($existing->due_at) !== $dueAt) {
                DB::table('student_fees')->where('fee_item_id', $id)->whereNull('plan_id')->whereIn('status', ['unpaid', 'partial'])
                    ->update(['due_at' => $dueAt, 'due_on' => $dueOn, 'reminder_sent_at' => null, 'overdue_sent_at' => null, 'updated_at' => now()]);
                $extend = $this->ar($l) ? ' وتم تحديث موعد السداد للمستحقات غير المسدّدة.' : ' The deadline was updated for unpaid fees.';
            }
            $msg = ($this->ar($l) ? 'تم تعديل البند (تحتفظ المبالغ المُصدَرة بقيمتها — استخدم «إعادة الحساب» لتحديثها).' : 'Item updated (issued amounts keep their value — use "Recalculate" to refresh them).') . $extend;
        } else {
            $newId = (int) DB::table('fee_items')->insertGetId($row + [
                'university_id' => $scope['universityId'], 'faculty_id' => $facultyId,
                'created_by_user_id' => (int) ($scope['actorUserId'] ?? $scope['userId']), 'created_at' => now(),
            ]);
            if ($plans) {
                $this->syncPlans($newId, $plans);
            }
            $msg = $this->ar($l) ? 'تم إضافة البند. راجع المعاينة ثم أصدره للطلاب.' : 'Fee item added. Review the preview, then issue it.';
        }
        return $this->msg($this->manage($scope, $l), $msg);
    }

    /** الطلاب المستهدفون بالبند (الذين لم يصدر لهم المستحق بعد). */
    private function targetStudents(object $item)
    {
        return DB::table('students as s')->where('s.university_id', $item->university_id)
            ->when($item->faculty_id, fn ($q) => $q->where('s.faculty_id', $item->faculty_id))
            ->when($item->department_id, fn ($q) => $q->where('s.department_id', $item->department_id))
            ->when($item->academic_year, fn ($q) => $q->where('s.academic_year', $item->academic_year))
            ->whereNotIn('s.id', DB::table('student_fees')->where('fee_item_id', $item->id)->select('student_id'))
            ->get(['s.id', 's.user_id', 's.faculty_id', 's.department_id', 's.academic_year', 's.gpa']);
    }

    /** يحسب مبالغ جميع الطلاب المستهدفين دون حفظ. @return array{rows:array,skipped:int} */
    private function computeAll(object $item, $students): array
    {
        $perCredit = ($item->pricing_mode ?? 'fixed') === 'per_credit';
        $hours = $perCredit ? $this->pricing->hoursMap($students->pluck('id')->map(fn ($v) => (int) $v)->all()) : [];
        $disc = $this->pricing->activeDiscounts($item);
        $rows = [];
        $skipped = 0;
        foreach ($students as $s) {
            $h = (int) ($hours[(int) $s->id] ?? 0);
            $b = $this->pricing->build($item, $s, $h, $disc);
            if (!$b) {
                $skipped++;
                continue;
            }
            $rows[] = ['student' => $s, 'hours' => $b['hours'], 'build' => $b];
        }
        return ['rows' => $rows, 'skipped' => $skipped];
    }

    /** معاينة الإصدار: عدد الطلاب، الإجمالي، الخصومات، توزيع الساعات. */
    public function preview(array $scope, int $id, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $item = $this->items($scope)->where('id', $id)->first();
        if (!$item) {
            return $this->fail($l, 'البند غير موجود.', 'Fee item not found.', 404);
        }
        $students = $this->targetStudents($item);
        $calc = $this->computeAll($item, $students);
        $gross = 0;
        $net = 0;
        $discounted = 0;
        $byHours = [];
        foreach ($calc['rows'] as $r) {
            $gross += $r['build']['gross'];
            $net += $r['build']['net'];
            $discounted += $r['build']['net'] < $r['build']['gross'] ? 1 : 0;
            $k = $r['hours'] === null ? 0 : (int) $r['hours'];
            $byHours[$k] = ($byHours[$k] ?? ['hours' => $k, 'students' => 0, 'amount' => 0]);
            $byHours[$k]['students']++;
            $byHours[$k]['amount'] = $this->pricing->money($r['build']['gross']);
        }
        ksort($byHours);
        return ['success' => true, 'message' => 'OK', 'data' => [
            'targeted' => $students->count(), 'eligible' => count($calc['rows']), 'skipped' => $calc['skipped'],
            'gross' => $this->pricing->money($gross), 'discounts' => $this->pricing->money($gross - $net), 'net' => $this->pricing->money($net),
            'discounted_students' => $discounted, 'by_hours' => array_values($byHours),
            'already_issued' => DB::table('student_fees')->where('fee_item_id', $item->id)->count(), 'currency' => $item->currency,
        ]];
    }

    /** يصدر المستحق لجميع طلاب النطاق المستهدفين الذين ليس لديهم هذا البند، بمبلغ كل طالب (ساعاته + خصوماته). */
    public function issue(array $scope, int $id, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $item = $this->items($scope)->where('id', $id)->first();
        if (!$item) {
            return $this->fail($l, 'البند غير موجود.', 'Fee item not found.', 404);
        }
        $students = $this->targetStudents($item);
        $calc = $this->computeAll($item, $students);
        $now = now();
        $feeIds = [];
        $defaultPlanId = (int) DB::table('fee_plans')->where('fee_item_id', $item->id)->where('active', true)->where('is_default', true)->value('id');
        DB::transaction(function () use ($calc, $item, $now, &$feeIds, $defaultPlanId) {
            foreach ($calc['rows'] as $r) {
                $feeId = (int) DB::table('student_fees')->insertGetId([
                    'fee_item_id' => $item->id, 'student_id' => $r['student']->id, 'amount' => $this->pricing->money($r['build']['net']), 'paid_amount' => 0,
                    'due_on' => $item->due_on, 'due_at' => $item->due_at, 'credit_hours' => $r['hours'], 'status' => 'unpaid', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->pricing->writeLines($feeId, $r['build']['lines']);
                if ($defaultPlanId) {
                    $this->pricing->assignPlan($feeId, $defaultPlanId);   // تُطبَّق الخطة الافتراضية (إن حُدِّدت) تلقائيًا
                }
                $feeIds[] = $feeId;
            }
        });
        foreach ($calc['rows'] as $r) {
            try {
                $off = $r['build']['gross'] - $r['build']['net'];
                $this->notifications->notify((int) $r['student']->user_id, 'fee_issued', 'مصروفات جديدة: ' . $item->name, $this->pricing->money($r['build']['net']) . ' ' . $item->currency . ($off > 0 ? ' (بعد خصم ' . $this->pricing->money($off) . ')' : '') . ($item->due_on ? ' — ' . $item->due_on : ''), '/student/fees', 'normal');
            } catch (\Throwable $e) {
            }
        }
        if ($item->send_email && $feeIds) {
            $this->mailer->issued($feeIds);
        }
        $n = count($feeIds);
        $skip = $calc['skipped'];
        return $this->msg($this->manage($scope, $l), $this->ar($l)
            ? "تم إصدار المصروفات لـ {$n} طالب" . ($skip ? " (تم تخطي {$skip} من الطلاب لعدم وجود مبلغ مستحق عليهم — مثلًا لعدم تسجيل ساعات)" : '') . ($item->send_email ? ' وإرسال إيميل لكل طالب.' : '.')
            : "Issued to {$n} students" . ($skip ? " ({$skip} skipped — nothing to bill, e.g. no registered hours)" : '') . ($item->send_email ? ' and emailed each of them.' : '.'));
    }

    /** إعادة حساب المبالغ غير المسدّدة (إذا غيّر الطالب ساعاته أو أُضيفت خصومات). لا تمسّ المسدّد جزئيًا. */
    public function recalculate(array $scope, int $id, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $item = $this->items($scope)->where('id', $id)->first();
        if (!$item) {
            return $this->fail($l, 'البند غير موجود.', 'Fee item not found.', 404);
        }
        [$count, $changed] = $this->repriceItem($item);
        return $this->msg($this->manage($scope, $l), $this->ar($l) ? "تمت إعادة حساب {$count} من المستحقات غير المسدّدة (تغيّر مبلغ {$changed} منها)." : "Recalculated {$count} unpaid fees ({$changed} changed).");
    }

    /**
     * يعيد حساب المستحقات غير المسدّدة (التي لا دفعة معلّقة أو مؤكَّدة عليها) لبند — جميعها أو لطلاب معيّنين.
     * يستخدم محرك التسعير نفسه (ساعات + خصومات)، فيُطبَّق فعليًا أي خصم مُنح أو سُحب.
     * @param array<int,int>|null $studentIds null = جميع طلاب البند
     * @return array{0:int,1:int} [عدد المستحقات التي فُحصت، عدد التي تغيّر مبلغها]
     */
    private function repriceItem(object $item, ?array $studentIds = null, bool $notify = true): array
    {
        $fees = DB::table('student_fees as f')->join('students as s', 's.id', '=', 'f.student_id')
            ->where('f.fee_item_id', $item->id)->whereIn('f.status', ['unpaid', 'partial'])   // المدفوع جزئيًا يُحسب أيضًا (دون النزول عما دُفع فعلًا)
            ->when($studentIds !== null, fn ($q) => $q->whereIn('f.student_id', $studentIds ?: [0]))
            ->get(['f.id', 'f.amount', 'f.paid_amount', 's.user_id', 's.id as sid', 's.faculty_id', 's.department_id', 's.academic_year', 's.gpa']);
        $hours = ($item->pricing_mode ?? 'fixed') === 'per_credit' ? $this->pricing->hoursMap($fees->pluck('sid')->map(fn ($v) => (int) $v)->all()) : [];
        $disc = $this->pricing->activeDiscounts($item);
        $changed = 0;
        $changedFeeIds = [];
        foreach ($fees as $f) {
            $student = (object) ['id' => $f->sid, 'faculty_id' => $f->faculty_id, 'department_id' => $f->department_id, 'academic_year' => $f->academic_year, 'gpa' => $f->gpa];
            $b = $this->pricing->build($item, $student, (int) ($hours[(int) $f->sid] ?? 0), $disc);
            if (!$b) {
                continue;
            }
            // الصافي الجديد (+ الغرامة الحالية) لا ينزل عما دفعه الطالب فعلًا
            $penalty = $this->cents(DB::table('fee_lines')->where('student_fee_id', $f->id)->where('kind', 'penalty')->sum('amount'));
            if ($b['net'] + $penalty < $this->cents($f->paid_amount)) {
                continue;
            }
            $this->pricing->writeLines((int) $f->id, $b['lines']);
            DB::table('student_fees')->where('id', $f->id)->update(['credit_hours' => $b['hours']]);
            $this->pricing->rebuildAmount((int) $f->id);
            $new = (float) DB::table('student_fees')->where('id', $f->id)->value('amount');
            if (abs($new - (float) $f->amount) > 0.001) {
                $changed++;
                $changedFeeIds[] = (int) $f->id;
                if ($notify) {
                    $off = $b['gross'] - $b['net'];
                    $names = collect($b['lines'])->where('kind', 'discount')->pluck('label')->filter()->implode('، ');
                    $body = $off > 0
                        ? "طُبِّق خصم {$names} على «{$item->name}» (وفّرت " . $this->pricing->money($off) . " {$item->currency}) — المبلغ الجديد " . $this->money($this->cents($new)) . " {$item->currency}"
                        : "تم تحديث مبلغ «{$item->name}» ليصبح " . $this->money($this->cents($new)) . " {$item->currency}";
                    try {
                        $this->notifications->notify((int) $f->user_id, 'fee_issued', $off > 0 ? 'تم تطبيق خصم على مصروفاتك' : 'تم تحديث مبلغ مصروفاتك', $body, '/student/fees', 'normal');
                    } catch (\Throwable $e) {
                    }
                }
            }
        }
        if ($notify && $changedFeeIds && $item->send_email) {
            $this->mailer->repriced($changedFeeIds);
        }
        return [$fees->count(), $changed];
    }

    /** البنود (في نطاق المدير) التي يمكن أن يمسّها هذا الخصم: نوع البند + البنود المحدّدة + كلية الخصم. */
    private function discountItems(array $scope, object $d)
    {
        $ids = $d->item_ids ? array_map('intval', (array) json_decode((string) $d->item_ids, true)) : [];
        return $this->items($scope)
            ->when($d->applies_kind, fn ($q) => $q->where('kind', $d->applies_kind))
            ->when($ids, fn ($q) => $q->whereIn('id', $ids))
            ->when($d->faculty_id, fn ($q) => $q->where('faculty_id', (int) $d->faculty_id))
            ->get();
    }

    /** يعيد حساب غير المسدّد من مستحقات طلاب معيّنين (أو الجميع عند null) في البنود التي يخصّها الخصم. @return array{0:int,1:int} */
    private function repriceForDiscount(array $scope, object $d, ?array $studentIds): array
    {
        $count = 0;
        $changed = 0;
        foreach ($this->discountItems($scope, $d) as $item) {
            [$c, $ch] = $this->repriceItem($item, $studentIds);
            $count += $c;
            $changed += $ch;
        }
        return [$count, $changed];
    }

    /** تطبيق الخصم الآن على المستحقات غير المسدّدة الموجودة (بدلًا من «إعادة الحساب» لكل بند على حدة). */
    public function applyDiscount(array $scope, int $id, string $l): array
    {
        $m = $this->isManager($scope) ? $this->discountsQuery($scope)->where('id', $id)->first() : null;
        if (!$m) {
            return $this->fail($l, 'الخصم غير موجود.', 'Discount not found.', 404);
        }
        [$count, $changed] = $this->repriceForDiscount($scope, $m, null);
        return $this->msg($this->discounts($scope, $l), $this->ar($l)
            ? "طُبِّق الخصم: فُحص {$count} من المستحقات غير المسدّدة وتغيّر مبلغ {$changed} منها. (لا يتغيّر المدفوع جزئيًا أو ما عليه إخطار دفع.)"
            : "Applied: checked {$count} unpaid fees, {$changed} changed. (Partly paid fees or fees with a payment notice are left untouched.)");
    }

    /**
     * يطبّق الخصومات المشروطة (الجميع / المعدل / الفرقة / القسم) تلقائيًا على المستحقات غير المسدّدة، لجميع الجامعات.
     * يُستدعى من `fees:process` (مرة كل ساعة على الأكثر). الخصم اليدوي (manual) يُطبَّق وقت المنح فلا يدخل هنا.
     * يُعاد حساب كل بند مرة واحدة حتى لو خصّه أكثر من خصم (repriceItem يحسب جميع الخصومات الفعّالة للبند).
     * المدفوع جزئيًا لا يُحسب بأقل مما دُفع، وأي مستحق لم يتغيّر مبلغه لا يُمسّ ولا يُرسل عنه إشعار.
     *
     * @return int عدد المستحقات التي تغيّر مبلغها
     */
    public function autoApplyDiscounts(): int
    {
        $discounts = DB::table('fee_discounts')->where('active', true)->where('condition', '!=', 'manual')->get();
        $seen = [];
        $changed = 0;
        foreach ($discounts as $d) {
            $scope = ['role' => 'university', 'universityId' => (int) $d->university_id, 'facultyId' => null];
            try {
                foreach ($this->discountItems($scope, $d) as $item) {
                    if (isset($seen[(int) $item->id])) {
                        continue;
                    }
                    $seen[(int) $item->id] = true;
                    [, $ch] = $this->repriceItem($item);
                    $changed += $ch;
                }
            } catch (\Throwable $e) {
                // تعطّل خصم أو بند واحد لا يوقف بقية الخصومات؛ التفاصيل في سجل الأخطاء.
                report($e);
            }
        }
        return $changed;
    }

    public function deleteItem(array $scope, int $id, string $l): array
    {
        if (!$this->isManager($scope) || !$this->items($scope)->where('id', $id)->exists()) {
            return $this->fail($l, 'البند غير موجود.', 'Fee item not found.', 404);
        }
        $feeIds = DB::table('student_fees')->where('fee_item_id', $id)->pluck('id');
        if (DB::table('fee_payments')->whereIn('student_fee_id', $feeIds)->where('status', 'confirmed')->exists()) {
            return $this->fail($l, 'لا يمكن حذف بند عليه دفعات مؤكَّدة.', 'An item with confirmed payments cannot be deleted.', 409);
        }
        DB::transaction(function () use ($id, $feeIds) {
            DB::table('fee_payments')->whereIn('student_fee_id', $feeIds)->delete();
            DB::table('student_fees')->where('fee_item_id', $id)->delete();
            DB::table('fee_items')->where('id', $id)->delete();
        });
        return $this->msg($this->manage($scope, $l), $this->ar($l) ? 'تم حذف البند.' : 'Item deleted.');
    }

    // ---------------------------------------------------------------- management: ledger + payments

    public function ledger(array $scope, array $f, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $q = $this->ledgerQuery($scope);
        if (!empty($f['status']) && in_array($f['status'], ['unpaid', 'partial', 'paid', 'waived'], true)) {
            $q->where('f.status', $f['status']);
        }
        if (!empty($f['item_id'])) {
            $q->where('f.fee_item_id', (int) $f['item_id']);
        }
        if (!empty($f['overdue'])) {
            $now = gmdate('Y-m-d H:i:s');
            $q->whereIn('f.status', ['unpaid', 'partial'])->where(fn ($w) => $w->where('f.due_at', '<', $now)
                ->orWhere(fn ($x) => $x->whereNull('f.due_at')->whereNotNull('f.due_on')->where('f.due_on', '<', gmdate('Y-m-d'))));
        }
        if (!empty($f['faculty_id']) && $scope['role'] === 'university') {
            $q->where('s.faculty_id', (int) $f['faculty_id']);
        }
        if (!empty($f['department_id'])) {
            $q->where('s.department_id', (int) $f['department_id']);
        }
        if (!empty($f['student_id'])) {
            $q->where('f.student_id', (int) $f['student_id']);
        }
        if (!empty($f['q'])) {
            SearchLike::apply($q, ['u.full_name', 's.student_number'], trim($f['q']));
        }
        $rows = $q->orderByDesc('f.id')->limit(300)->get(array_merge(self::FEE_COLS, ['u.full_name as student_name', 's.student_number']));
        // تُحدَّث الغرامات لحظيًا للمتأخر المعروض (دون انتظار الـ scheduler)
        $this->pricing->applyLateFees($rows->whereIn('status', ['unpaid', 'partial'])->pluck('id')->map(fn ($v) => (int) $v)->all());
        $rows = $q->orderByDesc('f.id')->limit(300)->get(array_merge(self::FEE_COLS, ['u.full_name as student_name', 's.student_number']));
        $pending = DB::table('fee_payments')->whereIn('student_fee_id', $rows->pluck('id'))->where('status', 'pending')->get()->groupBy('student_fee_id');
        $lines = $this->linesMap($rows->pluck('id')->map(fn ($v) => (int) $v)->all(), $l);
        return ['success' => true, 'message' => 'OK', 'data' => $rows->map(fn ($r) => $this->presentFee($r, $l, $lines[(int) $r->id] ?? null) + [
            'student' => ['name' => $r->student_name, 'number' => $r->student_number],
            'pending_payments' => collect($pending->get($r->id, []))->map(fn ($p) => $this->presentPayment($p))->values()->all(),
        ])->values()->all()];
    }

    private function presentPayment(object $p): array
    {
        return [
            'id' => (int) $p->id, 'amount' => (float) $p->amount, 'method' => $p->method, 'reference' => $p->reference, 'note' => $p->note,
            'status' => $p->status, 'receipt_no' => $p->receipt_no, 'decision_note' => $p->decision_note, 'created_at' => $p->created_at,
            'method_id' => !empty($p->method_id) ? (int) $p->method_id : null,
            'has_proof' => !empty($p->proof_path), 'proof_name' => $p->proof_name ?? null, 'proof_mime' => $p->proof_mime ?? null,
        ];
    }

    /** يخزّن صورة/ملف الإيصال في التخزين الخاص (fee_proofs). @return array{path:string,name:string,mime:?string,size:int}|null */
    private function storeProof(?UploadedFile $file, string $l): array
    {
        try {
            $r = $this->uploader->store($file, 'fee_proofs', date('Y-m'), 5120);
        } catch (\RuntimeException $e) {
            return ['error' => $this->fail($l, 'تعذّر رفع صورة الإيصال: ' . $e->getMessage(), 'Could not upload the receipt: ' . $e->getMessage())];
        }
        return ['path' => $r['stored_path'], 'name' => mb_substr((string) $r['original_name'], 0, 255), 'mime' => $r['mime_type'] ?? null, 'size' => (int) $r['size_bytes']];
    }

    /** تسليم ملف إثبات الدفع (للطالب صاحبه أو للإدارة ضمن نطاقها). */
    public function proofFile(array $scope, $paymentId, bool $inline, string $l): array
    {
        $p = DB::table('fee_payments as p')->join('student_fees as f', 'f.id', '=', 'p.student_fee_id')->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')
            ->join('students as s', 's.id', '=', 'p.student_id')
            ->where('p.id', (int) $paymentId)->whereNotNull('p.proof_path')
            ->first(['p.proof_path', 'p.proof_name', 'p.proof_mime', 'p.student_id', 'i.university_id', 's.faculty_id']);
        $allowed = $p && match ($scope['role'] ?? null) {
            'student' => (int) $p->student_id === (int) ($scope['studentId'] ?? 0),
            'university' => (int) $p->university_id === (int) ($scope['universityId'] ?? 0),
            'faculty' => (int) $p->university_id === (int) ($scope['universityId'] ?? 0) && (int) $p->faculty_id === (int) ($scope['facultyId'] ?? 0),
            default => false,
        };
        if (!$allowed) {
            return $this->fail($l, 'الإيصال غير موجود.', 'Receipt image not found.', 404);
        }
        $rel = \App\Support\SafePath::clean((string) $p->proof_path);
        $full = $rel ? FileUploadService::diskDir(dirname($rel)) . '/' . basename($rel) : null;
        if (!$full || !is_file($full)) {
            return $this->fail($l, 'ملف الإيصال غير موجود على الخادم.', 'The receipt file is missing on the server.', 404);
        }
        return ['success' => true, 'path' => $full, 'name' => $p->proof_name ?: basename($full), 'mime' => $p->proof_mime ?: 'application/octet-stream', 'inline' => $inline];
    }

    /** تسجّل الإدارة دفعة مؤكَّدة مباشرة (نقدًا / تحويل استلمته). */
    public function recordPayment(array $scope, $feeId, array $d, string $l, ?UploadedFile $proof = null): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        if (!$this->ledgerQuery($scope)->where('f.id', (int) $feeId)->exists()) {
            return $this->fail($l, 'المستحق غير موجود.', 'Fee not found.', 404);
        }
        if (app(StaffGovernanceService::class)->conflicts($scope, 'payment_confirm', 'student_fee', (int) $feeId)) {
            return $this->fail($l, 'فصل المهام: أنت من أنشأ بطاقة الهوية لهذا المستحق، لذا لا يمكنك تسجيل دفعته. اطلب من موظف آخر تسجيلها.', 'Separation of duties: you issued the ID card for this fee, so you cannot record its payment. Ask another employee.', 403);
        }
        return DB::transaction(function () use ($scope, $feeId, $d, $l, $proof) {
            $f = DB::table('student_fees')->where('id', (int) $feeId)->lockForUpdate()->first();
            if ($f->status === 'waived') {
                return $this->fail($l, 'هذا المستحق مُعفى منه.', 'This fee is waived.', 409);
            }
            $amount = $this->cents($d['amount'] ?? 0);
            $remaining = $this->cents($f->amount) - $this->cents($f->paid_amount);
            if ($amount <= 0 || $amount > $remaining) {
                return $this->fail($l, 'يجب أن يكون المبلغ أكبر من صفر وألا يتجاوز المتبقي (' . $this->money($remaining) . ').', 'The amount must be above zero and not exceed the balance (' . $this->money($remaining) . ').');
            }
            $method = in_array($d['method'] ?? '', self::METHODS, true) ? $d['method'] : 'cash';
            $pf = [];
            if ($proof) {
                $st = $this->storeProof($proof, $l);
                if (isset($st['error'])) {
                    return $st['error'];
                }
                $pf = ['proof_path' => $st['path'], 'proof_name' => $st['name'], 'proof_mime' => $st['mime'], 'proof_size' => $st['size']];
            }
            $id = DB::table('fee_payments')->insertGetId([
                'student_fee_id' => $f->id, 'student_id' => $f->student_id, 'amount' => $this->money($amount),
                'method' => $method, 'reference' => isset($d['reference']) && trim((string) $d['reference']) !== '' ? mb_substr(trim((string) $d['reference']), 0, 120) : null,
                'note' => isset($d['note']) ? mb_substr(trim((string) $d['note']), 0, 2000) : null,
                'status' => 'confirmed', 'recorded_by_user_id' => (int) ($scope['actorUserId'] ?? $scope['userId']), 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ] + $pf);
            $this->stampReceipt($id);
            $this->recompute((int) $f->id);
            app(StaffGovernanceService::class)->recordDuty($scope, 'payment_confirm', 'student_fee', (int) $f->id);
            $this->notifyStudent((int) $f->student_id, 'تم تسجيل دفعة', $this->money($amount) . '', '/student/fees');
            $this->mailer->confirmed((int) $f->id, $this->money($amount));
            return ['success' => true, 'message' => $this->ar($l) ? 'تم تسجيل الدفعة.' : 'Payment recorded.', 'data' => ['payment_id' => $id]];
        });
    }

    private function stampReceipt(int $paymentId): void
    {
        DB::table('fee_payments')->where('id', $paymentId)->update(['receipt_no' => 'RC-' . date('Y') . '-' . str_pad((string) $paymentId, 6, '0', STR_PAD_LEFT)]);
    }

    public function confirm(array $scope, $paymentId, string $l): array
    {
        return $this->decidePayment($scope, $paymentId, true, null, $l);
    }

    public function reject(array $scope, $paymentId, ?string $note, string $l): array
    {
        return $this->decidePayment($scope, $paymentId, false, $note, $l);
    }

    private function decidePayment(array $scope, $paymentId, bool $ok, ?string $note, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;
        if (!$ok && !$note) {
            return $this->fail($l, 'اكتب سبب الرفض.', 'Please give a reason for the rejection.');
        }
        $p0 = DB::table('fee_payments')->where('id', (int) $paymentId)->first();
        if (!$p0 || !$this->ledgerQuery($scope)->where('f.id', $p0->student_fee_id)->exists()) {
            return $this->fail($l, 'الدفعة غير موجودة.', 'Payment not found.', 404);
        }
        if ($ok && app(StaffGovernanceService::class)->conflicts($scope, 'payment_confirm', 'student_fee', (int) $p0->student_fee_id)) {
            return $this->fail($l, 'فصل المهام: أنت من أنشأ بطاقة الهوية لهذا المستحق، لذا لا يمكنك تأكيد دفعته. اطلب من موظف آخر تأكيدها.', 'Separation of duties: you issued the ID card for this fee, so you cannot confirm its payment. Ask another employee.', 403);
        }
        return DB::transaction(function () use ($scope, $paymentId, $ok, $note, $l) {
            $p = DB::table('fee_payments')->where('id', (int) $paymentId)->lockForUpdate()->first();
            if ($p->status !== 'pending') {
                return $this->fail($l, 'تم البتّ في هذه الدفعة بالفعل.', 'This payment was already handled.', 409);
            }
            $f = DB::table('student_fees')->where('id', $p->student_fee_id)->lockForUpdate()->first();
            if ($ok) {
                $remaining = $this->cents($f->amount) - $this->cents($f->paid_amount);
                if ($f->status === 'waived' || $this->cents($p->amount) > $remaining) {
                    return $this->fail($l, 'المبلغ يتجاوز المتبقي من المستحق.', 'The amount exceeds the remaining balance.', 409);
                }
            }
            DB::table('fee_payments')->where('id', $p->id)->update([
                'status' => $ok ? 'confirmed' : 'rejected', 'decision_note' => $note, 'recorded_by_user_id' => (int) ($scope['actorUserId'] ?? $scope['userId']), 'decided_at' => now(), 'updated_at' => now(),
            ]);
            if ($ok) {
                $this->stampReceipt((int) $p->id);
                $this->recompute((int) $f->id);
                app(StaffGovernanceService::class)->recordDuty($scope, 'payment_confirm', 'student_fee', (int) $f->id);
            }
            $this->notifyStudent((int) $p->student_id, $ok ? 'تم تأكيد دفعتك' : 'تم رفض إخطار الدفع', ($note ?: (string) $p->amount), '/student/fees');
            if ($ok) {
                $this->mailer->confirmed((int) $f->id, (float) $p->amount);
            } else {
                $this->mailer->rejected((int) $f->id, (string) $note);
            }
            return ['success' => true, 'message' => $ok ? ($this->ar($l) ? 'تم تأكيد الدفعة.' : 'Payment confirmed.') : ($this->ar($l) ? 'تم رفض الدفعة.' : 'Payment rejected.')];
        });
    }

    public function waive(array $scope, $feeId, ?string $note, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $note = $note !== null ? trim($note) : '';
        if ($note === '') {
            return $this->fail($l, 'اكتب سبب الإعفاء.', 'Please give a reason for the waiver.');
        }
        if (!$this->ledgerQuery($scope)->where('f.id', (int) $feeId)->exists()) {
            return $this->fail($l, 'المستحق غير موجود.', 'Fee not found.', 404);
        }
        DB::transaction(function () use ($feeId, $note) {
            $f = DB::table('student_fees')->where('id', (int) $feeId)->lockForUpdate()->first();
            if ($f && $f->status !== 'paid') {
                DB::table('student_fees')->where('id', $f->id)->update(['status' => 'waived', 'waive_note' => mb_substr($note, 0, 500), 'updated_at' => now()]);
                DB::table('fee_payments')->where('student_fee_id', $f->id)->where('status', 'pending')->update(['status' => 'rejected', 'decision_note' => 'waived', 'decided_at' => now(), 'updated_at' => now()]);
            }
        });
        $this->notifyAdminRequests((int) $feeId);
        return ['success' => true, 'message' => $this->ar($l) ? 'تم الإعفاء.' : 'Fee waived.'];
    }

    // ---------------------------------------------------------------- student

    public function mine(array $scope, string $l): array
    {
        if (($scope['role'] ?? null) !== 'student' || empty($scope['studentId'])) {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        $this->pricing->applyLateFees(DB::table('student_fees')->where('student_id', (int) $scope['studentId'])->whereIn('status', ['unpaid', 'partial'])->pluck('id')->map(fn ($v) => (int) $v)->all());
        $rows = DB::table('student_fees as f')->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')
            ->where('f.student_id', (int) $scope['studentId'])->orderByRaw("f.status in ('paid','waived')")->orderByRaw('coalesce(f.due_at, i.due_at, f.due_on)')
            ->get(self::FEE_COLS);
        $pay = DB::table('fee_payments')->whereIn('student_fee_id', $rows->pluck('id'))->orderByDesc('id')->get()->groupBy('student_fee_id');
        $lines = $this->linesMap($rows->pluck('id')->map(fn ($v) => (int) $v)->all(), $l);
        $methodCache = [];
        $fees = $rows->map(function ($r) use ($pay, $lines, $l, &$methodCache) {
            $key = (string) $r->method_ids . '|' . $r->item_faculty_id . '|' . $r->item_university_id;
            $methodCache[$key] ??= $this->methodsForItem($r);
            return $this->presentFee($r, $l, $lines[(int) $r->id] ?? null) + [
                'payments' => collect($pay->get($r->id, []))->map(fn ($p) => $this->presentPayment($p))->values()->all(),
                'has_pending' => collect($pay->get($r->id, []))->contains(fn ($p) => $p->status === 'pending'),
                'methods' => $methodCache[$key],
            ];
        })->values()->all();
        $open = array_values(array_filter($fees, fn ($f) => in_array($f['status'], ['unpaid', 'partial'], true) && $f['due_at']));
        usort($open, fn ($a, $b) => strcmp($a['due_at'], $b['due_at']));
        $next = null;
        foreach ($open as $f) {
            if (strtotime($f['due_at'] . ' UTC') > time()) {
                $next = ['id' => $f['id'], 'name' => $f['name'], 'due_at' => $f['due_at'], 'balance' => $f['balance'], 'currency' => $f['currency']];
                break;
            }
        }
        $due = array_sum(array_column($fees, 'balance'));
        return ['success' => true, 'message' => 'OK', 'data' => [
            'summary' => [
                'total_due' => round($due, 2), 'paid' => round(array_sum(array_column($fees, 'paid')), 2),
                'overdue' => count(array_filter($fees, fn ($f) => $f['overdue'])), 'penalties' => round(array_sum(array_column($fees, 'penalty')), 2),
                'next_due' => $next, 'server_now' => gmdate('Y-m-d H:i:s'),
            ],
            'fees' => $fees,
        ]];
    }

    /** يرسل الطالب إخطار دفع (مرجع التحويل) — وتؤكده الإدارة. */
    public function notice(array $scope, $feeId, array $d, string $l, ?UploadedFile $proof = null): array
    {
        if (($scope['role'] ?? null) !== 'student' || empty($scope['studentId'])) {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        return DB::transaction(function () use ($scope, $feeId, $d, $l, $proof) {
            $f = DB::table('student_fees')->where('id', (int) $feeId)->where('student_id', $scope['studentId'])->lockForUpdate()->first();
            if (!$f) {
                return $this->fail($l, 'المستحق غير موجود.', 'Fee not found.', 404);
            }
            if (in_array($f->status, ['paid', 'waived'], true)) {
                return $this->fail($l, 'هذا المستحق مسدّد أو مُعفى منه.', 'This fee is already settled.', 409);
            }
            $method = in_array($d['method'] ?? '', self::METHODS, true) ? $d['method'] : 'bank_transfer';
            if ($method === 'cash') {
                return $this->fail($l, 'يتم الدفع النقدي في الخزينة ويسجّله الموظف — لا يوجد إخطار للدفع النقدي. استخدم التحويل وارفع صورة الإيصال.', 'Cash is paid at the cashier and recorded by staff — there is no cash notice. Use a transfer and upload the receipt.');
            }
            $reference = isset($d['reference']) ? trim((string) $d['reference']) : '';
            if ($reference === '') {
                return $this->fail($l, 'اكتب رقم مرجع التحويل أو الإيصال.', 'Enter the transfer or receipt reference.');
            }
            if (self::PROOF_REQUIRED_FOR_NON_CASH && !$proof) {
                return $this->fail($l, 'ارفع صورة إيصال التحويل (صورة أو PDF).', 'Upload the transfer receipt (image or PDF).');
            }
            $methodId = !empty($d['method_id']) ? (int) $d['method_id'] : null;
            $amount = $this->cents($d['amount'] ?? 0);
            $pending = $this->cents(DB::table('fee_payments')->where('student_fee_id', $f->id)->where('status', 'pending')->sum('amount'));
            $remaining = $this->cents($f->amount) - $this->cents($f->paid_amount) - $pending;
            if ($amount <= 0 || $amount > $remaining) {
                return $this->fail($l, 'يجب أن يكون المبلغ أكبر من صفر وألا يتجاوز المتبقي (' . $this->money(max(0, $remaining)) . ').', 'The amount must be above zero and not exceed the balance (' . $this->money(max(0, $remaining)) . ').');
            }
            $st = $this->storeProof($proof, $l);
            if (isset($st['error'])) {
                return $st['error'];
            }
            $id = DB::table('fee_payments')->insertGetId([
                'student_fee_id' => $f->id, 'student_id' => $f->student_id, 'amount' => $this->money($amount),
                'method' => $method, 'method_id' => $methodId, 'reference' => mb_substr($reference, 0, 120),
                'note' => isset($d['note']) ? mb_substr(trim((string) $d['note']), 0, 2000) : null, 'status' => 'pending',
                'proof_path' => $st['path'], 'proof_name' => $st['name'], 'proof_mime' => $st['mime'], 'proof_size' => $st['size'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->notifyManagers($f, (int) $scope['userId'], (int) $scope['facultyId']);
            return ['success' => true, 'message' => $this->ar($l) ? 'تم إرسال إخطار الدفع للمراجعة.' : 'Payment notice sent for review.', 'data' => ['id' => $id]];
        });
    }

    public function cancelNotice(array $scope, $paymentId, string $l): array
    {
        if (($scope['role'] ?? null) !== 'student') {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        $row = DB::table('fee_payments')->where('id', (int) $paymentId)->where('student_id', $scope['studentId'])->where('status', 'pending')->first(['id', 'proof_path']);
        $n = $row ? DB::table('fee_payments')->where('id', $row->id)->where('status', 'pending')->delete() : 0;
        if ($n && !empty($row->proof_path)) {
            $this->uploader->delete((string) $row->proof_path);
        }
        return $n ? ['success' => true, 'message' => $this->ar($l) ? 'تم سحب الإخطار.' : 'Notice withdrawn.'] : $this->fail($l, 'الإخطار غير موجود أو تم البتّ فيه.', 'Notice not found or already handled.', 404);
    }

    // ---------------------------------------------------------------- claim view (للطلبات الإدارية)

    /**
     * مطالبة واحدة بتفاصيلها + طرق الدفع المتاحة + جميع دفعاتها. دون فحص صلاحيات — المستدعي (AdminRequestService) هو المسؤول عن النطاق.
     * @return array{fee:array,methods:array,payments:array}|null
     */
    public function claimView(int $feeId, string $l): ?array
    {
        $r = DB::table('student_fees as f')->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')->where('f.id', $feeId)->first(self::FEE_COLS);
        if (!$r) {
            return null;
        }
        $lines = $this->linesMap([(int) $r->id], $l);
        return [
            'fee' => $this->presentFee($r, $l, $lines[(int) $r->id] ?? null),
            'methods' => $this->methodsForItem($r),
            'payments' => DB::table('fee_payments')->where('student_fee_id', $feeId)->orderByDesc('id')->get()->map(fn ($p) => $this->presentPayment($p))->values()->all(),
        ];
    }

    // ---------------------------------------------------------------- receipt

    public function receipt(array $scope, $paymentId, string $l): array
    {
        $p = DB::table('fee_payments as p')
            ->join('student_fees as f', 'f.id', '=', 'p.student_fee_id')->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')
            ->join('students as s', 's.id', '=', 'p.student_id')->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('p.id', (int) $paymentId)->where('p.status', 'confirmed')
            ->first(['p.*', 'i.name as item_name', 'i.currency', 'i.university_id', 's.faculty_id', 's.student_number', 'u.full_name as student_name', 'f.amount as fee_amount', 'f.paid_amount']);
        $allowed = $p && match ($scope['role'] ?? null) {
            'student' => (int) $p->student_id === (int) ($scope['studentId'] ?? 0),
            'university' => (int) $p->university_id === (int) $scope['universityId'],
            'faculty' => (int) $p->university_id === (int) $scope['universityId'] && (int) $p->faculty_id === (int) $scope['facultyId'],
            default => false,
        };
        if (!$allowed) {
            return $this->fail($l, 'الإيصال غير موجود.', 'Receipt not found.', 404);
        }
        $ar = $this->ar($l);
        $labels = ['cash' => ['نقدي', 'Cash'], 'bank_transfer' => ['تحويل بنكي', 'Bank transfer'], 'instapay' => ['إنستاباي', 'InstaPay'], 'wallet' => ['محفظة إلكترونية', 'E-wallet'], 'card' => ['بطاقة', 'Card'], 'other' => ['أخرى', 'Other']];
        $rows = [
            [$ar ? 'رقم الإيصال' : 'Receipt no.', $p->receipt_no],
            [$ar ? 'الطالب' : 'Student', $p->student_name],
            [$ar ? 'الرقم الجامعي' : 'Student number', $p->student_number],
            [$ar ? 'البند' : 'Item', $p->item_name],
            [$ar ? 'المبلغ المدفوع' : 'Amount paid', number_format((float) $p->amount, 2) . ' ' . $p->currency],
            [$ar ? 'طريقة الدفع' : 'Method', $labels[$p->method][$ar ? 0 : 1] ?? $p->method],
            [$ar ? 'المرجع' : 'Reference', $p->reference ?: '—'],
            [$ar ? 'إجمالي المستحق' : 'Fee total', number_format((float) $p->fee_amount, 2) . ' ' . $p->currency],
            [$ar ? 'إجمالي المدفوع حتى الآن' : 'Total paid to date', number_format((float) $p->paid_amount, 2) . ' ' . $p->currency],
            [$ar ? 'التاريخ' : 'Date', date('Y-m-d', strtotime((string) ($p->decided_at ?: $p->created_at)))],
        ];
        $dir = storage_path('app/tmp');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $path = $dir . '/receipt_' . (int) $p->id . '_' . date('Ymd_His') . '.pdf';
        PdfWriter::writeTable($path, $ar ? 'إيصال سداد' : 'Payment receipt', [$ar ? 'البند' : 'Item', $ar ? 'القيمة' : 'Value'], $rows, $ar);
        return ['success' => true, 'data' => ['path' => $path, 'filename' => $p->receipt_no . '.pdf']];
    }

    // ---------------------------------------------------------------- statement (المطالبة المالية)

    /**
     * بيانات المطالبة المالية الكاملة لمستحق (للعرض/الطباعة/PDF): الجامعة + الطالب + تفصيل المبلغ (أساسي/خصومات بنسبها/غرامة)
     * + جدول الأقساط + آخر موعد سداد + سياسة الغرامة + طرق الدفع + سجل الدفعات. يرى الطالب مطالباته فقط، والإدارة ضمن نطاقها.
     */
    public function statementData(array $scope, $feeId, string $l): array
    {
        $ar = $this->ar($l);
        $role = $scope['role'] ?? null;
        $q = DB::table('student_fees as f')
            ->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')
            ->join('students as s', 's.id', '=', 'f.student_id')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('f.id', (int) $feeId);
        if ($role === 'student') {
            $q->where('f.student_id', (int) ($scope['studentId'] ?? 0));
        } elseif ($this->isManager($scope)) {
            $q->where('i.university_id', (int) $scope['universityId']);
            if ($role === 'faculty') {
                $q->where('s.faculty_id', (int) $scope['facultyId']);
            }
        } else {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $r = $q->first(array_merge(self::FEE_COLS, ['u.full_name as student_name', 's.student_number', 's.academic_year as student_year', 's.faculty_id as student_faculty_id', 's.department_id as student_department_id']));
        if (!$r) {
            return $this->fail($l, 'المستحق غير موجود.', 'Fee not found.', 404);
        }
        $this->pricing->applyLateFees([(int) $r->id]);
        $r = DB::table('student_fees as f')->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')->join('students as s', 's.id', '=', 'f.student_id')->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('f.id', (int) $r->id)
            ->first(array_merge(self::FEE_COLS, ['u.full_name as student_name', 's.student_number', 's.academic_year as student_year', 's.faculty_id as student_faculty_id', 's.department_id as student_department_id']));

        $lines = $this->linesMap([(int) $r->id], $l)[(int) $r->id] ?? [];
        // نسبة كل خصم ونوعه (2% مثلًا) من meta السطر
        $disc = [];
        foreach (DB::table('fee_lines')->where('student_fee_id', (int) $r->id)->where('kind', 'discount')->orderBy('id')->get() as $ln) {
            $m = $ln->meta ? (array) json_decode($ln->meta, true) : [];
            $disc[] = ['type' => $m['type'] ?? null, 'value' => isset($m['value']) ? (float) $m['value'] : null];
        }
        $di = 0;
        foreach ($lines as &$ln) {
            if ($ln['kind'] === 'discount') {
                $d = $disc[$di++] ?? null;
                $ln['basis'] = $d && $d['type'] === 'percent' ? rtrim(rtrim(number_format((float) $d['value'], 2, '.', ''), '0'), '.') . '%' : null;
            }
        }
        unset($ln);

        $fee = $this->presentFee($r, $l, $lines);
        $uni = DB::table('universities')->where('id', (int) $r->item_university_id)->first();
        $fac = $r->student_faculty_id ? DB::table('faculties')->where('id', (int) $r->student_faculty_id)->first(['name_ar', 'name_en']) : null;
        $dep = $r->student_department_id ? DB::table('departments')->where('id', (int) $r->student_department_id)->first(['name_ar', 'name_en']) : null;
        $nm = fn ($o) => $o ? ($ar ? ($o->name_ar ?: $o->name_en) : ($o->name_en ?: $o->name_ar)) : null;

        $logo = null;
        $rel = $uni && $uni->logo_path ? \App\Support\SafePath::clean((string) $uni->logo_path) : null;
        if ($rel) {
            $full = FileUploadService::diskDir(dirname($rel)) . '/' . basename($rel);
            $ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
            if (is_file($full) && filesize($full) < 2 * 1024 * 1024 && in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
                $logo = 'data:image/' . ($ext === 'jpg' ? 'jpeg' : $ext) . ';base64,' . base64_encode((string) file_get_contents($full));
            }
        }

        $payments = DB::table('fee_payments')->where('student_fee_id', (int) $r->id)->where('status', 'confirmed')->orderBy('id')->get()
            ->map(fn ($p) => ['date' => (string) ($p->decided_at ?: $p->created_at), 'amount' => (float) $p->amount, 'method' => $p->method, 'reference' => $p->reference, 'receipt_no' => $p->receipt_no])->values()->all();

        $lastDue = null;
        foreach ($fee['installments'] as $in) {
            if ($in['due_at'] && (!$lastDue || $in['due_at'] > $lastDue)) {
                $lastDue = $in['due_at'];
            }
        }
        $lastDue = $lastDue ?: $fee['due_at'];

        $late = $fee['late_policy'];
        $latePolicy = null;
        if ($late) {
            $v = rtrim(rtrim(number_format((float) $late['value'], 2, '.', ''), '0'), '.');
            $cap = $late['cap'] ? ($ar ? " بحد أقصى {$late['cap']}" : " capped at {$late['cap']}") : '';
            $grace = $late['grace_days'] ? ($ar ? " بعد مهلة {$late['grace_days']} يوم" : " after a {$late['grace_days']}-day grace period") : '';
            $latePolicy = match ($late['type']) {
                'fixed' => $ar ? "غرامة تأخير ثابتة {$v} {$r->currency} مرة واحدة{$grace}{$cap}." : "A fixed late fee of {$v} {$r->currency} applies once{$grace}{$cap}.",
                'percent' => $ar ? "غرامة تأخير {$v}% من المبلغ المتأخر{$grace}{$cap}." : "A late fee of {$v}% of the overdue amount applies{$grace}{$cap}.",
                'per_day' => $ar ? "غرامة تأخير {$v} {$r->currency} عن كل يوم تأخير{$grace}{$cap}." : "A late fee of {$v} {$r->currency} per day late{$grace}{$cap}.",
                'per_week' => $ar ? "غرامة تأخير {$v} {$r->currency} عن كل أسبوع تأخير{$grace}{$cap}." : "A late fee of {$v} {$r->currency} per week late{$grace}{$cap}.",
                default => null,
            };
        }

        return ['success' => true, 'data' => [
            'number' => 'ST-' . date('Y', strtotime((string) $r->created_at) ?: time()) . '-' . str_pad((string) $r->id, 6, '0', STR_PAD_LEFT),
            'issued_at' => (string) $r->created_at, 'generated_at' => gmdate('Y-m-d H:i:s'),
            'university' => ['name' => $uni ? ($ar ? ($uni->official_name_ar ?: $uni->official_name_en) : ($uni->official_name_en ?: $uni->official_name_ar)) : '', 'name_alt' => $uni ? ($ar ? $uni->official_name_en : $uni->official_name_ar) : '',
                'city' => $uni->city ?? null, 'website' => $uni->website ?? null, 'logo' => $logo],
            'student' => ['name' => $r->student_name, 'number' => $r->student_number, 'faculty' => $nm($fac), 'department' => $nm($dep), 'year' => $r->student_year ? (int) $r->student_year : null],
            'fee' => $fee, 'late_policy_text' => $latePolicy, 'last_due_at' => $lastDue,
            'methods' => $this->methodsForItem($r), 'payments' => $payments,
        ]];
    }

    // ---------------------------------------------------------------- payment methods

    private function methodsQuery(array $scope)
    {
        $q = DB::table('fee_methods')->where('university_id', $scope['universityId']);
        return ($scope['role'] ?? null) === 'faculty' ? $q->where(fn ($w) => $w->whereNull('faculty_id')->orWhere('faculty_id', (int) $scope['facultyId'])) : $q;
    }

    private function presentMethod(object $m): array
    {
        return [
            'id' => (int) $m->id, 'kind' => $m->kind, 'label' => $m->label, 'account_name' => $m->account_name, 'account_number' => $m->account_number,
            'instructions' => $m->instructions, 'active' => (bool) $m->active, 'sort_order' => (int) $m->sort_order, 'faculty_id' => $m->faculty_id ? (int) $m->faculty_id : null,
        ];
    }

    /** طرق الدفع التي يراها الطالب لبند (المفعّلة، والخاصة بالبند إن حُدِّدت). */
    private function methodsForItem(object $r): array
    {
        $ids = $r->method_ids ? (array) json_decode($r->method_ids, true) : null;
        $q = DB::table('fee_methods')->where('university_id', $r->item_university_id)->where('active', true)
            ->where(fn ($w) => $w->whereNull('faculty_id')->when($r->item_faculty_id, fn ($x) => $x->orWhere('faculty_id', $r->item_faculty_id)))
            ->orderBy('sort_order')->orderBy('id');
        if ($ids) {
            $q->whereIn('id', $ids);
        }
        return $q->get()->map(fn ($m) => $this->presentMethod($m))->values()->all();
    }

    public function methods(array $scope, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        return ['success' => true, 'message' => 'OK', 'data' => $this->methodsQuery($scope)->orderBy('sort_order')->orderBy('id')->get()->map(fn ($m) => $this->presentMethod($m))->values()->all()];
    }

    public function saveMethod(array $scope, ?int $id, array $d, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $label = trim((string) ($d['label'] ?? ''));
        if ($label === '') {
            return $this->fail($l, 'اكتب اسم طريقة الدفع.', 'Enter the payment method name.');
        }
        $row = [
            'kind' => in_array($d['kind'] ?? 'bank_transfer', self::METHOD_KINDS, true) ? ($d['kind'] ?? 'bank_transfer') : 'other', 'label' => mb_substr($label, 0, 120),
            'account_name' => isset($d['account_name']) && trim((string) $d['account_name']) !== '' ? mb_substr(trim((string) $d['account_name']), 0, 160) : null,
            'account_number' => isset($d['account_number']) && trim((string) $d['account_number']) !== '' ? mb_substr(trim((string) $d['account_number']), 0, 120) : null,
            'instructions' => isset($d['instructions']) && trim((string) $d['instructions']) !== '' ? mb_substr(trim((string) $d['instructions']), 0, 2000) : null,
            'active' => array_key_exists('active', $d) ? (bool) $d['active'] : true, 'sort_order' => (int) ($d['sort_order'] ?? 0), 'updated_at' => now(),
        ];
        if ($id) {
            $m = DB::table('fee_methods')->where('id', $id)->where('university_id', $scope['universityId'])->first();
            if (!$m || ($scope['role'] === 'faculty' && (int) $m->faculty_id !== (int) $scope['facultyId'])) {
                return $this->fail($l, 'طريقة الدفع غير موجودة.', 'Payment method not found.', 404);
            }
            DB::table('fee_methods')->where('id', $id)->update($row);
        } else {
            DB::table('fee_methods')->insert($row + [
                'university_id' => $scope['universityId'], 'faculty_id' => $scope['role'] === 'faculty' ? (int) $scope['facultyId'] : null,
                'created_by_user_id' => (int) ($scope['actorUserId'] ?? $scope['userId']), 'created_at' => now(),
            ]);
        }
        return $this->msg($this->methods($scope, $l), $this->ar($l) ? 'تم حفظ طريقة الدفع.' : 'Payment method saved.');
    }

    public function deleteMethod(array $scope, int $id, string $l): array
    {
        $m = $this->isManager($scope) ? DB::table('fee_methods')->where('id', $id)->where('university_id', $scope['universityId'])->first() : null;
        if (!$m || ($scope['role'] === 'faculty' && (int) $m->faculty_id !== (int) $scope['facultyId'])) {
            return $this->fail($l, 'طريقة الدفع غير موجودة.', 'Payment method not found.', 404);
        }
        DB::table('fee_methods')->where('id', $id)->delete();
        return $this->msg($this->methods($scope, $l), $this->ar($l) ? 'تم حذف طريقة الدفع.' : 'Payment method deleted.');
    }

    // ---------------------------------------------------------------- discounts

    private function discountsQuery(array $scope)
    {
        $q = DB::table('fee_discounts')->where('university_id', $scope['universityId']);
        return $scope['role'] === 'faculty' ? $q->where(fn ($w) => $w->whereNull('faculty_id')->orWhere('faculty_id', (int) $scope['facultyId'])) : $q;
    }

    public function discounts(array $scope, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $rows = $this->discountsQuery($scope)->orderByDesc('id')->get();
        $granted = DB::table('fee_discount_students')->whereIn('discount_id', $rows->pluck('id'))->selectRaw('discount_id, count(*) as n')->groupBy('discount_id')->pluck('n', 'discount_id');
        $dep = DB::table('departments')->whereIn('id', $rows->pluck('department_id')->filter()->unique())->get(['id', 'name_ar', 'name_en'])->keyBy('id');
        $itemIds = $rows->flatMap(fn ($d) => $d->item_ids ? array_map('intval', (array) json_decode((string) $d->item_ids, true)) : [])->unique()->values()->all();
        $itemNames = $itemIds ? DB::table('fee_items')->whereIn('id', $itemIds)->pluck('name', 'id') : collect();
        return ['success' => true, 'message' => 'OK', 'data' => $rows->map(fn ($d) => [
            'item_ids' => $d->item_ids ? array_map('intval', (array) json_decode((string) $d->item_ids, true)) : [],
            'items' => $d->item_ids ? collect((array) json_decode((string) $d->item_ids, true))->map(fn ($iid) => ['id' => (int) $iid, 'name' => $itemNames[(int) $iid] ?? '—'])->values()->all() : [],
            'note' => $d->note,
            'id' => (int) $d->id, 'name' => $d->name, 'type' => $d->type, 'value' => (float) $d->value, 'applies_kind' => $d->applies_kind, 'condition' => $d->condition,
            'condition_value' => $d->condition_value, 'department_id' => $d->department_id ? (int) $d->department_id : null,
            'department_name' => $d->department_id && $dep->get($d->department_id) ? ($this->ar($l) ? ($dep[$d->department_id]->name_ar ?: $dep[$d->department_id]->name_en) : ($dep[$d->department_id]->name_en ?: $dep[$d->department_id]->name_ar)) : null,
            'active' => (bool) $d->active, 'faculty_id' => $d->faculty_id ? (int) $d->faculty_id : null, 'granted' => (int) ($granted[$d->id] ?? 0),
        ])->values()->all()];
    }

    public function saveDiscount(array $scope, ?int $id, array $d, string $l, bool $reprice = true): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $name = trim((string) ($d['name'] ?? ''));
        $type = ($d['type'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
        $value = round((float) ($d['value'] ?? 0), 2);
        if ($name === '') {
            return $this->fail($l, 'اكتب اسم الخصم.', 'Enter the discount name.');
        }
        if ($value <= 0 || ($type === 'percent' && $value > 100)) {
            return $this->fail($l, $type === 'percent' ? 'يجب أن تكون النسبة بين 0 و 100.' : 'يجب أن تكون قيمة الخصم أكبر من صفر.', $type === 'percent' ? 'The percentage must be between 0 and 100.' : 'The discount must be above zero.');
        }
        $cond = in_array($d['condition'] ?? 'none', ['none', 'min_gpa', 'academic_year', 'department', 'manual'], true) ? ($d['condition'] ?? 'none') : 'none';
        $cv = isset($d['condition_value']) && $d['condition_value'] !== '' ? (string) $d['condition_value'] : null;
        $deptId = $cond === 'department' && !empty($d['department_id']) ? (int) $d['department_id'] : null;
        if (in_array($cond, ['min_gpa', 'academic_year'], true) && $cv === null) {
            return $this->fail($l, 'اكتب قيمة الشرط.', 'Enter the condition value.');
        }
        if ($cond === 'min_gpa' && ((float) $cv < 0 || (float) $cv > 5)) {
            return $this->fail($l, 'المعدل بين 0 و 5.', 'GPA must be between 0 and 5.');
        }
        if ($cond === 'academic_year' && ((int) $cv < 1 || (int) $cv > 8)) {
            return $this->fail($l, 'الفرقة بين 1 و 8.', 'Academic year must be between 1 and 8.');
        }
        if ($cond === 'department') {
            $facId = $scope['role'] === 'faculty' ? (int) $scope['facultyId'] : null;
            $ok = $deptId && DB::table('departments as dp')->join('faculties as fc', 'fc.id', '=', 'dp.faculty_id')->where('dp.id', $deptId)
                ->where('fc.university_id', $scope['universityId'])->when($facId, fn ($q) => $q->where('fc.id', $facId))->exists();
            if (!$ok) {
                return $this->fail($l, 'اختر قسمًا صالحًا.', 'Pick a valid department.');
            }
        }
        $itemIds = [];
        foreach ((array) ($d['item_ids'] ?? []) as $iid) {
            $itemIds[(int) $iid] = (int) $iid;
        }
        if ($itemIds) {
            $found = $this->items($scope)->whereIn('id', array_values($itemIds))->get(['id', 'kind']);
            if ($found->count() !== count($itemIds)) {
                return $this->fail($l, 'يوجد في القائمة بند غير صالح.', 'One of the selected fee items is not valid.');
            }
            $kindWanted = in_array($d['applies_kind'] ?? '', self::KINDS, true) ? $d['applies_kind'] : null;
            if ($kindWanted && $found->contains(fn ($i) => $i->kind !== $kindWanted)) {
                return $this->fail($l, 'يوجد بند محدد يختلف نوعه عن «يخص نوع بنود» — اختر «كل الأنواع» أو أزل هذا البند.', 'A selected item is not of the chosen item type — pick "All types" or remove it.');
            }
        }
        $note = trim((string) ($d['note'] ?? ''));
        $row = [
            'item_ids' => $itemIds ? json_encode(array_values($itemIds)) : null, 'note' => $note !== '' ? mb_substr($note, 0, 500) : null,
            'name' => mb_substr($name, 0, 160), 'type' => $type, 'value' => $value,
            'applies_kind' => in_array($d['applies_kind'] ?? '', self::KINDS, true) ? $d['applies_kind'] : null,
            'condition' => $cond, 'condition_value' => in_array($cond, ['min_gpa', 'academic_year'], true) ? $cv : null, 'department_id' => $deptId,
            'active' => array_key_exists('active', $d) ? (bool) $d['active'] : true, 'updated_at' => now(),
        ];
        if ($id) {
            $m = $this->discountsQuery($scope)->where('id', $id)->first();
            if (!$m || ($scope['role'] === 'faculty' && (int) $m->faculty_id !== (int) $scope['facultyId'])) {
                return $this->fail($l, 'الخصم غير موجود.', 'Discount not found.', 404);
            }
            DB::table('fee_discounts')->where('id', $id)->update($row);
        } else {
            DB::table('fee_discounts')->insert($row + [
                'university_id' => $scope['universityId'], 'faculty_id' => $scope['role'] === 'faculty' ? (int) $scope['facultyId'] : null,
                'created_by_user_id' => (int) ($scope['actorUserId'] ?? $scope['userId']), 'created_at' => now(),
            ]);
        }
        return $this->msg($this->discounts($scope, $l), $this->ar($l) ? 'تم حفظ الخصم. سيُطبَّق على ما يصدر بعد الآن — أما المستحقات غير المسدّدة الحالية فاضغط «تطبيق على غير المسدّد» في الخصم.' : 'Discount saved. It applies to fees issued from now on — press "Apply to unpaid" on the discount for existing unpaid fees.');
    }

    public function deleteDiscount(array $scope, int $id, string $l): array
    {
        $m = $this->isManager($scope) ? $this->discountsQuery($scope)->where('id', $id)->first() : null;
        if (!$m || ($scope['role'] === 'faculty' && (int) $m->faculty_id !== (int) $scope['facultyId'])) {
            return $this->fail($l, 'الخصم غير موجود.', 'Discount not found.', 404);
        }
        DB::transaction(function () use ($id) {
            DB::table('fee_discount_students')->where('discount_id', $id)->delete();
            DB::table('fee_discounts')->where('id', $id)->delete();
        });
        return $this->msg($this->discounts($scope, $l), $this->ar($l) ? 'تم حذف الخصم (تحتفظ المستحقات المُصدَرة بمبلغها).' : 'Discount deleted (issued fees keep their amount).');
    }

    private const STUDENT_COLS = ['s.id', 's.student_number', 's.academic_year', 's.gpa', 'u.full_name', 'fc.name_ar as fac_ar', 'fc.name_en as fac_en', 'dp.name_ar as dep_ar', 'dp.name_en as dep_en'];

    /** طلاب الجامعة (أو الكلية لمدير الكلية) مع الاسم والكلية والقسم. */
    private function studentsBase(array $scope)
    {
        return DB::table('students as s')->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id')->leftJoin('departments as dp', 'dp.id', '=', 's.department_id')
            ->where('s.university_id', $scope['universityId'])
            ->when($scope['role'] === 'faculty', fn ($q) => $q->where('s.faculty_id', (int) $scope['facultyId']));
    }

    private function presentStudentRow(object $r, string $l): array
    {
        $nm = fn ($a, $e) => $this->ar($l) ? ($a ?: $e) : ($e ?: $a);
        return [
            'id' => (int) $r->id, 'number' => $r->student_number, 'name' => $r->full_name,
            'faculty' => $nm($r->fac_ar, $r->fac_en), 'department' => $nm($r->dep_ar, $r->dep_en),
            'academic_year' => $r->academic_year !== null ? (int) $r->academic_year : null, 'gpa' => $r->gpa !== null ? (float) $r->gpa : null,
        ];
    }

    /** الطلاب المؤهلون لخصم يدوي (بالاسم + الرقم الجامعي + الكلية/القسم/الفرقة). */
    public function discountStudents(array $scope, int $id, string $l): array
    {
        $m = $this->isManager($scope) ? $this->discountsQuery($scope)->where('id', $id)->first() : null;
        if (!$m) {
            return $this->fail($l, 'الخصم غير موجود.', 'Discount not found.', 404);
        }
        $rows = $this->studentsBase($scope)->join('fee_discount_students as g', 'g.student_id', '=', 's.id')
            ->where('g.discount_id', $id)->orderBy('u.full_name')->limit(500)->get(self::STUDENT_COLS);
        return ['success' => true, 'message' => 'OK', 'data' => $rows->map(fn ($r) => $this->presentStudentRow($r, $l))->values()->all()];
    }

    /** بحث فوري عن طالب بالاسم أو الرقم الجامعي (لمنح خصم يدوي). granted=true إذا كان الطالب حاصلًا على الخصم بالفعل. */
    public function searchStudents(array $scope, string $q, ?int $discountId, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $q = trim(mb_substr($q, 0, 100));
        if ($q === '') {
            return ['success' => true, 'message' => 'OK', 'data' => []];
        }
        $qb = $this->studentsBase($scope);
        SearchLike::apply($qb, ['u.full_name', 's.student_number'], $q);
        $rows = $qb->orderByRaw('(s.student_number = ?) desc', [$q])->orderBy('u.full_name')->limit(15)->get(self::STUDENT_COLS);
        $granted = $discountId && $rows->isNotEmpty()
            ? DB::table('fee_discount_students')->where('discount_id', $discountId)->whereIn('student_id', $rows->pluck('id'))->pluck('student_id')->map(fn ($v) => (int) $v)->flip()->all()
            : [];
        return ['success' => true, 'message' => 'OK', 'data' => $rows->map(fn ($r) => $this->presentStudentRow($r, $l) + ['granted' => isset($granted[(int) $r->id])])->values()->all()];
    }

    /** المستفيدون من الخصم (للخصومات المشروطة): الإجمالي + أول 50 (قابلة للبحث). */
    public function discountEligible(array $scope, int $id, string $q, string $l): array
    {
        $m = $this->isManager($scope) ? $this->discountsQuery($scope)->where('id', $id)->first() : null;
        if (!$m) {
            return $this->fail($l, 'الخصم غير موجود.', 'Discount not found.', 404);
        }
        $qb = $this->studentsBase($scope);
        if ($m->faculty_id) {
            $qb->where('s.faculty_id', (int) $m->faculty_id);
        }
        switch ($m->condition) {
            case 'min_gpa':
                $qb->whereNotNull('s.gpa')->where('s.gpa', '>=', (float) $m->condition_value);
                break;
            case 'academic_year':
                $qb->where('s.academic_year', (int) $m->condition_value);
                break;
            case 'department':
                $qb->where('s.department_id', (int) $m->department_id);
                break;
            case 'manual':
                $qb->whereIn('s.id', DB::table('fee_discount_students')->where('discount_id', $id)->select('student_id'));
                break;
            default:
                break;
        }
        $q = trim(mb_substr($q, 0, 100));
        if ($q !== '') {
            SearchLike::apply($qb, ['u.full_name', 's.student_number'], $q);
        }
        $total = (clone $qb)->count();
        $rows = $qb->orderBy('u.full_name')->limit(50)->get(self::STUDENT_COLS);
        return ['success' => true, 'message' => 'OK', 'data' => ['total' => $total, 'rows' => $rows->map(fn ($r) => $this->presentStudentRow($r, $l))->values()->all()]];
    }

    /** منح خصم يدوي: بأرقام جامعية (مفصولة بفاصلة/سطر) و/أو بمعرّفات طلاب مختارين من البحث. */
    public function grantDiscount(array $scope, int $id, string $numbers, string $l, array $studentIds = []): array
    {
        $m = $this->isManager($scope) ? $this->discountsQuery($scope)->where('id', $id)->first() : null;
        if (!$m) {
            return $this->fail($l, 'الخصم غير موجود.', 'Discount not found.', 404);
        }
        if ($m->condition !== 'manual') {
            return $this->fail($l, 'هذا الخصم ليس يدويًا.', 'This discount is not manual.');
        }
        $list = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;،]+/u', $numbers) ?: []))));
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds))));
        if (!$list && !$ids) {
            return $this->fail($l, 'اختر طالبًا أو اكتب رقمًا جامعيًا واحدًا على الأقل.', 'Pick a student or enter at least one student number.');
        }
        $scoped = fn () => DB::table('students')->where('university_id', $scope['universityId'])
            ->when($scope['role'] === 'faculty', fn ($q) => $q->where('faculty_id', (int) $scope['facultyId']))
            ->when($m->faculty_id, fn ($q) => $q->where('faculty_id', (int) $m->faculty_id));
        $students = collect();
        if ($list) {
            $students = $students->merge($scoped()->whereIn('student_number', array_slice($list, 0, 500))->get(['id', 'student_number']));
        }
        if ($ids) {
            $students = $students->merge($scoped()->whereIn('id', array_slice($ids, 0, 500))->get(['id', 'student_number']));
        }
        $students = $students->unique('id')->values();
        foreach ($students as $s) {
            DB::table('fee_discount_students')->insertOrIgnore(['discount_id' => $id, 'student_id' => $s->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        [, $changed] = $students->isNotEmpty() ? $this->repriceForDiscount($scope, $m, $students->pluck('id')->map(fn ($v) => (int) $v)->all()) : [0, 0];
        $missing = array_values(array_diff($list, $students->pluck('student_number')->all()));
        return $this->msg($this->discountStudents($scope, $id, $l), $this->ar($l)
            ? 'تم منح الخصم لـ ' . $students->count() . ' طالب' . ($changed ? " — وتم تحديث مبلغ {$changed} من المستحقات غير المسدّدة" : '') . ($missing ? ' — أرقام لم يتم العثور عليها: ' . implode(', ', array_slice($missing, 0, 10)) : '') . '.'
            : 'Granted to ' . $students->count() . ' students' . ($changed ? " — {$changed} unpaid fee(s) updated" : '') . ($missing ? ' — not found: ' . implode(', ', array_slice($missing, 0, 10)) : '') . '.');
    }

    public function revokeDiscount(array $scope, int $id, int $studentId, string $l): array
    {
        $m = $this->isManager($scope) ? $this->discountsQuery($scope)->where('id', $id)->first() : null;
        if (!$m) {
            return $this->fail($l, 'الخصم غير موجود.', 'Discount not found.', 404);
        }
        DB::table('fee_discount_students')->where('discount_id', $id)->where('student_id', $studentId)->delete();
        [, $changed] = $this->repriceForDiscount($scope, $m, [$studentId]);
        return $this->msg($this->discountStudents($scope, $id, $l), $this->ar($l)
            ? 'تم سحب الخصم من الطالب' . ($changed ? " — وتم تحديث مبلغ {$changed} من المستحقات غير المسدّدة." : '.')
            : 'Discount removed from the student' . ($changed ? " — {$changed} unpaid fee(s) updated." : '.'));
    }

    // ---------------------------------------------------------------- student file: discounts from the students board

    /** صف الطالب (في نطاق المدير) لتقييم الخصومات. */
    private function scopedStudent(array $scope, int $studentId): ?object
    {
        return $this->studentsBase($scope)->where('s.id', $studentId)
            ->first(array_merge(self::STUDENT_COLS, ['s.faculty_id', 's.department_id']));
    }

    /** هل الطالب مستحق لهذا الخصم (بالشرط أو بالمنح اليدوي)؟ */
    private function discountQualifies(object $d, object $student, bool $granted): bool
    {
        if ($d->faculty_id && (int) $d->faculty_id !== (int) $student->faculty_id) {
            return false;
        }
        return match ($d->condition) {
            'none' => true,
            'min_gpa' => $student->gpa !== null && (float) $student->gpa >= (float) $d->condition_value,
            'academic_year' => $student->academic_year !== null && (int) $student->academic_year === (int) $d->condition_value,
            'department' => $d->department_id && (int) $student->department_id === (int) $d->department_id,
            'manual' => $granted,
            default => false,
        };
    }

    /**
     * خصومات الطالب: ما حصل عليه فعلًا (مشروطًا أو يدويًا) + الخصومات اليدوية المتاح منحها له.
     * تُعرض في ملف الطالب وفي نافذة «خصم» في لوحة الطلاب.
     */
    public function studentDiscounts(array $scope, int $studentId, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $student = $this->scopedStudent($scope, $studentId);
        if (!$student) {
            return $this->fail($l, 'الطالب غير موجود في نطاقك.', 'Student not found in your scope.', 404);
        }
        $all = $this->discounts($scope, $l)['data'] ?? [];
        $grantedSet = DB::table('fee_discount_students')->where('student_id', $studentId)->pluck('discount_id')->map(fn ($v) => (int) $v)->flip()->all();
        $applied = [];
        $available = [];
        foreach ($all as $d) {
            $row = (object) ['faculty_id' => $d['faculty_id'], 'condition' => $d['condition'], 'condition_value' => $d['condition_value'], 'department_id' => $d['department_id']];
            $granted = isset($grantedSet[$d['id']]);
            $qualifies = $this->discountQualifies($row, $student, $granted);
            $d['granted'] = $granted;
            $d['qualifies'] = $qualifies;
            if ($qualifies) {
                $applied[] = $d;
            } elseif ($d['condition'] === 'manual' && $d['active']) {
                $available[] = $d;
            }
        }
        return ['success' => true, 'message' => 'OK', 'data' => [
            'student' => $this->presentStudentRow($student, $l),
            'applied' => $applied,
            'available' => $available,
            'items' => $this->items($scope)->orderByDesc('id')->get(['id', 'name', 'kind'])->map(fn ($i) => ['id' => (int) $i->id, 'name' => $i->name, 'kind' => $i->kind])->values()->all(),
        ]];
    }

    /**
     * منح خصم لطالب مباشرة من لوحة الطلاب: إما خصم يدوي موجود (discount_id)، أو خصم جديد مخصّص لهذا الطالب
     * (الاسم/النوع/القيمة/النوع أو البنود/السبب) يُنشأ يدويًا ويُمنح للطالب في الخطوة نفسها. ثم يُعاد حساب مستحقاته غير المسدّدة.
     */
    public function grantStudentDiscount(array $scope, int $studentId, array $d, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $student = $this->scopedStudent($scope, $studentId);
        if (!$student) {
            return $this->fail($l, 'الطالب غير موجود في نطاقك.', 'Student not found in your scope.', 404);
        }
        $discountId = (int) ($d['discount_id'] ?? 0);
        if ($discountId > 0) {
            $m = $this->discountsQuery($scope)->where('id', $discountId)->first();
            if (!$m) {
                return $this->fail($l, 'الخصم غير موجود.', 'Discount not found.', 404);
            }
            if ($m->condition !== 'manual') {
                return $this->fail($l, 'هذا خصم مشروط (غير يدوي) — يُطبَّق تلقائيًا على من يحقق الشرط.', 'This discount is rule-based; it applies automatically to qualifying students.');
            }
            if ($m->faculty_id && (int) $m->faculty_id !== (int) $student->faculty_id) {
                return $this->fail($l, 'هذا الخصم خاص بكلية أخرى.', 'This discount belongs to another faculty.');
            }
        } else {
            $made = $this->saveDiscount($scope, null, array_merge($d, ['condition' => 'manual', 'active' => true]), $l);
            if (!$made['success']) {
                return $made;
            }
            $discountId = (int) DB::table('fee_discounts')->where('university_id', $scope['universityId'])->where('created_by_user_id', (int) ($scope['actorUserId'] ?? $scope['userId']))->max('id');
        }
        $res = $this->grantDiscount($scope, $discountId, '', $l, [$studentId]);
        if (!$res['success']) {
            return $res;
        }
        return $this->msg($this->studentDiscounts($scope, $studentId, $l), $res['message']);
    }

    public function revokeStudentDiscount(array $scope, int $studentId, int $discountId, string $l): array
    {
        if (!$this->isManager($scope) || !$this->scopedStudent($scope, $studentId)) {
            return $this->fail($l, 'الطالب غير موجود في نطاقك.', 'Student not found in your scope.', 404);
        }
        $res = $this->revokeDiscount($scope, $discountId, $studentId, $l);
        if (!$res['success']) {
            return $res;
        }
        return $this->msg($this->studentDiscounts($scope, $studentId, $l), $res['message']);
    }

    // ---------------------------------------------------------------- notifications

    private function notifyStudent(int $studentId, string $title, ?string $body, string $link): void
    {
        try {
            $uid = (int) DB::table('students')->where('id', $studentId)->value('user_id');
            $this->notifications->notify($uid, 'fee_payment', $title, $body, $link, 'normal');
        } catch (\Throwable $e) {
        }
    }

    private function notifyManagers(object $fee, int $studentUserId, int $studentFacultyId): void
    {
        try {
            $item = DB::table('fee_items')->where('id', $fee->fee_item_id)->first();
            $name = (string) DB::table('users')->where('id', $studentUserId)->value('full_name');
            $targets = [];
            if ($uid = DB::table('universities')->where('id', $item->university_id)->value('user_id')) {
                $targets[(int) $uid] = '/university/fees';
            }
            $fid = $item->faculty_id ?: $studentFacultyId;
            if ($fid && ($fu = DB::table('faculties')->where('id', $fid)->value('user_id'))) {
                $targets[(int) $fu] = '/faculty/fees';
            }
            foreach ($targets as $uid => $link) {
                $this->notifications->notify($uid, 'fee_notice', 'إخطار دفع جديد', "الطالب {$name} — {$item->name}", $link, 'normal');
            }
        } catch (\Throwable $e) {
        }
    }
}
