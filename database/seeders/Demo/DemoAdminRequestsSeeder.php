<?php

namespace Database\Seeders\Demo;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الجزء 8: الطلبات الإدارية (إثبات قيد / بيان درجات / إفادة / موقف تجنيدي / حسن سير وسلوك / إخلاء طرف)
 *
 * بيولّد دورة الطلب كاملة بنفس منطق AdminRequestService:
 *   الطالب يقدّم ← مطالبة دفع (fee_items بمصدر admin_req + student_fees + fee_lines) ← إخطار دفع بصورة إيصال
 *   ← تأكيد الإدارة + إيصال رسمي RC-YYYY-NNNNNN ← مراجعة الكلية (ثم الجامعة لو المسار faculty_university)
 *   ← اعتماد وإصدار مستند (رقم DOC-.. + كود تحقق + doc_snapshot + صلاحية) أو رفض/إلغاء/انتهاء مهلة + استرداد.
 *
 * السيناريوهات (توزيع تقريبي): صادر 46% · صادر ومُبطل 2% · عند الكلية 11% · عند الجامعة 8% · مطالبة منتظرة السداد 7%
 *   · إخطار دفع منتظر التأكيد 6% · إخطار مرفوض ثم منتظر 2% · مرفوض بعد الدفع 5% · ملغي قبل الدفع 3% · ملغي بعد الدفع 3%
 *   · منتهي المهلة 4% · معفى من الرسوم 2%.
 *
 * المرجع الزمني ثابت 2026-12-11 12:00 UTC. لازم يشتغل بعد DemoPaymentsSeeder (عشان المستحقات المالية الحقيقية للطلاب
 * تتحسب في أهلية إخلاء الطرف) وبعد DemoGradesSeeder (عشان بيان الدرجات).
 */
class DemoAdminRequestsSeeder extends Seeder
{
    private const REF = '2026-12-11 12:00:00';

    /** إعدادات الأنواع للجامعة الوهمية (السعر · مسار الموافقة · الصلاحية · مهلة الإنجاز · مهلة السداد · أقصى نسخ · يطلب غرض) */
    private const TYPES = [
        'enrollment_certificate' => ['price' => 50, 'approval' => 'faculty', 'validity' => 90, 'proc' => 2, 'pay' => 3, 'copies' => 3, 'purpose' => 0, 'ar' => 'إثبات قيد', 'prefix' => 'EC'],
        'transcript'             => ['price' => 100, 'approval' => 'faculty_university', 'validity' => 180, 'proc' => 5, 'pay' => 3, 'copies' => 3, 'purpose' => 0, 'ar' => 'بيان درجات', 'prefix' => 'TR'],
        'statement'              => ['price' => 30, 'approval' => 'faculty', 'validity' => 90, 'proc' => 2, 'pay' => 3, 'copies' => 3, 'purpose' => 1, 'ar' => 'إفادة', 'prefix' => 'ST'],
        'military_deferment'     => ['price' => 30, 'approval' => 'faculty', 'validity' => 90, 'proc' => 2, 'pay' => 3, 'copies' => 3, 'purpose' => 0, 'ar' => 'إفادة للتجنيد', 'prefix' => 'MD'],
        'good_conduct'           => ['price' => 40, 'approval' => 'faculty_university', 'validity' => 90, 'proc' => 3, 'pay' => 3, 'copies' => 3, 'purpose' => 0, 'ar' => 'حسن سير وسلوك', 'prefix' => 'GC'],
        'clearance'              => ['price' => 50, 'approval' => 'faculty_university', 'validity' => 30, 'proc' => 3, 'pay' => 3, 'copies' => 1, 'purpose' => 0, 'ar' => 'إخلاء طرف', 'prefix' => 'CL'],
    ];

    private const PURPOSES = [
        'السفارة الألمانية بالقاهرة', 'السفارة الكندية بالقاهرة', 'بنك مصر - فرع التجمع', 'البنك الأهلي المصري', 'شركة فودافون مصر',
        'شركة أورنج مصر', 'شركة المقاولون العرب', 'الشركة المصرية للاتصالات', 'مستشفى دار الفؤاد', 'مكتب العمل - الجيزة',
        'هيئة التأمينات الاجتماعية', 'مؤسسة مصر الخير (منحة دراسية)', 'مديرية الشباب والرياضة', 'شركة IBM مصر (تدريب صيفي)',
        'السفارة الفرنسية بالقاهرة', 'مدرسة مصر الدولية (تدريب ميداني)',
    ];

