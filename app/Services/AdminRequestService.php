<?php

namespace App\Services;

use App\Support\SearchLike;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * الطلبات الإدارية (إثبات قيد / بيان درجات / إفادة / موقف تجنيدي / حسن سير وسلوك / إخلاء طرف).
 *
 * الدورة الكاملة:
 *   1) الطالب يقدّم الطلب (نوع + عدد النسخ + لغة المستند + الجهة الموجّه لها)
 *   2) لو المستند برسوم → بتنزل له مطالبة (student_fees بمصدر admin_req) بنفس نظام المصاريف: طرق الدفع، رفع صورة الإيصال،
 *      تأكيد الإدارة، إيصال رسمي. الحالة awaiting_payment. لو ما اتدفعتش في المهلة الطلب بيتلغي لوحده (expired) والمطالبة بتتعفى.
 *   3) أول ما الدفع يتأكّد (أو المطالبة تتعفى) الطلب بيبقى pending ويروح للكلية ثم الجامعة حسب مسار الموافقة المحدّد للنوع
 *      (faculty | university | faculty_university) ومعاه مهلة إنجاز (SLA).
 *   4) الاعتماد = إصدار: رقم مستند + كود تحقق (QR) + نسخة ثابتة من بيانات الطالب وقت الإصدار + تاريخ انتهاء صلاحية.
 *      الطالب يحمّل PDF رسمي (لوجو + ختم + توقيعات + علامة مائية + QR) وأي جهة تتحقق منه من صفحة /verify-document.
 *   5) الرفض بعد الدفع → استرداد مستحق (refund_status = due) لحد ما الإدارة تسجّله. والإدارة تقدر تبطل أي مستند صادر (revoke).
 *
 * `$scope` هو نفس مصفوفة AdminRequestApiController::scope().
 */
class AdminRequestService
{
    /** إعدادات افتراضية لكل نوع — بتتغيّر لكل جامعة من admin_request_types. */
    public const DEFAULTS = [
        'enrollment_certificate' => [
            'prefix' => 'EC', 'wet_stamp' => false, 'icon' => 'file-check', 'price' => 50, 'approval' => 'faculty', 'validity_days' => 90, 'processing_days' => 2, 'payment_days' => 3, 'max_copies' => 3, 'requires_purpose' => false,
            'ar' => 'إثبات قيد', 'en' => 'Enrollment certificate',
            'desc_ar' => 'يثبت أن الطالب مقيّد بالجامعة حاليًا مع الكلية والقسم والفرقة والعام الدراسي.',
            'desc_en' => 'Confirms the student is currently enrolled, with faculty, department, year and academic year.',
        ],
        'transcript' => [
            'prefix' => 'TR', 'wet_stamp' => true, 'icon' => 'file-text', 'price' => 100, 'approval' => 'faculty_university', 'validity_days' => 180, 'processing_days' => 5, 'payment_days' => 3, 'max_copies' => 3, 'requires_purpose' => false,
            'ar' => 'بيان درجات', 'en' => 'Grade statement',
            'desc_ar' => 'كل المواد المعتمدة بالفصول والتقديرات والمعدل الفصلي والتراكمي والساعات المنجزة.',
            'desc_en' => 'All published course results by term, with term and cumulative GPA and earned hours.',
        ],
        'statement' => [
            'prefix' => 'ST', 'wet_stamp' => true, 'icon' => 'mail', 'price' => 30, 'approval' => 'faculty', 'validity_days' => 90, 'processing_days' => 2, 'payment_days' => 3, 'max_copies' => 3, 'requires_purpose' => true,
            'ar' => 'إفادة', 'en' => 'Statement letter',
            'desc_ar' => 'خطاب رسمي موجّه لجهة محددة (سفارة، شركة، بنك...) يفيد بقيد الطالب.',
            'desc_en' => 'An official letter addressed to a specific party (embassy, company, bank…) confirming enrollment.',
        ],
        'military_deferment' => [
            'prefix' => 'MD', 'wet_stamp' => true, 'icon' => 'shield', 'price' => 30, 'approval' => 'faculty', 'validity_days' => 90, 'processing_days' => 2, 'payment_days' => 3, 'max_copies' => 3, 'requires_purpose' => false,
            'ar' => 'إفادة للتجنيد', 'en' => 'Military service letter',
            'desc_ar' => 'إفادة لمكتب التجنيد بقيد الطالب وفترة الدراسة وموعد التخرج المتوقع.',
            'desc_en' => 'A letter for the recruitment office with the enrollment status, study period and expected graduation.',
        ],
        'good_conduct' => [
            'prefix' => 'GC', 'wet_stamp' => true, 'icon' => 'award', 'price' => 40, 'approval' => 'faculty_university', 'validity_days' => 90, 'processing_days' => 3, 'payment_days' => 3, 'max_copies' => 3, 'requires_purpose' => false,
            'ar' => 'حسن سير وسلوك', 'en' => 'Good conduct certificate',
            'desc_ar' => 'شهادة بحسن سير وسلوك الطالب أثناء فترة دراسته بالجامعة.',
            'desc_en' => 'A certificate of good standing and conduct during the student\'s time at the university.',
        ],
        'clearance' => [
            'prefix' => 'CL', 'wet_stamp' => true, 'icon' => 'check-circle', 'price' => 50, 'approval' => 'faculty_university', 'validity_days' => 30, 'processing_days' => 3, 'payment_days' => 3, 'max_copies' => 1, 'requires_purpose' => false,
            'ar' => 'إخلاء طرف', 'en' => 'Clearance certificate',
            'desc_ar' => 'براءة ذمة مالية: يثبت عدم وجود مستحقات مالية على الطالب وقت الإصدار.',
            'desc_en' => 'A financial clearance: confirms the student has no outstanding fees at the time of issue.',
        ],
    ];

    public const APPROVALS = ['faculty', 'university', 'faculty_university'];
    public const LANGS = ['ar', 'en', 'both'];

    /** @var array<string,string> */
    public const TYPES = ['enrollment_certificate', 'transcript', 'statement', 'military_deferment', 'good_conduct', 'clearance'];

    public function __construct(
        private NotificationService $notifications,
        private GradingService $grading,
        private AuditLogService $auditLog,
        private FeeService $fees,
        private FeePricingService $pricing,
        private FeeMailer $mailer,
        private AdminRequestDocumentService $docs
    ) {
    }

    // ================================================================ helpers

    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function t(string $l, string $ar, string $en): string
    {
        return $this->ar($l) ? $ar : $en;
    }

    private function fail(string $l, string $ar, string $en, int $code = 422): array
    {
        return ['success' => false, 'message' => $this->t($l, $ar, $en), 'code' => $code];
    }

    private function baseUrl(): string
    {
        return rtrim((string) (config('app.frontend_url') ?: config('app.url', 'http://localhost')), '/');
    }

    public function typeLabel(string $type, string $l): string
    {
        $d = self::DEFAULTS[$type] ?? null;
        return $d ? $d[$this->ar($l) ? 'ar' : 'en'] : $type;
    }

    /** إعدادات كل الأنواع للجامعة (الافتراضي + اللي اتعدّل). @return array<string,array> */
    public function typeConfig(int $universityId): array
    {
        $rows = DB::table('admin_request_types')->where('university_id', $universityId)->get()->keyBy('type_key');
        $out = [];
        foreach (self::DEFAULTS as $key => $d) {
            $r = $rows->get($key);
            $out[$key] = [
                'key' => $key, 'prefix' => $d['prefix'], 'icon' => $d['icon'], 'name_ar' => $d['ar'], 'name_en' => $d['en'], 'desc_ar' => $d['desc_ar'], 'desc_en' => $d['desc_en'],
                'configured' => (bool) $r,
                'enabled' => $r ? (bool) $r->enabled : true,
                'price' => $r ? (float) $r->price : (float) $d['price'],
                'currency' => $r ? (string) $r->currency : 'EGP',
                'approval' => $r ? (string) $r->approval : $d['approval'],
                'validity_days' => $r ? ($r->validity_days !== null ? (int) $r->validity_days : null) : $d['validity_days'],
                'processing_days' => $r ? (int) $r->processing_days : $d['processing_days'],
                'payment_days' => $r ? (int) $r->payment_days : $d['payment_days'],
                'max_copies' => $r ? (int) $r->max_copies : $d['max_copies'],
                'requires_purpose' => $r ? (bool) $r->requires_purpose : $d['requires_purpose'],
                // يحتاج ختم فعلي (مكان مخصّص له على المستند). null في الجدول = الافتراضي بتاع النوع.
                'wet_stamp' => ($r && isset($r->wet_stamp) && $r->wet_stamp !== null) ? (bool) $r->wet_stamp : (bool) ($d['wet_stamp'] ?? false),
            ];
        }
        return $out;
    }