    private const MESSAGES = [
        'محتاجها بشكل مستعجل لتقديمها في جهة العمل.', 'لو سمحتم عايز نسختين بختم الكلية.', 'مطلوبة لاستكمال إجراءات التقديم على منحة.',
        'برجاء الإصدار في أقرب وقت ممكن.', 'مطلوبة لاستخراج تأشيرة سفر.', null, null, null, null,
    ];

    private const REJECT_NOTES = [
        'بيانات الطالب غير مكتملة بالملف الشخصي — برجاء استكمالها ثم إعادة التقديم.',
        'حالة القيد الحالية لا تسمح بإصدار هذا المستند.',
        'الطالب عليه مستحقات مالية غير مسدّدة.',
        'الغرض المذكور غير واضح — برجاء إعادة التقديم بجهة محددة.',
        'تعذّر التحقق من بيانات الطالب مع شئون الطلاب.',
    ];

    private const SCENARIOS = [
        'issued' => 46, 'issued_revoked' => 2, 'at_faculty' => 11, 'at_university' => 8, 'awaiting' => 7, 'awaiting_review' => 6,
        'awaiting_rejproof' => 2, 'rejected_paid' => 5, 'cancelled_unpaid' => 3, 'cancelled_paid' => 3, 'expired' => 4, 'waived_pending' => 2,
    ];

    private int $uniId = 0;
    private int $uniUserId = 0;
    private int $refTs = 0;
    private int $imgN = 200000;

    private int $rid = 0;
    private int $itemId = 0;
    private int $feeId = 0;
    private int $payId = 0;

    /** @var array<string,array<int,object>> kind => [fee_methods rows] */
    private array $methods = [];
    /** @var array<int,int> student_id => عدد المستحقات غير المسددة */
    private array $owed = [];
    /** @var array<int,bool> student_id => عنده درجات معتمدة */
    private array $graded = [];
    /** @var array<int,array{id:int,user_id:int}> */
    private array $facs = [];

    private array $bufReq = [], $bufItems = [], $bufFees = [], $bufLines = [], $bufPays = [], $bufEvents = [];

    private array $st = ['requests' => 0, 'issued' => 0, 'pending' => 0, 'awaiting' => 0, 'rejected' => 0, 'cancelled' => 0, 'expired' => 0, 'revoked' => 0,
        'payments' => 0, 'proofs' => 0, 'refund_due' => 0, 'refunded' => 0, 'collected' => 0];

    public function run(): void
    {
        DemoKit::seed(20261222);
        DemoKit::flush();
        $this->command?->info('▶ Demo Admin Requests: الطلبات الإدارية + مستنداتها + رسومها وإيصالاتها');

        foreach (['admin_requests', 'admin_request_events', 'admin_request_types', 'fee_items', 'student_fees', 'fee_payments', 'fee_lines'] as $t) {
            if (!DemoKit::has($t)) {
                $this->command?->error("جدول {$t} غير موجود — شغّل php artisan migrate الأول.");

                return;
            }
        }
        $uni = DB::table('users')->where('email', DemoCatalog::UNIVERSITY_EMAIL)->first();
        if (!$uni) {
            $this->command?->error('حساب الجامعة غير موجود — شغّل DemoCoreSeeder الأول.');

            return;
        }
        $this->uniUserId = (int) $uni->id;
        $this->uniId = (int) DB::table('universities')->where('user_id', $uni->id)->value('id');
        $this->refTs = (int) strtotime(self::REF . ' UTC');

        if (DB::table('admin_requests')->where('university_id', $this->uniId)->exists()) {
            $this->command?->warn('الطلبات الإدارية الوهمية موجودة بالفعل — تم التخطي.');

            return;
        }
        if (!DB::table('student_fees')->exists()) {
            $this->command?->warn('تنبيه: مفيش مستحقات مصاريف — شغّل DemoPaymentsSeeder قبل ده عشان أهلية إخلاء الطرف تتحسب صح.');
        }

        $this->rid = DemoKit::nextId('admin_requests') - 1;
        $this->itemId = DemoKit::nextId('fee_items') - 1;
        $this->feeId = DemoKit::nextId('student_fees') - 1;
        $this->payId = DemoKit::nextId('fee_payments') - 1;

        $this->seedTypeSettings();
        $this->loadShared();

        $students = $this->loadStudents();
        foreach ($students as $s) {
            $this->seedStudent($s);
        }

        DB::transaction(function () {
            DemoKit::insertMany('fee_items', $this->bufItems);
            DemoKit::insertMany('student_fees', $this->bufFees);
            DemoKit::insertMany('fee_lines', $this->bufLines);
            DemoKit::insertMany('fee_payments', $this->bufPays);
            DemoKit::insertMany('admin_requests', $this->bufReq, 100);
            DemoKit::insertMany('admin_request_events', $this->bufEvents);
        });

        $s = $this->st;
        $this->command?->info(sprintf(
            '✓ طلبات: %d (صادر %d [مُبطل %d] · عند الكلية/الجامعة %d · منتظرة السداد %d · مرفوض %d · ملغي %d · منتهي %d) | دفعات: %d · صور إيصالات: %d | استرداد: مستحق %d · مسجّل %d | محصّل: %s ج',
            $s['requests'], $s['issued'], $s['revoked'], $s['pending'], $s['awaiting'], $s['rejected'], $s['cancelled'], $s['expired'],
            $s['payments'], $s['proofs'], $s['refund_due'], $s['refunded'], number_format($s['collected'])
        ));
    }