    private function studentRow(int $studentId): ?object
    {
        return DB::table('students as s')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('student_personal_data as p', 'p.student_id', '=', 's.id')
            ->where('s.id', $studentId)
            ->first(['s.*', 'u.full_name', 'u.name_ar', 'u.name_en', 'p.gender', 'p.national_id', 'p.birth_date', 'p.birth_place', 'p.nationality']);
    }

    private function event(int $requestId, $userId, string $role, string $action, ?string $note): void
    {
        DB::table('admin_request_events')->insert(['request_id' => $requestId, 'user_id' => $userId, 'role' => $role, 'action' => $action, 'note' => $note, 'created_at' => now()]);
    }

    private function notify($userId, string $type, string $title, ?string $body, string $link, string $priority = 'normal'): void
    {
        try {
            if ($userId) {
                $this->notifications->notify((int) $userId, $type, $title, $body, $link, $priority);
            }
        } catch (\Throwable $e) {
            // الإشعارات ما تكسرش الطلب
        }
    }

    private function studentUserId(int $studentId): ?int
    {
        $v = DB::table('students')->where('id', $studentId)->value('user_id');
        return $v ? (int) $v : null;
    }

    private function stageFor(array $cfg, ?int $facultyId): string
    {
        return ($cfg['approval'] === 'university' || !$facultyId) ? 'university' : 'faculty';
    }

    // ================================================================ catalog / settings

    /**
     * كتالوج المستندات. الطالب: المفعّل بس + هل هو مؤهَّل ليه ولو لأ السبب. الجامعة: كل الأنواع بإعداداتها. الكلية: المفعّل (للعرض).
     */
    public function catalog(array $scope, string $l): array
    {
        $role = $scope['role'] ?? null;
        if (!in_array($role, ['student', 'faculty', 'university'], true)) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $cfg = $this->typeConfig((int) $scope['universityId']);
        $student = $role === 'student' ? $this->studentRow((int) $scope['studentId']) : null;
        $open = $role === 'student'
            ? DB::table('admin_requests')->where('student_id', $scope['studentId'])->whereIn('status', ['awaiting_payment', 'pending'])->get(['type', 'purpose'])
            : collect();
        $out = [];
        foreach ($cfg as $key => $c) {
            if ($role !== 'university' && !$c['enabled']) {
                continue;
            }
            $row = $c + ['name' => $c[$this->ar($l) ? 'name_ar' : 'name_en'], 'desc' => $c[$this->ar($l) ? 'desc_ar' : 'desc_en']];
            if ($student) {
                $reason = $this->eligibility($student, $key, $c, $l);
                $dupe = $open->contains(fn ($o) => $o->type === $key && $key !== 'statement');
                $row['eligible'] = $reason === null && !$dupe;
                $row['reason'] = $reason ?: ($dupe ? $this->t($l, 'لديك طلب مفتوح من نفس النوع.', 'You already have an open request of this type.') : null);
            }
            $out[] = $row;
        }
        return ['success' => true, 'message' => 'OK', 'data' => $out];
    }

    public function saveType(array $scope, string $key, array $d, string $l): array
    {
        if (($scope['role'] ?? null) !== 'university') {
            return $this->fail($l, 'للجامعة فقط.', 'University only.', 403);
        }
        if (!isset(self::DEFAULTS[$key])) {
            return $this->fail($l, 'نوع غير صالح.', 'Invalid type.', 404);
        }
        $cur = $this->typeConfig((int) $scope['universityId'])[$key];
        $price = array_key_exists('price', $d) ? round((float) $d['price'], 2) : $cur['price'];
        if ($price < 0 || $price > 100000) {
            return $this->fail($l, 'السعر غير صحيح.', 'Invalid price.');
        }
        $approval = $d['approval'] ?? $cur['approval'];
        if (!in_array($approval, self::APPROVALS, true)) {
            return $this->fail($l, 'مسار الموافقة غير صالح.', 'Invalid approval path.');
        }
        $validity = array_key_exists('validity_days', $d) ? ($d['validity_days'] === null || $d['validity_days'] === '' ? null : (int) $d['validity_days']) : $cur['validity_days'];
        if ($validity !== null && ($validity < 1 || $validity > 3650)) {
            return $this->fail($l, 'مدة الصلاحية بين 1 و 3650 يومًا (أو اتركها فارغة = بدون انتهاء).', 'Validity must be 1–3650 days (or empty for no expiry).');
        }
        $proc = (int) ($d['processing_days'] ?? $cur['processing_days']);
        $payd = (int) ($d['payment_days'] ?? $cur['payment_days']);
        $maxc = (int) ($d['max_copies'] ?? $cur['max_copies']);
        if ($proc < 1 || $proc > 60 || $payd < 1 || $payd > 30 || $maxc < 1 || $maxc > 10) {
            return $this->fail($l, 'راجع المهل وعدد النسخ (مهلة الإنجاز 1–60، مهلة السداد 1–30، النسخ 1–10).', 'Check the deadlines and copies (processing 1–60, payment 1–30, copies 1–10).');
        }
        $row = [
            'enabled' => array_key_exists('enabled', $d) ? (bool) $d['enabled'] : $cur['enabled'],
            'price' => $price, 'currency' => 'EGP', 'approval' => $approval, 'validity_days' => $validity,
            'processing_days' => $proc, 'payment_days' => $payd, 'max_copies' => $maxc,
            'requires_purpose' => array_key_exists('requires_purpose', $d) ? (bool) $d['requires_purpose'] : $cur['requires_purpose'],
            'updated_by_user_id' => $scope['userId'], 'updated_at' => now(),
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('admin_request_types', 'wet_stamp')) {
            $row['wet_stamp'] = array_key_exists('wet_stamp', $d) ? (bool) $d['wet_stamp'] : $cur['wet_stamp'];
        }
        $exists = DB::table('admin_request_types')->where('university_id', $scope['universityId'])->where('type_key', $key)->exists();
        if ($exists) {
            DB::table('admin_request_types')->where('university_id', $scope['universityId'])->where('type_key', $key)->update($row);
        } else {
            DB::table('admin_request_types')->insert($row + ['university_id' => $scope['universityId'], 'type_key' => $key, 'created_at' => now()]);
        }
        $this->auditLog->record($scope['userId'], 'admin_request.type_saved', 'AdminRequestType', $key, ['price' => $cur['price'], 'enabled' => $cur['enabled']], ['price' => $price, 'enabled' => $row['enabled']]);
        return ['success' => true, 'message' => $this->t($l, 'تم حفظ إعدادات المستند.', 'Document settings saved.'), 'data' => $this->typeConfig((int) $scope['universityId'])[$key]];
    }

    /** null = مؤهَّل، وإلا سبب الرفض. */
    private function eligibility(object $student, string $type, array $cfg, string $l): ?string
    {
        if (!$student->university_id) {
            return $this->t($l, 'حسابك غير مرتبط بجامعة.', 'Your account is not linked to a university.');
        }
        if ($type === 'military_deferment' && ($student->gender ?? null) === 'female') {
            return $this->t($l, 'هذا المستند متاح للطلاب الذكور فقط.', 'This document is available to male students only.');
        }
        if ($type === 'transcript') {
            $has = DB::table('course_final_grades')->where('student_id', $student->id)->where('status', 'published')->exists();
            if (!$has) {
                return $this->t($l, 'لا توجد درجات معتمدة بعد لإصدار بيان درجات.', 'There are no published grades yet to issue a grade statement.');
            }
        }
        if ($type === 'clearance') {
            $owed = DB::table('student_fees')->where('student_id', $student->id)->whereIn('status', ['unpaid', 'partial'])
                ->whereNotIn('fee_item_id', DB::table('fee_items')->where('source', 'admin_req')->select('id'))->count();
            if ($owed > 0) {
                return $this->t($l, "عليك {$owed} مستحقات مالية غير مسدّدة. سدّدها من صفحة المصاريف ثم اطلب إخلاء الطرف.", "You have {$owed} unpaid fee(s). Settle them from the Fees page, then request clearance.");
            }
        }
        return null;
    }