    // ───────────────────────────── setup ─────────────────────────────

    private function seedTypeSettings(): void
    {
        $now = DemoKit::now();
        foreach (self::TYPES as $key => $c) {
            $row = DemoKit::filter('admin_request_types', [
                'university_id' => $this->uniId, 'type_key' => $key, 'enabled' => 1, 'price' => $c['price'], 'currency' => 'EGP',
                'approval' => $c['approval'], 'validity_days' => $c['validity'], 'processing_days' => $c['proc'], 'payment_days' => $c['pay'],
                'max_copies' => $c['copies'], 'requires_purpose' => $c['purpose'], 'updated_by_user_id' => $this->uniUserId,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('admin_request_types')->updateOrInsert(['university_id' => $this->uniId, 'type_key' => $key], $row);
        }
    }

    private function loadShared(): void
    {
        if (DemoKit::has('fee_methods')) {
            foreach (DB::table('fee_methods')->where('university_id', $this->uniId)->where('active', 1)->get() as $m) {
                $this->methods[(string) $m->kind][] = $m;
            }
        }
        foreach (DB::table('faculties')->where('university_id', $this->uniId)->get(['id', 'user_id']) as $f) {
            $this->facs[(int) $f->id] = ['id' => (int) $f->id, 'user_id' => (int) $f->user_id];
        }
        $this->owed = DB::table('student_fees')->whereIn('status', ['unpaid', 'partial'])
            ->whereNotIn('fee_item_id', DB::table('fee_items')->where('source', 'admin_req')->select('id'))
            ->groupBy('student_id')->selectRaw('student_id, count(*) as n')->pluck('n', 'student_id')->map(fn ($v) => (int) $v)->all();
        if (DemoKit::has('course_final_grades')) {
            $this->graded = DB::table('course_final_grades')->where('status', 'published')->distinct()->pluck('student_id')
                ->mapWithKeys(fn ($v) => [(int) $v => true])->all();
        }
    }

    /** @return array<int,array<string,mixed>> */
    private function loadStudents(): array
    {
        $rows = DB::table('students as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('student_personal_data as p', 'p.student_id', '=', 's.id')
            ->where('s.university_id', $this->uniId)->whereNotNull('s.faculty_id')
            ->orderBy('s.id')
            ->get(['s.id', 's.user_id', 's.student_number', 's.faculty_id', 's.academic_status', 'p.gender']);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int) $r->id, 'user_id' => (int) $r->user_id, 'number' => (string) $r->student_number, 'faculty_id' => (int) $r->faculty_id,
                'status' => (string) ($r->academic_status ?: 'active'), 'gender' => $r->gender ?: 'male'];
        }

        return $out;
    }

    // ───────────────────────────── per student ─────────────────────────────

    private function seedStudent(array $s): void
    {
        $state = $s['status'];
        $active = in_array($state, ['active', 'ready'], true) || !in_array($state, ['graduated', 'suspended', 'withdrawn', 'dismissed'], true);

        $n = DemoKit::weighted([0 => 62, 1 => 25, 2 => 9, 3 => 4]);
        if (!$active && $state !== 'graduated') {
            $n = DemoKit::chance(15) ? 1 : 0;
        }
        if ($n === 0) {
            return;
        }

        $types = $this->allowedTypes($s, $state);
        if ($types === []) {
            return;
        }
        $used = [];
        for ($i = 0; $i < $n; $i++) {
            $weights = array_diff_key($types, array_flip($used));
            if ($weights === []) {
                break;
            }
            $type = DemoKit::weighted($weights);
            $used[] = $type;
            $scenario = $this->pickScenario($type, $state);
            $this->buildRequest($s, $type, $scenario);
        }
    }

    /** @return array<string,int> type => weight (بعد تطبيق أهلية كل نوع) */
    private function allowedTypes(array $s, string $state): array
    {
        $w = ['enrollment_certificate' => 40, 'transcript' => 15, 'statement' => 20, 'military_deferment' => 10, 'good_conduct' => 6, 'clearance' => 9];
        if ($state === 'graduated') {
            unset($w['enrollment_certificate'], $w['military_deferment']);
            $w['transcript'] = 40;
            $w['good_conduct'] = 20;
            $w['clearance'] = 15;
        } elseif (in_array($state, ['suspended', 'withdrawn', 'dismissed'], true)) {
            $w = ['enrollment_certificate' => 50, 'good_conduct' => 25, 'statement' => 25];
        }
        if ($s['gender'] === 'female') {
            unset($w['military_deferment']);
        }
        if (empty($this->graded[$s['id']])) {
            unset($w['transcript']);
        }
        if (($this->owed[$s['id']] ?? 0) > 0) {
            unset($w['clearance']);
        }

        return $w;
    }

    private function pickScenario(string $type, string $state): string
    {
        if (in_array($state, ['suspended', 'withdrawn', 'dismissed'], true)) {
            return DemoKit::weighted(['rejected_paid' => 55, 'at_faculty' => 20, 'cancelled_unpaid' => 25]);
        }
        $sc = DemoKit::weighted(self::SCENARIOS);
        if ($sc === 'at_university' && self::TYPES[$type]['approval'] === 'faculty') {
            $sc = 'at_faculty';
        }
        if ($state === 'graduated' && in_array($sc, ['at_faculty', 'at_university'], true)) {
            $sc = 'issued';
        }

        return $sc;
    }

    // ───────────────────────────── build one request ─────────────────────────────