    // ================================================================ query / present

    /** الطلبات اللي الطرف ده يشوفها. */
    private function visible(array $scope)
    {
        $q = DB::table('admin_requests as r')
            ->join('students as s', 's.id', '=', 'r.student_id')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->where('r.university_id', $scope['universityId']);
        return match ($scope['role']) {
            'student' => $q->where('r.student_id', (int) $scope['studentId']),
            'faculty' => $q->where('r.faculty_id', (int) $scope['facultyId']),
            'university' => $q,
            default => $q->whereRaw('1 = 0'),
        };
    }

    private function cols($q)
    {
        return $q->select('r.*', 'u.full_name as student_name', 's.student_number', 's.faculty_id as s_faculty_id');
    }

    private function docState(object $r): ?string
    {
        if ($r->status !== 'approved') {
            return null;
        }
        if (!empty($r->revoked_at)) {
            return 'revoked';
        }
        if (!empty($r->valid_until) && $r->valid_until < date('Y-m-d')) {
            return 'expired';
        }
        return 'valid';
    }

    /** مرحلة الطلب للواجهة: payment | payment_review | faculty | university | issued | revoked | rejected | cancelled | expired. */
    private function phase(object $r, bool $hasPendingPay): string
    {
        return match ($r->status) {
            'awaiting_payment' => $hasPendingPay ? 'payment_review' : 'payment',
            'pending' => $r->stage === 'faculty' ? 'faculty' : 'university',
            'approved' => !empty($r->revoked_at) ? 'revoked' : 'issued',
            default => (string) $r->status,
        };
    }

    /** @param \Illuminate\Support\Collection $rows */
    private function present($rows, array $scope, string $l, bool $withEvents): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $role = $scope['role'];
        $ids = $rows->pluck('id')->all();
        $feeIds = $rows->pluck('student_fee_id')->filter()->map(fn ($v) => (int) $v)->all();
        $facIds = $rows->pluck('s_faculty_id')->filter()->unique()->all();
        $facNames = $facIds ? DB::table('faculties')->whereIn('id', $facIds)->get(['id', 'name_ar', 'name_en'])->keyBy('id') : collect();
        $feeRows = $feeIds ? DB::table('student_fees as f')->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')->whereIn('f.id', $feeIds)
            ->get(['f.id', 'f.amount', 'f.paid_amount', 'f.status', 'f.waive_note', 'i.currency'])->keyBy('id') : collect();
        $pays = $feeIds ? DB::table('fee_payments')->whereIn('student_fee_id', $feeIds)->orderByDesc('id')->get()->groupBy('student_fee_id') : collect();
        $events = $withEvents
            ? DB::table('admin_request_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')->whereIn('e.request_id', $ids)->orderBy('e.id')
                ->get(['e.request_id', 'e.role', 'e.action', 'e.note', 'e.created_at', 'u.full_name'])->groupBy('request_id')
            : collect();
        $cfg = $this->typeConfig((int) $scope['universityId']);
        $isManager = in_array($role, ['faculty', 'university'], true);
        $methodsCache = [];