    private function buildRequest(array $s, string $type, string $sc): void
    {
        $cfg = self::TYPES[$type];
        $copies = DemoKit::chance(80) ? 1 : min($cfg['copies'], DemoKit::rand(2, 3));
        $amount = (float) ($cfg['price'] * $copies);
        $facId = $s['faculty_id'];
        $facUser = $this->facs[$facId]['user_id'] ?? $this->uniUserId;
        $twoStage = $cfg['approval'] === 'faculty_university';

        $purpose = ($type === 'statement' || $cfg['purpose'] || DemoKit::chance(25)) ? DemoKit::pick(self::PURPOSES) : null;
        $message = DemoKit::pick(self::MESSAGES);
        $lang = DemoKit::weighted(['ar' => 70, 'en' => 18, 'both' => 12]);

        $payDays = $cfg['pay'];
        $hour = 3600;
        $day = 86400;

        // ── الأوقات ──
        $created = $this->refTs - $hour;
        $paidTs = null;       // وقت تأكيد الدفع
        $payAt = null;        // وقت رفع إخطار الدفع
        switch ($sc) {
            case 'issued':
            case 'issued_revoked':
                $created = $this->refTs - DemoKit::rand(2, $sc === 'issued' ? 170 : 120) * $day - DemoKit::rand(0, 20) * $hour;
                break;
            case 'at_faculty':
            case 'at_university':
            case 'waived_pending':
                $created = $this->refTs - DemoKit::rand(8, 6 * 24) * $hour;
                break;
            case 'awaiting':
            case 'awaiting_review':
            case 'awaiting_rejproof':
                $created = $this->refTs - DemoKit::rand(2, $payDays * 24 - 6) * $hour;
                break;
            case 'rejected_paid':
                $created = $this->refTs - DemoKit::rand(3, 90) * $day - DemoKit::rand(0, 20) * $hour;
                break;
            case 'cancelled_unpaid':
            case 'cancelled_paid':
                $created = $this->refTs - DemoKit::rand(2, 100) * $day - DemoKit::rand(0, 20) * $hour;
                break;
            case 'expired':
                $created = $this->refTs - ($payDays + DemoKit::rand(1, 60)) * $day - DemoKit::rand(0, 20) * $hour;
                break;
        }
        $dueTs = $created + $payDays * $day;

        $paidScenarios = ['issued', 'issued_revoked', 'at_faculty', 'at_university', 'rejected_paid', 'cancelled_paid'];
        if (in_array($sc, $paidScenarios, true)) {
            $payAt = min($this->refTs - 2 * $hour, $created + DemoKit::rand(1, 30) * $hour);
            $paidTs = min($this->refTs - $hour, $payAt + DemoKit::rand(1, 20) * $hour);
        } elseif ($sc === 'waived_pending') {
            $paidTs = min($this->refTs - $hour, $created + DemoKit::rand(2, 12) * $hour);
        }
        $slaTs = $paidTs ? $paidTs + $cfg['proc'] * $day : null;

        // ── ids ──
        $rid = ++$this->rid;
        $itemId = ++$this->itemId;
        $feeId = ++$this->feeId;
        $ref = 'AR-' . gmdate('Y', $created) . '-' . str_pad((string) $rid, 6, '0', STR_PAD_LEFT);
        $label = $cfg['ar'] . ($copies > 1 ? " × {$copies}" : '');
        $ts = fn (?int $t) => $t ? gmdate('Y-m-d H:i:s', $t) : null;

        // ── حالة المطالبة ──
        $feeStatus = 'unpaid';
        $paidAmount = 0.0;
        $waiveNote = null;
        if (in_array($sc, $paidScenarios, true)) {
            $feeStatus = 'paid';
            $paidAmount = $amount;
        } elseif ($sc === 'cancelled_unpaid') {
            $feeStatus = 'waived';
            $waiveNote = 'الطالب ألغى الطلب الإداري';
        } elseif ($sc === 'expired') {
            $feeStatus = 'waived';
            $waiveNote = 'انتهت مهلة سداد الطلب الإداري';
        } elseif ($sc === 'waived_pending') {
            $feeStatus = 'waived';
            $waiveNote = DemoKit::pick(['إعفاء من رسوم المستند - طالب بمنحة تفوق', 'إعفاء بقرار عميد الكلية - حالة اجتماعية', 'إعفاء لأبناء العاملين بالجامعة']);
        }

        $this->bufItems[] = [
            'id' => $itemId, 'university_id' => $this->uniId, 'faculty_id' => $facId, 'name' => "{$label} — {$ref}", 'kind' => 'service',
            'amount' => $amount, 'currency' => 'EGP', 'due_on' => gmdate('Y-m-d', $dueTs), 'due_at' => $ts($dueTs),
            'description' => "رسوم إصدار مستند: {$cfg['ar']} (طلب {$ref})", 'pricing_mode' => 'fixed', 'apply_discounts' => 0,
            'late_type' => 'none', 'late_value' => 0, 'grace_days' => 0, 'remind_days' => 1, 'send_email' => 1, 'source' => 'admin_req',
            'created_by_user_id' => $s['user_id'], 'created_at' => $ts($created), 'updated_at' => $ts($created),
        ];
        $this->bufFees[] = [
            'id' => $feeId, 'fee_item_id' => $itemId, 'student_id' => $s['id'], 'amount' => $amount, 'paid_amount' => $paidAmount,
            'due_on' => gmdate('Y-m-d', $dueTs), 'due_at' => $ts($dueTs), 'status' => $feeStatus, 'waive_note' => $waiveNote,
            'issued_email_at' => $ts($created), 'created_at' => $ts($created), 'updated_at' => $ts($paidTs ?? $created),
        ];
        $this->bufLines[] = ['student_fee_id' => $feeId, 'kind' => 'base', 'label' => null, 'amount' => $amount, 'meta' => null,
            'created_at' => $ts($created), 'updated_at' => $ts($created)];

        // ── الدفعات ──
        if ($payAt) {
            $this->addPayment($s, $feeId, $amount, 'confirmed', $payAt, $paidTs, $facUser);
            $this->st['collected'] += (int) $amount;
        }
        if ($sc === 'awaiting_review') {
            $this->addPayment($s, $feeId, $amount, 'pending', min($this->refTs - $hour, $created + DemoKit::rand(1, 20) * $hour), null, $facUser);
        }
        if ($sc === 'awaiting_rejproof') {
            $at = min($this->refTs - 3 * $hour, $created + DemoKit::rand(1, 10) * $hour);
            $this->addPayment($s, $feeId, $amount, 'rejected', $at, min($this->refTs - $hour, $at + DemoKit::rand(1, 8) * $hour), $facUser,
                DemoKit::pick(['الإيصال غير واضح، برجاء رفع صورة أوضح.', 'المبلغ في الإيصال لا يطابق قيمة المطالبة.', 'لم يصل التحويل لحساب الجامعة حتى الآن.']));
        }
        if ($sc === 'cancelled_unpaid' && DemoKit::chance(35)) {
            $at = min($this->refTs - 3 * $hour, $created + DemoKit::rand(1, 10) * $hour);
            $this->addPayment($s, $feeId, $amount, 'rejected', $at, $at + 2 * $hour, $facUser, 'الطالب ألغى الطلب');
        }

        // ── الطلب ──
        $status = 'pending';
        $stage = $twoStage || $cfg['approval'] === 'faculty' ? 'faculty' : 'university';
        $decided = null;
        $decidedBy = null;
        $decidedRole = null;
        $decisionNote = null;
        $issuedAt = null;
        $validUntil = null;
        $docNo = $token = null;
        $snapshot = null;
        $downloads = 0;
        $lastDl = null;
        $verifs = 0;
        $lastVer = null;
        $revokedAt = $revokedReason = $revokedBy = null;
        $refundStatus = $refundNote = $refundedAt = null;
        $refundAmount = 0.0;
        $events = [['user_id' => $s['user_id'], 'role' => 'student', 'action' => 'submitted', 'note' => $message, 'at' => $created]];
        $feeAmountCol = $amount;
        $paymentDue = $ts($dueTs);
        $sla = $ts($slaTs);
        $paidAtCol = $ts($paidTs);

        switch ($sc) {
            case 'awaiting':
            case 'awaiting_review':
            case 'awaiting_rejproof':
                $status = 'awaiting_payment';
                $sla = null;
                $paidAtCol = null;
                break;
            case 'expired':
                $status = 'expired';
                $sla = null;
                $paidAtCol = null;
                $events[] = ['user_id' => null, 'role' => 'system', 'action' => 'expired', 'note' => 'انتهت مهلة سداد المطالبة', 'at' => $dueTs + DemoKit::rand(1, 6) * $hour];
                break;
            case 'cancelled_unpaid':
                $status = 'cancelled';
                $sla = null;
                $paidAtCol = null;
                $events[] = ['user_id' => $s['user_id'], 'role' => 'student', 'action' => 'cancelled', 'note' => null, 'at' => min($this->refTs - $hour, $created + DemoKit::rand(2, 40) * $hour)];
                break;
            case 'waived_pending':
                $events[] = ['user_id' => null, 'role' => 'system', 'action' => 'payment_confirmed', 'note' => 'المطالبة اتعفت من الإدارة', 'at' => $paidTs];
                $feeAmountCol = $amount;
                break;
            default:
                $events[] = ['user_id' => null, 'role' => 'system', 'action' => 'payment_confirmed', 'note' => null, 'at' => $paidTs];
        }

        $reviewStart = $paidTs ? $paidTs + DemoKit::rand(1, 10) * $hour : null;
        $forwardAt = null;
        $dRole = $twoStage ? 'university' : 'faculty';
        $dUser = $twoStage ? $this->uniUserId : $facUser;

        if (in_array($sc, ['at_university'], true)) {
            $stage = 'university';
            $forwardAt = min($this->refTs - $hour, $reviewStart);
            $events[] = ['user_id' => $facUser, 'role' => 'faculty', 'action' => 'forwarded', 'note' => null, 'at' => $forwardAt];
        }

        if (in_array($sc, ['issued', 'issued_revoked'], true)) {
            $stage = $twoStage ? 'university' : 'faculty';
            if ($twoStage) {
                $forwardAt = $reviewStart;
                $events[] = ['user_id' => $facUser, 'role' => 'faculty', 'action' => 'forwarded', 'note' => null, 'at' => $forwardAt];
            }
            $issueTs = min($this->refTs - $hour, ($forwardAt ?? $reviewStart) + DemoKit::rand(2, 40) * $hour);
            $status = 'approved';
            $decided = $issueTs;
            $decidedBy = $dUser;
            $decidedRole = $dRole;
            $decisionNote = DemoKit::chance(25) ? DemoKit::pick(['تمت الموافقة.', 'تم الاعتماد والإصدار.', 'مستوفي للشروط.']) : null;
            $issuedAt = $issueTs;
            $docNo = sprintf('DOC-%s-%s-%06d', $cfg['prefix'], gmdate('Y', $issueTs), $rid);
            $token = substr(md5('uip-demo-doc-' . $rid), 0, 32);
            $validUntil = gmdate('Y-m-d', $issueTs + $cfg['validity'] * $day);
            $events[] = ['user_id' => $dUser, 'role' => $dRole, 'action' => 'approved', 'note' => $decisionNote, 'at' => $issueTs];
            $snapshot = $this->snapshot($rid, $ref, $type, $purpose, $copies, $created, $s, $dUser, $dRole, $issueTs);
            $downloads = DemoKit::weighted([0 => 20, 1 => 40, 2 => 25, 3 => 10, 5 => 5]);
            if ($downloads > 0) {
                $lastDl = $ts(min($this->refTs, $issueTs + DemoKit::rand(1, 60) * $hour));
            }
            if (DemoKit::chance(35)) {
                $verifs = DemoKit::rand(1, 4);
                $lastVer = $ts(min($this->refTs, $issueTs + DemoKit::rand(2, 200) * $hour));
            }
            if ($sc === 'issued_revoked') {
                $rv = min($this->refTs - $hour, $issueTs + DemoKit::rand(24, 20 * 24) * $hour);
                $revokedAt = $ts($rv);
                $revokedReason = DemoKit::pick(['صدر المستند بالخطأ ببيانات غير صحيحة.', 'تغيّرت حالة قيد الطالب بعد الإصدار.', 'بناءً على طلب الطالب لإعادة الإصدار.']);
                $revokedBy = $dUser;
                $events[] = ['user_id' => $dUser, 'role' => $dRole, 'action' => 'revoked', 'note' => $revokedReason, 'at' => $rv];
                $this->st['revoked']++;
            }
        }

        if ($sc === 'rejected_paid') {
            $rejTs = min($this->refTs - $hour, $reviewStart + DemoKit::rand(2, 48) * $hour);
            $status = 'rejected';
            $decided = $rejTs;
            $decidedBy = $facUser;
            $decidedRole = 'faculty';
            $decisionNote = DemoKit::pick(self::REJECT_NOTES);
            $events[] = ['user_id' => $facUser, 'role' => 'faculty', 'action' => 'rejected', 'note' => $decisionNote, 'at' => $rejTs];
            $this->refund($refundStatus, $refundNote, $refundedAt, $refundAmount, $amount, $rejTs, $facUser, $events);
        }

        if ($sc === 'cancelled_paid') {
            $cTs = min($this->refTs - $hour, $paidTs + DemoKit::rand(1, 40) * $hour);
            $status = 'cancelled';
            $events[] = ['user_id' => $s['user_id'], 'role' => 'student', 'action' => 'cancelled', 'note' => null, 'at' => $cTs];
            $this->refund($refundStatus, $refundNote, $refundedAt, $refundAmount, $amount, $cTs, $facUser, $events);
        }

        // ── إحصاءات ──
        $this->st['requests']++;
        match (true) {
            $status === 'approved' => $this->st['issued']++,
            $status === 'pending' => $this->st['pending']++,
            $status === 'awaiting_payment' => $this->st['awaiting']++,
            $status === 'rejected' => $this->st['rejected']++,
            $status === 'cancelled' => $this->st['cancelled']++,
            default => $this->st['expired']++,
        };

        $this->bufReq[] = [
            'id' => $rid, 'ref_no' => $ref, 'student_id' => $s['id'], 'university_id' => $this->uniId, 'faculty_id' => $facId, 'type' => $type,
            'status' => $status, 'stage' => $stage, 'purpose' => $purpose, 'message' => $message, 'copies' => $copies, 'doc_lang' => $lang,
            'decided_by_user_id' => $decidedBy, 'decided_by_role' => $decidedRole, 'decision_note' => $decisionNote, 'decided_at' => $ts($decided),
            'student_fee_id' => $feeId, 'fee_item_id' => $itemId, 'fee_amount' => $feeAmountCol, 'payment_due_at' => $paymentDue,
            'paid_at' => $paidAtCol, 'sla_due_at' => $sla,
            'document_no' => $docNo, 'verify_token' => $token, 'issued_at' => $ts($issuedAt), 'issued_by_user_id' => $issuedAt ? $decidedBy : null,
            'valid_until' => $validUntil, 'doc_snapshot' => $snapshot, 'downloads' => $downloads, 'last_downloaded_at' => $lastDl,
            'revoked_at' => $revokedAt, 'revoked_reason' => $revokedReason, 'revoked_by_user_id' => $revokedBy,
            'refund_status' => $refundStatus, 'refund_note' => $refundNote, 'refunded_at' => $refundedAt, 'refund_amount' => $refundAmount,
            'verifications' => $verifs, 'last_verified_at' => $lastVer,
            'created_at' => $ts($created), 'updated_at' => $ts(max($created, (int) ($decided ?? $paidTs ?? $created))),
        ];

        usort($events, fn ($a, $b) => $a['at'] <=> $b['at']);
        foreach ($events as $e) {
            $this->bufEvents[] = ['request_id' => $rid, 'user_id' => $e['user_id'], 'role' => $e['role'], 'action' => $e['action'], 'note' => $e['note'],
                'created_at' => $ts(min($this->refTs, (int) $e['at']))];
        }
    }

    /** استرداد: مستحق (لسه) أو مسجّل (اتصرف). بيحدّث الأحداث والعدّادات. */
    private function refund(&$status, &$note, &$at, &$amountCol, float $amount, int $from, int $by, array &$events): void
    {
        $amountCol = $amount;
        if (DemoKit::chance(55)) {
            $status = 'refunded';
            $note = DemoKit::pick(['تم رد المبلغ نقدًا بالخزينة.', 'تم التحويل على حساب الطالب.', 'تم الرد عبر إنستاباي.']);
            $rt = min($this->refTs - 3600, $from + DemoKit::rand(24, 10 * 24) * 3600);
            $at = gmdate('Y-m-d H:i:s', $rt);
            $events[] = ['user_id' => $by, 'role' => 'faculty', 'action' => 'refunded', 'note' => $note, 'at' => $rt];
            $this->st['refunded']++;
        } else {
            $status = 'due';
            $this->st['refund_due']++;
        }
    }

    // ───────────────────────────── payment row ─────────────────────────────

    private function addPayment(array $s, int $feeId, float $amount, string $status, int $at, ?int $decidedTs, int $decider, ?string $note = null): void
    {
        $method = $status === 'confirmed'
            ? DemoKit::weighted(['bank_transfer' => 35, 'instapay' => 30, 'wallet' => 12, 'cash' => 23])
            : DemoKit::weighted(['bank_transfer' => 45, 'instapay' => 35, 'wallet' => 20]);
        $mlist = $this->methods[$method] ?? [];
        $mrow = $mlist ? $mlist[DemoKit::rand(0, count($mlist) - 1)] : null;
        $id = ++$this->payId;

        $reference = match ($method) {
            'cash' => 'CASH-' . gmdate('ymd', $at) . '-' . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT),
            'instapay' => 'IPN' . str_pad((string) mt_rand(0, 9999999999), 10, '0', STR_PAD_LEFT),
            'wallet' => 'VC' . str_pad((string) mt_rand(0, 9999999999), 10, '0', STR_PAD_LEFT),
            default => 'TRX' . str_pad((string) mt_rand(0, 999999999), 9, '0', STR_PAD_LEFT),
        };
        if ($method === 'cash' && $status === 'confirmed') {
            $decidedTs = $at;
        }