        return $rows->map(function ($r) use ($role, $l, $withEvents, $facNames, $feeRows, $pays, $events, $cfg, $isManager, &$methodsCache) {
            $pl = collect($pays->get($r->student_fee_id, []));
            $hasPending = $pl->contains(fn ($p) => $p->status === 'pending');
            $fee = $r->student_fee_id ? $feeRows->get($r->student_fee_id) : null;
            $docState = $this->docState($r);
            $sla = $r->sla_due_at ? ['due_at' => $r->sla_due_at, 'overdue' => $r->status === 'pending' && strtotime((string) $r->sla_due_at . ' UTC') < time()] : null;
            $fac = $r->s_faculty_id ? $facNames->get($r->s_faculty_id) : null;

            $payment = [
                'required' => (float) $r->fee_amount > 0, 'amount' => (float) $r->fee_amount, 'copies' => (int) $r->copies,
                'currency' => $fee->currency ?? 'EGP', 'fee_id' => $r->student_fee_id ? (int) $r->student_fee_id : null,
                'fee_status' => $fee->status ?? null, 'paid' => $fee ? (float) $fee->paid_amount : 0.0,
                'balance' => $fee ? ($fee->status === 'waived' ? 0.0 : max(0.0, round((float) $fee->amount - (float) $fee->paid_amount, 2))) : 0.0,
                'due_at' => $r->payment_due_at, 'paid_at' => $r->paid_at,
                'overdue' => $r->status === 'awaiting_payment' && $r->payment_due_at && strtotime((string) $r->payment_due_at . ' UTC') < time(),
                'waived' => $fee && $fee->status === 'waived',
                'payments' => $pl->map(fn ($p) => [
                    'id' => (int) $p->id, 'amount' => (float) $p->amount, 'method' => $p->method, 'reference' => $p->reference, 'status' => $p->status,
                    'receipt_no' => $p->receipt_no, 'decision_note' => $p->decision_note, 'created_at' => $p->created_at,
                    'has_proof' => !empty($p->proof_path), 'proof_name' => $p->proof_name ?? null,
                ])->values()->all(),
            ];
            if ($role === 'student' && $r->status === 'awaiting_payment' && $r->student_fee_id) {
                $methodsCache[$r->student_fee_id] ??= ($this->fees->claimView((int) $r->student_fee_id, $l)['methods'] ?? []);
                $payment['methods'] = $methodsCache[$r->student_fee_id];
            }

            $row = [
                'id' => (int) $r->id, 'ref_no' => $r->ref_no, 'type' => $r->type, 'type_label' => $this->typeLabel($r->type, $l),
                'status' => $r->status, 'stage' => $r->stage, 'phase' => $this->phase($r, $hasPending),
                'purpose' => $r->purpose, 'message' => $r->message, 'copies' => (int) $r->copies, 'doc_lang' => $r->doc_lang,
                'student' => ['id' => (int) $r->student_id, 'name' => $r->student_name ?? null, 'number' => $r->student_number ?? null,
                    'faculty' => $fac ? ($this->ar($l) ? ($fac->name_ar ?: $fac->name_en) : ($fac->name_en ?: $fac->name_ar)) : null],
                'decision_note' => $r->decision_note, 'decided_by_role' => $r->decided_by_role, 'decided_at' => $r->decided_at,
                'created_at' => $r->created_at, 'payment' => $payment, 'sla' => $sla,
                'approval' => $cfg[$r->type]['approval'] ?? 'faculty_university',
                'document' => [
                    'ready' => $r->status === 'approved', 'state' => $docState, 'document_no' => $r->document_no, 'issued_at' => $r->issued_at,
                    'valid_until' => $r->valid_until, 'downloads' => (int) $r->downloads, 'last_downloaded_at' => $r->last_downloaded_at,
                    'verifications' => (int) ($r->verifications ?? 0), 'last_verified_at' => $r->last_verified_at ?? null, 'issued_by' => $r->decided_by_role,
                    'verify_url' => $r->verify_token ? $this->baseUrl() . '/verify-document/' . $r->verify_token : null,
                    'revoked_at' => $r->revoked_at, 'revoked_reason' => $isManager ? $r->revoked_reason : null,
                ],
                'refund' => $r->refund_status ? ['status' => $r->refund_status, 'note' => $r->refund_note, 'at' => $r->refunded_at, 'amount' => (float) (($r->refund_amount ?? 0) > 0 ? $r->refund_amount : $r->fee_amount)] : null,
                'document_ready' => $r->status === 'approved',
                'can_cancel' => $role === 'student' && in_array($r->status, ['awaiting_payment', 'pending'], true),
                'can_act' => $isManager && $r->status === 'pending' && ($role === 'university' || $r->stage === 'faculty'),
                'can_revoke' => $isManager && $r->status === 'approved' && empty($r->revoked_at),
                'can_refund' => $isManager && $r->refund_status === 'due',
            ];
            if ($withEvents) {
                $row['events'] = collect($events->get($r->id, []))->map(fn ($e) => ['role' => $e->role, 'action' => $e->action, 'note' => $e->note, 'at' => $e->created_at, 'by' => $e->full_name])->values()->all();
            }
            return $row;
        })->values()->all();
    }

    public function list(array $scope, array $f, string $l): array
    {
        if (!in_array($scope['role'], ['student', 'faculty', 'university'], true)) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $this->maintain($scope);

        $q = $this->cols($this->visible($scope));
        if (!empty($f['id'])) {
            $q->where('r.id', (int) $f['id']);
        }
        if (!empty($f['status']) && in_array($f['status'], ['awaiting_payment', 'pending', 'approved', 'rejected', 'cancelled', 'expired'], true)) {
            $q->where('r.status', $f['status']);
        }
        if (!empty($f['type']) && isset(self::DEFAULTS[$f['type']])) {
            $q->where('r.type', $f['type']);
        }
        if (!empty($f['q']) && $scope['role'] !== 'student') {
            SearchLike::apply($q, ['u.full_name', 's.student_number', 'r.ref_no', 'r.document_no'], trim((string) $f['q']));
        }
        // طابور «محتاج إجراء مني»
        if (!empty($f['queue']) && $scope['role'] !== 'student') {
            $q->where(function ($w) use ($scope) {
                $w->where(function ($x) use ($scope) {
                    $x->where('r.status', 'pending');
                    if ($scope['role'] === 'faculty') {
                        $x->where('r.stage', 'faculty');
                    }
                })->orWhere('r.refund_status', 'due')
                    ->orWhere(function ($x) {
                        $x->where('r.status', 'awaiting_payment')->whereIn('r.student_fee_id', DB::table('fee_payments')->where('status', 'pending')->select('student_fee_id'));
                    });
            });
        }
        $rows = $q->orderByDesc('r.id')->limit(150)->get();
        $data = $this->present($rows, $scope, $l, true);
        return ['success' => true, 'message' => 'OK', 'data' => $data, 'meta' => $this->counts($scope)];
    }

    /** عدّادات الطابور (على كل الطلبات المرئية، مش المفلترة). */
    private function counts(array $scope): array
    {
        $agg = $this->visible($scope)->selectRaw(
            "count(*) as total, sum(r.status = 'awaiting_payment') as awaiting, sum(r.status = 'pending') as pending, sum(r.status = 'pending' and r.stage = 'faculty') as at_faculty, "
            . "sum(r.status = 'pending' and r.stage = 'university') as at_university, sum(r.status = 'approved' and r.revoked_at is null) as issued, "
            . "sum(r.status = 'rejected') as rejected, sum(r.refund_status = 'due') as refunds"
        )->first();
        $review = $this->visible($scope)->where('r.status', 'awaiting_payment')
            ->whereIn('r.student_fee_id', DB::table('fee_payments')->where('status', 'pending')->select('student_fee_id'))->count();
        $mine = $scope['role'] === 'faculty' ? (int) $agg->at_faculty : (int) $agg->pending;
        return [
            'total' => (int) $agg->total, 'awaiting_payment' => (int) $agg->awaiting, 'payment_review' => (int) $review, 'pending' => (int) $agg->pending,
            'at_faculty' => (int) $agg->at_faculty, 'at_university' => (int) $agg->at_university, 'issued' => (int) $agg->issued,
            'rejected' => (int) $agg->rejected, 'refunds_due' => (int) $agg->refunds,
            'needs_action' => $scope['role'] === 'student' ? (int) $agg->awaiting : $mine + (int) $agg->refunds + (int) $review,
        ];
    }

    public function stats(array $scope, string $l): array
    {
        if (!in_array($scope['role'], ['faculty', 'university'], true)) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $this->maintain($scope);
        $base = fn () => $this->visible($scope);
        $collected = (float) $base()->join('student_fees as sf', 'sf.id', '=', 'r.student_fee_id')->where('sf.status', '!=', 'waived')->sum('sf.paid_amount');
        $refunded = (float) $base()->where('r.refund_status', 'refunded')->selectRaw('coalesce(sum(case when r.refund_amount > 0 then r.refund_amount else r.fee_amount end), 0) as v')->value('v');
        $refundDue = (float) $base()->where('r.refund_status', 'due')->selectRaw('coalesce(sum(case when r.refund_amount > 0 then r.refund_amount else r.fee_amount end), 0) as v')->value('v');
        $revenue = $collected;
        $monthStart = date('Y-m-01 00:00:00');
        $issuedMonth = $base()->where('r.status', 'approved')->where('r.issued_at', '>=', $monthStart)->count();
        $overdue = $base()->where('r.status', 'pending')->whereNotNull('r.sla_due_at')->where('r.sla_due_at', '<', gmdate('Y-m-d H:i:s'))->count();
        $turn = $base()->where('r.status', 'approved')->whereNotNull('r.issued_at')->whereNotNull('r.created_at')->orderByDesc('r.id')->limit(200)->get(['r.created_at', 'r.paid_at', 'r.issued_at']);
        $hours = $turn->map(fn ($x) => (strtotime((string) $x->issued_at) - strtotime((string) ($x->paid_at ?: $x->created_at))) / 3600)->filter(fn ($h) => $h >= 0);
        $byType = $base()->leftJoin('student_fees as sf', function ($j) {
            $j->on('sf.id', '=', 'r.student_fee_id')->where('sf.status', '!=', 'waived');
        })->selectRaw('r.type, count(*) as n, sum(r.status = \'approved\') as issued, coalesce(sum(sf.paid_amount), 0) as revenue')
            ->groupBy('r.type')->get()->map(fn ($x) => [
                'type' => $x->type, 'label' => $this->typeLabel($x->type, $l), 'requests' => (int) $x->n, 'issued' => (int) $x->issued, 'revenue' => round((float) $x->revenue, 2),
            ])->values()->all();
        return ['success' => true, 'message' => 'OK', 'data' => [
            'counts' => $this->counts($scope), 'revenue' => round($revenue, 2), 'refunded' => round($refunded, 2), 'refund_due' => round($refundDue, 2), 'net_revenue' => round($revenue - $refunded, 2),
            'issued_this_month' => (int) $issuedMonth, 'sla_overdue' => (int) $overdue,
            'avg_turnaround_hours' => $hours->count() ? round($hours->avg(), 1) : null, 'by_type' => $byType, 'currency' => 'EGP',
        ]];
    }

    // ================================================================ student: create / cancel

    public function create(array $scope, string $type, ?string $purpose, ?string $message, int $copies, ?string $docLang, string $l): array
    {
        if ($scope['role'] !== 'student' || !$scope['studentId']) {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        $cfgAll = $this->typeConfig((int) $scope['universityId']);
        if (!isset($cfgAll[$type]) || !$cfgAll[$type]['enabled']) {
            return $this->fail($l, 'نوع الطلب غير متاح.', 'This request type is not available.');
        }
        $cfg = $cfgAll[$type];
        $student = $this->studentRow((int) $scope['studentId']);
        if (!$student) {
            return $this->fail($l, 'بيانات الطالب غير موجودة.', 'Student record not found.', 404);
        }
        $purpose = $purpose !== null ? trim($purpose) : null;
        $purpose = $purpose === '' ? null : $purpose;
        $message = $message !== null ? trim($message) : null;
        $message = $message === '' ? null : $message;
        if (($cfg['requires_purpose'] || $type === 'statement') && !$purpose) {
            return $this->fail($l, 'اكتب الجهة أو الغرض من المستند.', 'Enter who the document is for or its purpose.');
        }
        $copies = max(1, $copies);
        if ($copies > $cfg['max_copies']) {
            return $this->fail($l, "أقصى عدد نسخ لهذا المستند {$cfg['max_copies']}.", "The maximum number of copies for this document is {$cfg['max_copies']}.");
        }
        $docLang = in_array($docLang, self::LANGS, true) ? $docLang : ($this->ar($l) ? 'ar' : 'en');
        $reason = $this->eligibility($student, $type, $cfg, $l);
        if ($reason) {
            return $this->fail($l, $reason, $reason, 409);
        }
        $dupe = DB::table('admin_requests')->where('student_id', $scope['studentId'])->where('type', $type)->whereIn('status', ['awaiting_payment', 'pending'])
            ->when($type === 'statement', fn ($q) => $q->where('purpose', $purpose))->exists();
        if ($dupe) {
            return $this->fail($l, 'لديك طلب مفتوح من نفس النوع.', 'You already have an open request of this type.', 409);
        }

        $facultyId = $scope['facultyId'] ?: null;
        $stage = $this->stageFor($cfg, $facultyId);
        $amount = round($cfg['price'] * $copies, 2);
        $needsPay = $amount > 0;
        $now = now();
        $dueAt = Carbon::now('UTC')->addDays($cfg['payment_days']);
        $sla = Carbon::now('UTC')->addDays($cfg['processing_days']);

        $out = DB::transaction(function () use ($scope, $type, $purpose, $message, $copies, $docLang, $facultyId, $stage, $amount, $needsPay, $now, $dueAt, $sla, $cfg) {
            $id = (int) DB::table('admin_requests')->insertGetId([
                'student_id' => $scope['studentId'], 'university_id' => $scope['universityId'], 'faculty_id' => $facultyId,
                'type' => $type, 'status' => $needsPay ? 'awaiting_payment' : 'pending', 'stage' => $stage,
                'purpose' => $purpose, 'message' => $message, 'copies' => $copies, 'doc_lang' => $docLang,
                'fee_amount' => $needsPay ? $amount : 0, 'payment_due_at' => $needsPay ? $dueAt->format('Y-m-d H:i:s') : null,
                'sla_due_at' => $needsPay ? null : $sla->format('Y-m-d H:i:s'),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $ref = 'AR-' . date('Y') . '-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
            DB::table('admin_requests')->where('id', $id)->update(['ref_no' => $ref]);
            $this->event($id, $scope['userId'], 'student', 'submitted', $message);

            $feeId = null;
            if ($needsPay) {
                $label = $cfg['name_ar'] . ($copies > 1 ? " × {$copies}" : '');
                $itemId = (int) DB::table('fee_items')->insertGetId([
                    'university_id' => $scope['universityId'], 'faculty_id' => $facultyId,
                    'name' => "{$label} — {$ref}", 'kind' => 'service', 'amount' => $amount, 'currency' => $cfg['currency'] ?? 'EGP',
                    'due_on' => $dueAt->format('Y-m-d'), 'due_at' => $dueAt->format('Y-m-d H:i:s'),
                    'description' => "رسوم إصدار مستند: {$cfg['name_ar']} (طلب {$ref})", 'pricing_mode' => 'fixed', 'apply_discounts' => 0,
                    'late_type' => 'none', 'late_value' => 0, 'grace_days' => 0, 'remind_days' => 1, 'send_email' => 1, 'source' => 'admin_req',
                    'created_by_user_id' => $scope['userId'], 'created_at' => $now, 'updated_at' => $now,
                ]);
                $feeId = (int) DB::table('student_fees')->insertGetId([
                    'fee_item_id' => $itemId, 'student_id' => $scope['studentId'], 'amount' => $amount, 'paid_amount' => 0,
                    'due_on' => $dueAt->format('Y-m-d'), 'due_at' => $dueAt->format('Y-m-d H:i:s'), 'status' => 'unpaid', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->pricing->writeLines($feeId, [['kind' => 'base', 'label' => null, 'amount' => (int) round($amount * 100), 'meta' => null]]);
                DB::table('admin_requests')->where('id', $id)->update(['student_fee_id' => $feeId, 'fee_item_id' => $itemId]);
            }
            return ['id' => $id, 'ref' => $ref, 'fee_id' => $feeId];
        });

        if ($needsPay) {
            $this->notify((int) $scope['userId'], 'admin_request_claim', 'مطالبة جديدة: ' . $cfg['name_ar'],
                number_format($amount, 2) . ' جنيه — ادفعها وارفع صورة الإيصال خلال ' . $cfg['payment_days'] . ' أيام وهيتم تحويل طلبك للمراجعة بعد تأكيد الدفع.',
                '/student/admin-requests?request=' . $out['id']);
            try {
                $this->mailer->issued([(int) $out['fee_id']]);
            } catch (\Throwable $e) {
            }
        } else {
            $this->notifyReviewers((int) $scope['universityId'], $facultyId, $stage, $out['id'], $type, (int) $scope['userId']);
        }
        return ['success' => true, 'message' => $needsPay
            ? $this->t($l, 'تم تسجيل طلبك وإصدار مطالبة الدفع. ادفعها لتبدأ المراجعة.', 'Your request was registered and a payment claim was issued. Pay it to start the review.')
            : $this->t($l, 'تم إرسال طلبك للمراجعة.', 'Your request was submitted for review.'),
            'data' => ['id' => $out['id'], 'ref_no' => $out['ref'], 'stage' => $stage, 'needs_payment' => $needsPay, 'fee_id' => $out['fee_id']]];
    }

    public function cancel(array $scope, $id, string $l): array
    {
        if ($scope['role'] !== 'student') {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        return DB::transaction(function () use ($scope, $id, $l) {
            $r = DB::table('admin_requests')->where('id', (int) $id)->where('student_id', $scope['studentId'])->lockForUpdate()->first();
            if (!$r || !in_array($r->status, ['awaiting_payment', 'pending'], true)) {
                return $this->fail($l, 'الطلب غير موجود أو تم البتّ فيه.', 'Request not found or already handled.', 404);
            }
            $upd = ['status' => 'cancelled', 'updated_at' => now()];
            $msg = $this->t($l, 'تم إلغاء الطلب.', 'Request cancelled.');
            if ($r->student_fee_id) {
                $fee = DB::table('student_fees')->where('id', $r->student_fee_id)->lockForUpdate()->first();
                $paidAmt = $fee ? round((float) $fee->paid_amount, 2) : 0.0;
                if ($fee && $fee->status !== 'waived') {
                    // أي إخطار دفع لسه معلّق يتقفل، والمطالبة تتعفى (عشان متفضلش مستحقة على الطالب)
                    DB::table('fee_payments')->where('student_fee_id', $fee->id)->where('status', 'pending')->update(['status' => 'rejected', 'decision_note' => 'الطالب ألغى الطلب', 'decided_at' => now(), 'updated_at' => now()]);
                    if ($fee->status !== 'paid') {
                        DB::table('student_fees')->where('id', $fee->id)->update(['status' => 'waived', 'waive_note' => 'الطالب ألغى الطلب الإداري', 'updated_at' => now()]);
                    }
                    if ($paidAmt > 0) {   // اتدفع كله أو جزء منه → المدفوع فعليًا مستحق الاسترداد
                        $upd['refund_status'] = 'due';
                        $upd['refund_amount'] = $paidAmt;
                        $msg = $this->t($l, 'تم إلغاء الطلب. المبلغ المدفوع مستحق الاسترداد وستتواصل معك الإدارة.', 'Request cancelled. The amount you paid is due for refund; the office will contact you.');
                    }
                }
            }
            DB::table('admin_requests')->where('id', $r->id)->update($upd);
            $this->event((int) $r->id, $scope['userId'], 'student', 'cancelled', null);
            return ['success' => true, 'message' => $msg];
        });
    }

    // ================================================================ faculty / university: decide

    public function approve(array $scope, $id, ?string $note, string $l): array
    {
        return $this->decide($scope, $id, 'approved', $note, $l);
    }

    public function reject(array $scope, $id, ?string $note, string $l): array
    {
        return $this->decide($scope, $id, 'rejected', $note, $l);
    }

    private function decide(array $scope, $id, string $decision, ?string $note, string $l): array
    {
        if (!in_array($scope['role'], ['faculty', 'university'], true)) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $note = $note !== null ? trim($note) : null;
        $note = $note === '' ? null : $note;
        if ($decision === 'rejected' && !$note) {
            return $this->fail($l, 'اكتب سبب الرفض.', 'Please give a reason for the rejection.');
        }
        if (!$this->visible($scope)->where('r.id', (int) $id)->exists()) {
            return $this->fail($l, 'الطلب غير موجود.', 'Request not found.', 404);
        }

        return DB::transaction(function () use ($scope, $id, $decision, $note, $l) {
            $r = DB::table('admin_requests')->where('id', (int) $id)->lockForUpdate()->first();
            if (!$r || $r->status !== 'pending') {
                $msg = $r && $r->status === 'awaiting_payment'
                    ? $this->fail($l, 'الطلب ما زال في انتظار سداد الرسوم.', 'The request is still waiting for payment.', 409)
                    : $this->fail($l, 'تم البتّ في هذا الطلب بالفعل.', 'This request has already been handled.', 409);
                return $msg;
            }
            // الكلية بتتصرف بس وهو عندها؛ الجامعة في أي مرحلة.
            if ($scope['role'] === 'faculty' && $r->stage !== 'faculty') {
                return $this->fail($l, 'الطلب لدى الجامعة حاليًا.', 'The request is with the university now.', 409);
            }
            $cfg = $this->typeConfig((int) $r->university_id)[$r->type] ?? null;

            if ($decision === 'approved' && $scope['role'] === 'faculty' && $cfg && $cfg['approval'] === 'faculty_university') {
                DB::table('admin_requests')->where('id', $r->id)->update(['stage' => 'university', 'updated_at' => now()]);
                $this->event((int) $r->id, (int) ($scope['actorUserId'] ?? $scope['userId']), 'faculty', 'forwarded', $note);
                $this->notifyReviewers((int) $r->university_id, null, 'university', (int) $r->id, $r->type, (int) $this->studentUserId((int) $r->student_id));
                $this->notifyStudent($r, 'forwarded', $note);
                return ['success' => true, 'message' => $this->t($l, 'تمت الموافقة وتحويل الطلب للجامعة.', 'Approved and forwarded to the university.')];
            }

            if ($decision === 'approved') {
                if ($r->type === 'clearance' && ($owed = $this->docs->outstanding((int) $r->student_id)) > 0) {
                    return $this->fail($l, "لا يمكن اعتماد إخلاء الطرف: على الطالب {$owed} مستحقات غير مسدّدة. ارفض الطلب بسبب واضح أو انتظر السداد.", "Cannot approve the clearance: the student has {$owed} unpaid fee(s). Reject with a clear reason or wait for payment.", 409);
                }
                $issued = $this->issue($r, (int) ($scope['actorUserId'] ?? $scope['userId']), $scope['role'], $note, (int) $scope['userId']);
                $this->auditLog->record($scope['userId'], 'admin_request.approved', 'AdminRequest', $r->id, null, ['type' => $r->type, 'document_no' => $issued['document_no']]);
                $this->notifyStudent($r, 'approved', $note);
                return ['success' => true, 'message' => $this->t($l, 'تم اعتماد الطلب وإصدار المستند.', 'Request approved and the document issued.'), 'data' => ['document_no' => $issued['document_no']]];
            }

            $upd = ['status' => 'rejected', 'decided_by_user_id' => (int) ($scope['actorUserId'] ?? $scope['userId']), 'decided_by_role' => $scope['role'], 'decision_note' => $note, 'decided_at' => now(), 'updated_at' => now()];
            $paidAmt = $r->student_fee_id ? round((float) DB::table('student_fees')->where('id', $r->student_fee_id)->where('status', '!=', 'waived')->value('paid_amount'), 2) : 0.0;
            $refund = $paidAmt > 0;   // الإعفاء مش دفع: مفيش استرداد لمطالبة اتعفت
            if ($refund) {
                $upd['refund_status'] = 'due';
                $upd['refund_amount'] = $paidAmt;
            }
            DB::table('admin_requests')->where('id', $r->id)->update($upd);
            $this->event((int) $r->id, (int) ($scope['actorUserId'] ?? $scope['userId']), $scope['role'], 'rejected', $note);
            $this->auditLog->record($scope['userId'], 'admin_request.rejected', 'AdminRequest', $r->id, null, ['type' => $r->type, 'refund_due' => $refund]);
            $this->notifyStudent($r, 'rejected', $note . ($refund ? ' — الرسوم المدفوعة مستحقة الاسترداد.' : ''));
            return ['success' => true, 'message' => $this->t($l, $refund ? 'تم رفض الطلب والرسوم المدفوعة مستحقة الاسترداد.' : 'تم رفض الطلب.', $refund ? 'Request rejected; the paid fee is due for refund.' : 'Request rejected.')];
        });
    }

    /**
     * يصدر المستند: رقم + كود تحقق + نسخة ثابتة من البيانات + الصلاحية. لازم يتنادى جوه transaction والصف مقفول.
     * @return array{document_no:string,verify_token:string}
     */
    private function issue(object $r, ?int $byUserId, ?string $byRole, ?string $note, ?int $signerUserId = null): array
    {
        $cfg = $this->typeConfig((int) $r->university_id)[$r->type] ?? self::DEFAULTS[$r->type] + ['validity_days' => null];
        $prefix = self::DEFAULTS[$r->type]['prefix'] ?? 'DC';
        $no = sprintf('DOC-%s-%s-%06d', $prefix, date('Y'), (int) $r->id);
        $token = bin2hex(random_bytes(16));
        $validity = $cfg['validity_days'] ?? null;
        // اسم الجهة المُصدِرة على المستند الرسمي = صاحب النطاق (الكلية/الجامعة)، حتى لو الموظف هو اللي ضغط اعتماد؛ الموظف الفعلي متسجّل في issued_by_user_id والسجل.
        $signerId = $signerUserId ?: $byUserId;
        $issuer = $signerId ? DB::table('users')->where('id', $signerId)->first(['full_name', 'name_ar', 'name_en']) : null;
        $snapshot = $this->docs->buildSnapshot($r, [
            'name_ar' => $issuer->name_ar ?? ($issuer->full_name ?? null), 'name_en' => $issuer->name_en ?? ($issuer->full_name ?? null), 'role' => $byRole,
        ], $this->grading);

        DB::table('admin_requests')->where('id', $r->id)->update([
            'status' => 'approved', 'decided_by_user_id' => $byUserId, 'decided_by_role' => $byRole, 'decision_note' => $note, 'decided_at' => now(),
            'document_no' => $no, 'verify_token' => $token, 'issued_at' => now(), 'issued_by_user_id' => $byUserId,
            'valid_until' => $validity ? date('Y-m-d', strtotime("+{$validity} days")) : null,
            'doc_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE), 'updated_at' => now(),
        ]);
        $this->event((int) $r->id, $byUserId, (string) ($byRole ?: 'system'), 'approved', $note);
        return ['document_no' => $no, 'verify_token' => $token];
    }

    public function revoke(array $scope, $id, ?string $reason, string $l): array
    {
        if (!in_array($scope['role'], ['faculty', 'university'], true)) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $reason = $reason !== null ? trim($reason) : '';
        if ($reason === '') {
            return $this->fail($l, 'اكتب سبب إبطال المستند.', 'Give a reason for revoking the document.');
        }
        if (!$this->visible($scope)->where('r.id', (int) $id)->exists()) {
            return $this->fail($l, 'الطلب غير موجود.', 'Request not found.', 404);
        }
        return DB::transaction(function () use ($scope, $id, $reason, $l) {
            $r = DB::table('admin_requests')->where('id', (int) $id)->lockForUpdate()->first();
            if (!$r || $r->status !== 'approved' || $r->revoked_at) {
                return $this->fail($l, 'المستند غير صادر أو مُبطل بالفعل.', 'The document is not issued or is already revoked.', 409);
            }
            DB::table('admin_requests')->where('id', $r->id)->update(['revoked_at' => now(), 'revoked_reason' => mb_substr($reason, 0, 500), 'revoked_by_user_id' => (int) ($scope['actorUserId'] ?? $scope['userId']), 'updated_at' => now()]);
            $this->event((int) $r->id, (int) ($scope['actorUserId'] ?? $scope['userId']), $scope['role'], 'revoked', $reason);
            $this->auditLog->record($scope['userId'], 'admin_request.revoked', 'AdminRequest', $r->id, null, ['document_no' => $r->document_no]);
            $this->notify($this->studentUserId((int) $r->student_id), 'admin_request_result', 'تم إبطال مستندك: ' . $this->typeLabel($r->type, 'ar'), $reason, '/student/admin-requests?request=' . $r->id);
            return ['success' => true, 'message' => $this->t($l, 'تم إبطال المستند. أي تحقق منه هيظهر إنه مُبطل.', 'Document revoked. Any verification will show it as revoked.')];
        });
    }

    public function markRefunded(array $scope, $id, ?string $note, string $l): array
    {
        if (!in_array($scope['role'], ['faculty', 'university'], true)) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        if (!$this->visible($scope)->where('r.id', (int) $id)->exists()) {
            return $this->fail($l, 'الطلب غير موجود.', 'Request not found.', 404);
        }
        $note = $note !== null ? trim($note) : '';
        $n = DB::table('admin_requests')->where('id', (int) $id)->where('refund_status', 'due')
            ->update(['refund_status' => 'refunded', 'refund_note' => $note !== '' ? mb_substr($note, 0, 500) : null, 'refunded_at' => now(), 'updated_at' => now()]);
        if (!$n) {
            return $this->fail($l, 'لا يوجد استرداد مستحق لهذا الطلب.', 'No refund is due for this request.', 409);
        }
        $r = DB::table('admin_requests')->where('id', (int) $id)->first();
        $this->event((int) $id, (int) ($scope['actorUserId'] ?? $scope['userId']), $scope['role'], 'refunded', $note ?: null);
        $amt = (float) ($r->refund_amount ?? 0) > 0 ? (float) $r->refund_amount : (float) $r->fee_amount;
        $this->auditLog->record($scope['userId'], 'admin_request.refunded', 'AdminRequest', $id, null, ['amount' => $amt]);
        $this->notify($this->studentUserId((int) $r->student_id), 'admin_request_result', 'تم استرداد رسوم طلبك', number_format($amt, 2) . ' جنيه' . ($note ? " — {$note}" : ''), '/student/admin-requests?request=' . $id);
        return ['success' => true, 'message' => $this->t($l, 'تم تسجيل الاسترداد.', 'Refund recorded.')];
    }

    // ================================================================ document

    /** @return array{success:bool,data?:array{path:string,filename:string},message?:string,code?:int} */
    public function document(array $scope, $id, string $l, ?string $langOverride = null): array
    {
        if (!in_array($scope['role'], ['student', 'faculty', 'university'], true)) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        $r = $this->cols($this->visible($scope))->where('r.id', (int) $id)->first();
        if (!$r) {
            return $this->fail($l, 'الطلب غير موجود.', 'Request not found.', 404);
        }
        if ($r->status !== 'approved') {
            return $this->fail($l, 'المستند متاح بعد اعتماد الطلب.', 'The document is available once the request is approved.', 409);
        }
        if (!$r->document_no) {
            // طلب قديم اتعتمد قبل نظام الإصدار: نصدر له رقم مستند دلوقتي (البيانات هتتثبّت من وقته).
            DB::transaction(function () use ($r) {
                $row = DB::table('admin_requests')->where('id', $r->id)->lockForUpdate()->first();
                if ($row && !$row->document_no) {
                    $this->issue($row, $row->decided_by_user_id ? (int) $row->decided_by_user_id : null, $row->decided_by_role, $row->decision_note);
                }
            });
            $r = $this->cols($this->visible($scope))->where('r.id', (int) $id)->first();
        }
        $snap = json_decode((string) $r->doc_snapshot, true) ?: [];
        $lang = in_array($langOverride, self::LANGS, true) ? $langOverride : ($r->doc_lang ?: ($this->ar($l) ? 'ar' : 'en'));
        $path = $this->docs->pdf($r, $snap, $lang, $this->docState($r), $this->baseUrl() . '/verify-document/' . $r->verify_token);
        if ($scope['role'] === 'student') {
            DB::table('admin_requests')->where('id', $r->id)->update(['downloads' => DB::raw('downloads + 1'), 'last_downloaded_at' => now()]);
        }
        return ['success' => true, 'data' => ['path' => $path, 'filename' => $r->document_no . '.pdf']];
    }

    // ================================================================ public verification

    /** تحقق عام: بالـ token (من الـ QR → اسم كامل) أو برقم المستند (اسم مختصر). */
    public function publicVerify(?string $token, ?string $code, string $l): array
    {
        $r = null;
        $byToken = false;
        if ($token && preg_match('/^[0-9a-f]{32}$/i', $token)) {
            $r = DB::table('admin_requests')->where('verify_token', strtolower($token))->first();
            $byToken = true;
        } elseif ($code) {
            $c = strtoupper(trim($code));
            if (preg_match('/DOC-[A-Z]{2}-\d{4}-\d{6}/', $c, $m)) {
                $r = DB::table('admin_requests')->where('document_no', $m[0])->first();
            } elseif (preg_match('/[0-9a-f]{32}/i', $code, $m)) {
                $r = DB::table('admin_requests')->where('verify_token', strtolower($m[0]))->first();
                $byToken = true;
            }
        }
        if (!$r || $r->status !== 'approved' || !$r->document_no) {
            return $this->fail($l, 'المستند غير موجود.', 'Document not found.', 404);
        }
        $st = DB::table('students as s')->leftJoin('users as u', 'u.id', '=', 's.user_id')->leftJoin('faculties as f', 'f.id', '=', 's.faculty_id')
            ->leftJoin('universities as un', 'un.id', '=', 's.university_id')->where('s.id', $r->student_id)
            ->first(['u.full_name', 's.student_number', 'f.name_ar as fac_ar', 'f.name_en as fac_en', 'un.official_name_ar as uni_ar', 'un.official_name_en as uni_en']);
        $ar = $this->ar($l);
        $name = (string) ($st->full_name ?? '');
        if (!$byToken) {
            $parts = preg_split('/\s+/u', trim($name)) ?: [];
            $name = $parts ? $parts[0] . ' ' . implode(' ', array_map(fn ($p) => mb_substr($p, 0, 1) . '.', array_slice($parts, 1))) : '';
        }
        $num = (string) ($st->student_number ?? '');
        try {
            DB::table('admin_requests')->where('id', $r->id)->update(['verifications' => DB::raw('coalesce(verifications, 0) + 1'), 'last_verified_at' => now()]);
        } catch (\Throwable $e) {
            // العدّاد مش لازم يكسر التحقق
        }
        return ['success' => true, 'data' => [
            'state' => $this->docState($r), 'document_no' => $r->document_no, 'type' => $r->type, 'type_label' => $this->typeLabel($r->type, $l),
            'issued_at' => $r->issued_at, 'valid_until' => $r->valid_until, 'revoked_at' => $r->revoked_at,
            'student_name' => trim($name), 'student_number' => $num !== '' ? str_repeat('•', max(0, strlen($num) - 3)) . substr($num, -3) : null,
            'faculty' => $st ? ($ar ? ($st->fac_ar ?: $st->fac_en) : ($st->fac_en ?: $st->fac_ar)) : null,
            'university' => $st ? ($ar ? ($st->uni_ar ?: $st->uni_en) : ($st->uni_en ?: $st->uni_ar)) : null,
            'purpose' => $byToken ? $r->purpose : null, 'copies' => (int) $r->copies, 'full' => $byToken,
        ]];
    }

    // ================================================================ payment sync / maintenance

    /** الدفع اتأكد (أو المطالبة اتعفت) → الطلب يدخل المراجعة. بيتنادى من FeeService كمان لحظة التأكيد. */
    public function onFeePaid(int $studentFeeId): void
    {
        $this->syncPaid(null, null, null, $studentFeeId);
    }

    private function maintain(array $scope): void
    {
        try {
            $uid = (int) $scope['universityId'];
            $fid = $scope['role'] === 'faculty' ? (int) $scope['facultyId'] : null;
            $sid = $scope['role'] === 'student' ? (int) $scope['studentId'] : null;
            $this->syncPaid($uid, $fid, $sid, null);
            $this->expireUnpaid($uid, $fid, $sid);
        } catch (\Throwable $e) {
            @error_log('[AdminRequest] maintain failed: ' . $e->getMessage());
        }
    }

    /**
     * صيانة دورية (الأمر admin-requests:maintain): تأكيد الدفع المعلّق، إلغاء المطالبات المنتهية، تذكير بقرب انتهاء مهلة السداد
     * (مرة واحدة)، وتنبيه المراجِع بالطلبات المتأخرة عن مهلة الإنجاز (مرة واحدة).
     * @return array{synced:int,reminded:int,sla_alerts:int}
     */
    public function runMaintenance(): array
    {
        $synced = $this->syncPaid(null, null, null, null);
        $this->expireUnpaid(null, null, null);

        $reminded = 0;
        $soon = DB::table('admin_requests as r')->join('student_fees as f', 'f.id', '=', 'r.student_fee_id')
            ->where('r.status', 'awaiting_payment')->where('f.status', 'unpaid')->whereNull('r.reminded_at')
            ->whereBetween('r.payment_due_at', [gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s', time() + 86400)])
            ->limit(300)->get(['r.id', 'r.type', 'r.student_id']);
        foreach ($soon as $r) {
            DB::table('admin_requests')->where('id', $r->id)->update(['reminded_at' => now()]);
            $this->notify($this->studentUserId((int) $r->student_id), 'admin_request_claim', 'تذكير: مطالبة ' . $this->typeLabel($r->type, 'ar') . ' ستنتهي مهلتها خلال 24 ساعة',
                'ادفع المطالبة وارفع الإيصال قبل انتهاء المهلة وإلا هيتلغي الطلب تلقائيًا.', '/student/admin-requests?request=' . $r->id);
            $reminded++;
        }

        $alerts = 0;
        $late = DB::table('admin_requests')->where('status', 'pending')->whereNull('sla_alerted_at')->whereNotNull('sla_due_at')
            ->where('sla_due_at', '<', gmdate('Y-m-d H:i:s'))->limit(300)->get(['id', 'type', 'university_id', 'faculty_id', 'stage', 'student_id']);
        foreach ($late as $r) {
            DB::table('admin_requests')->where('id', $r->id)->update(['sla_alerted_at' => now()]);
            $this->notifyReviewers($r->university_id, $r->faculty_id ? (int) $r->faculty_id : null, (string) $r->stage, (int) $r->id, $r->type, (int) $this->studentUserId((int) $r->student_id));
            $alerts++;
        }
        return ['synced' => $synced, 'reminded' => $reminded, 'sla_alerts' => $alerts];
    }

    private function syncPaid(?int $universityId, ?int $facultyId, ?int $studentId, ?int $feeId): int
    {
        $q = DB::table('admin_requests as r')->join('student_fees as f', 'f.id', '=', 'r.student_fee_id')
            ->where('r.status', 'awaiting_payment')->whereIn('f.status', ['paid', 'waived']);
        $universityId && $q->where('r.university_id', $universityId);
        $facultyId && $q->where('r.faculty_id', $facultyId);
        $studentId && $q->where('r.student_id', $studentId);
        $feeId && $q->where('r.student_fee_id', $feeId);
        $rows = $q->get(['r.*', 'f.status as fee_status']);
        $cfgCache = [];
        foreach ($rows as $r) {
            $cfg = ($cfgCache[$r->university_id] ??= $this->typeConfig((int) $r->university_id))[$r->type] ?? null;
            $sla = Carbon::now('UTC')->addDays($cfg['processing_days'] ?? 3)->format('Y-m-d H:i:s');
            $n = DB::table('admin_requests')->where('id', $r->id)->where('status', 'awaiting_payment')
                ->update(['status' => 'pending', 'paid_at' => now(), 'sla_due_at' => $sla, 'updated_at' => now()]);
            if (!$n) {
                continue;
            }
            $this->event((int) $r->id, null, 'system', 'payment_confirmed', $r->fee_status === 'waived' ? 'المطالبة اتعفت من الإدارة' : null);
            $uid = $this->studentUserId((int) $r->student_id);
            $this->notify($uid, 'admin_request_result', 'تم تأكيد دفع طلبك: ' . $this->typeLabel($r->type, 'ar'), 'طلبك الآن قيد المراجعة، وسيصلك المستند بعد الاعتماد.', '/student/admin-requests?request=' . $r->id);
            $this->notifyReviewers((int) $r->university_id, $r->faculty_id ? (int) $r->faculty_id : null, (string) $r->stage, (int) $r->id, $r->type, (int) $uid);
        }
        return $rows->count();
    }

    /** مطالبة عدّت مهلتها ومفيش إخطار دفع قيد المراجعة → الطلب يتلغي والمطالبة تتعفى. */
    private function expireUnpaid(?int $universityId, ?int $facultyId, ?int $studentId): void
    {
        $q = DB::table('admin_requests as r')->join('student_fees as f', 'f.id', '=', 'r.student_fee_id')
            ->where('r.status', 'awaiting_payment')->where('f.status', 'unpaid')->whereNotNull('r.payment_due_at')->where('r.payment_due_at', '<', gmdate('Y-m-d H:i:s'))
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('fee_payments as p')->whereColumn('p.student_fee_id', 'f.id')->where('p.status', 'pending'));
        $universityId && $q->where('r.university_id', $universityId);
        $facultyId && $q->where('r.faculty_id', $facultyId);
        $studentId && $q->where('r.student_id', $studentId);
        foreach ($q->limit(200)->get(['r.id', 'r.type', 'r.student_id', 'r.student_fee_id']) as $r) {
            $n = DB::table('admin_requests')->where('id', $r->id)->where('status', 'awaiting_payment')->update(['status' => 'expired', 'updated_at' => now()]);
            if (!$n) {
                continue;
            }
            DB::table('student_fees')->where('id', $r->student_fee_id)->where('status', 'unpaid')->update(['status' => 'waived', 'waive_note' => 'انتهت مهلة سداد الطلب الإداري', 'updated_at' => now()]);
            $this->event((int) $r->id, null, 'system', 'expired', 'انتهت مهلة سداد المطالبة');
            $this->notify($this->studentUserId((int) $r->student_id), 'admin_request_result', 'انتهت مهلة سداد طلبك: ' . $this->typeLabel($r->type, 'ar'), 'اتلغى الطلب لعدم السداد. تقدر تقدّم طلب جديد في أي وقت.', '/student/admin-requests');
        }
    }

    // ================================================================ notifications

    private function notifyReviewers($universityId, $facultyId, string $stage, int $requestId, string $type, int $studentUserId): void
    {
        try {
            $uid = $stage === 'faculty' && $facultyId
                ? DB::table('faculties')->where('id', $facultyId)->value('user_id')
                : DB::table('universities')->where('id', $universityId)->value('user_id');
            if (!$uid) {
                return;
            }
            $name = (string) DB::table('users')->where('id', $studentUserId)->value('full_name');
            $link = ($stage === 'faculty' ? '/faculty' : '/university') . '/admin-requests?request=' . $requestId;
            $this->notifications->notify((int) $uid, 'admin_request', 'طلب إداري جاهز للمراجعة: ' . $this->typeLabel($type, 'ar'), "الطالب {$name}", $link, 'normal');
        } catch (\Throwable $e) {
            // الإشعارات ما تكسرش الطلب
        }
    }

    private function notifyStudent(object $r, string $result, ?string $note): void
    {
        $label = $this->typeLabel($r->type, 'ar');
        $title = match ($result) {
            'approved' => "تم اعتماد طلبك وإصدار المستند: {$label}",
            'forwarded' => "طلبك ({$label}) وصل للجامعة",
            default => "تم رفض طلبك: {$label}",
        };
        $this->notify($this->studentUserId((int) $r->student_id), 'admin_request_result', $title, $note, '/student/admin-requests?request=' . $r->id);
    }
}