        $row = [
            'id' => $id, 'student_fee_id' => $feeId, 'student_id' => $s['id'], 'amount' => $amount, 'method' => $method, 'reference' => $reference,
            'note' => $method === 'cash' ? 'دفع نقدي بالخزينة' : DemoKit::pick([null, null, 'رسوم مستند إداري', 'سداد رسوم طلب - ' . $s['number']]),
            'status' => $status, 'receipt_no' => $status === 'confirmed' ? 'RC-' . gmdate('Y', $decidedTs ?? $at) . '-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT) : null,
            'recorded_by_user_id' => ($status === 'confirmed' && $method === 'cash') ? $decider : $s['user_id'],
            'decision_note' => $status === 'rejected' ? $note : null,
            'decided_at' => $decidedTs ? gmdate('Y-m-d H:i:s', $decidedTs) : null,
            'created_at' => gmdate('Y-m-d H:i:s', $at), 'updated_at' => gmdate('Y-m-d H:i:s', $decidedTs ?? $at),
            'method_id' => $mrow ? (int) $mrow->id : null,
        ];

        if ($method !== 'cash') {
            $img = DemoReceiptImage::make([
                'method' => $method, 'amount' => $amount, 'reference' => $reference, 'date' => gmdate('Y-m-d H:i', $at),
                'student' => $s['number'], 'to' => $mrow ? ($mrow->account_number ?: $mrow->label) : 'UIPE University',
            ], ++$this->imgN);
            if ($img) {
                $row += ['proof_path' => $img['path'], 'proof_name' => $img['name'], 'proof_mime' => $img['mime'], 'proof_size' => $img['size']];
                $this->st['proofs']++;
            }
        }
        $this->bufPays[] = $row;
        $this->st['payments']++;
    }

    // ───────────────────────────── document snapshot ─────────────────────────────

    /** نسخة ثابتة من بيانات المستند وقت الإصدار (بنفس بنية AdminRequestDocumentService::buildSnapshot). */
    private function snapshot(int $rid, string $ref, string $type, ?string $purpose, int $copies, int $created, array $s, int $issuerUserId, string $role, int $issueTs): ?string
    {
        try {
            $u = DB::table('users')->where('id', $issuerUserId)->first(['full_name', 'name_ar', 'name_en']);
            $issuer = ['name_ar' => $u->name_ar ?? ($u->full_name ?? null), 'name_en' => $u->name_en ?? ($u->full_name ?? null), 'role' => $role];
            $r = (object) ['id' => $rid, 'student_id' => $s['id'], 'university_id' => $this->uniId, 'ref_no' => $ref, 'type' => $type,
                'purpose' => $purpose, 'copies' => $copies, 'created_at' => gmdate('Y-m-d H:i:s', $created)];
            $snap = app(\App\Services\AdminRequestDocumentService::class)->buildSnapshot($r, $issuer, app(\App\Services\GradingService::class));
            $snap['issued_on'] = gmdate('Y-m-d', $issueTs);

            return json_encode($snap, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            $this->command?->warn('  تعذّر بناء snapshot لطلب ' . $ref . ': ' . $e->getMessage());

            return null;
        }
    }
}
