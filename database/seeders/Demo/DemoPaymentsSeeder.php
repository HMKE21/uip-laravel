<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الجزء 3-ب: إصدار المصاريف على الطلاب + الأقساط + الدفعات + الإيصالات + الغرامات
 *
 * بيشتغل بنفس منطق FeePricingService/FeeService (تسعير بالساعة، الخصومات، الأقساط، غرامة التأخير، توزيع المدفوع على الأقساط)
 * فالأرقام المتخزّنة تطابق اللي المنصة هتحسبه لو اتفتحت الصفحة (applyLateFees ما بيغيّرش حاجة).
 *
 * توزيع الطلاب على «سلوك السداد»:
 *   ملتزم (59%) · متأخر بيسدد بغرامة (10%) · متعثر مش بيسدد (9%) · سداد جزئي (8%) · إخطار دفع منتظر التأكيد (7%) · إخطار مرفوض ثم مؤكَّد (4%) · معفى (3%)
 * أنواع الدفع: تحويل بنكي / إنستاباي / محفظة (بصورة إيصال PNG) / نقدي بالخزينة (إيصال المنصة بس).
 *
 * اللي بيتولّد لكل طالب (حسب حالته): الفصل الثاني 2025/2026 · القيد السنوي · الفصل الأول 2026/2027 (بالساعات + أقساط)
 *   · الخدمات والتأمين · الفصل الثاني 2026/2027 (قادم) · رسوم التخرج (للجاهزين) · الصيفي 2026 (للمسجلين فيه)
 *
 * المرجع الزمني ثابت: 2026-12-11 (زي باقي الـ Demo seeders).
 * لازم يشتغل بعد DemoFeesSeeder و DemoGradesSeeder.
 */
class DemoPaymentsSeeder extends Seeder
{
    private const REF = '2026-12-11 12:00:00';

    private int $uniId = 0;
    private int $uniUserId = 0;
    private int $refTs = 0;
    private int $imgN = 0;

    /** @var array<string,int> kind => id (الجامعة) و "fid:kind" => id (الكلية) */
    private array $methodIds = [];
    /** @var array<int,object> */
    private array $methodRows = [];
    /** @var array<int,array<int,int>> discount_id => [student_id => 1] */
    private array $manual = [];
    private $discounts;

    /** @var array<int,array<string,mixed>> */
    private array $bufLines = [];
    private array $bufInst = [];

    private array $st = ['fees' => 0, 'paid' => 0, 'partial' => 0, 'unpaid' => 0, 'waived' => 0, 'overdue' => 0, 'pay_conf' => 0, 'pay_pend' => 0, 'pay_rej' => 0, 'proofs' => 0, 'collected' => 0, 'penalties' => 0, 'installments' => 0];

    public function run(): void
    {
        DemoKit::seed(20261219);
        DemoKit::flush();
        $this->command?->info('▶ Demo Payments: إصدار المصاريف والأقساط والدفعات والإيصالات');

        foreach (['fee_items', 'student_fees', 'fee_payments', 'fee_lines', 'fee_installments', 'fee_plans', 'fee_methods'] as $t) {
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

        $t1Ids = DB::table('fee_items')->where('university_id', $this->uniId)->where('name', 'like', '%الفصل الدراسي الأول 2026/2027%')->pluck('id');
        if ($t1Ids->isEmpty()) {
            $this->command?->error('بنود المصاريف مش موجودة — شغّل DemoFeesSeeder الأول.');

            return;
        }
        if (DB::table('student_fees')->whereIn('fee_item_id', $t1Ids)->exists()) {
            $this->command?->warn('المصاريف الوهمية متصدّرة بالفعل — تم التخطي.');

            return;
        }

        DB::transaction(function () {
            $this->loadShared();
            foreach ($this->loadFaculties() as $key => $f) {
                $this->seedFaculty($key, $f);
            }
        });

        $s = $this->st;
        $this->command?->info(sprintf(
            '✓ مستحقات: %d (مسدّد %d · جزئي %d · غير مسدّد %d · معفى %d · متأخر %d) | أقساط: %d | دفعات: مؤكدة %d · منتظرة %d · مرفوضة %d | صور إيصالات: %d | محصّل: %s ج | غرامات: %s ج',
            $s['fees'], $s['paid'], $s['partial'], $s['unpaid'], $s['waived'], $s['overdue'], $s['installments'],
            $s['pay_conf'], $s['pay_pend'], $s['pay_rej'], $s['proofs'], number_format($s['collected'] / 100), number_format($s['penalties'] / 100)
        ));
    }

    // ───────────────────────────── loading ─────────────────────────────

    private function loadFaculties(): array
    {
        $out = [];
        foreach (DemoCatalog::faculties() as $key => $f) {
            $row = DB::table('faculties')->where('university_id', $this->uniId)->where('code', $f['code'])->first(['id', 'user_id']);
            if ($row) {
                $out[$key] = $f + ['id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'key' => $key];
            }
        }

        return $out;
    }

    private function loadShared(): void
    {
        $this->methodRows = DB::table('fee_methods')->where('university_id', $this->uniId)->where('active', 1)->get()->all();
        foreach ($this->methodRows as $m) {
            $this->methodIds[((int) ($m->faculty_id ?? 0)) . ':' . $m->kind] = (int) $m->id;
        }
        $this->discounts = DB::table('fee_discounts')->where('university_id', $this->uniId)->where('active', 1)->orderBy('id')->get();
        foreach ($this->discounts->where('condition', 'manual') as $d) {
            $this->manual[(int) $d->id] = DB::table('fee_discount_students')->where('discount_id', $d->id)->pluck('student_id')->mapWithKeys(fn ($v) => [(int) $v => 1])->all();
        }
    }

    /** @return array<string,object> slot => fee_items row */
    private function loadItems(array $f): array
    {
        $out = [];
        foreach (DemoFeeCatalog::items($f['key']) as $slot => $it) {
            $row = DB::table('fee_items')->where('university_id', $this->uniId)->where('faculty_id', $f['id'])->where('name', $it['name'])->first();
            if ($row) {
                $out[$slot] = $row;
            }
        }

        return $out;
    }

    /** @return array<int,array{id:int,rows:array}> */
    private function loadPlans(int $itemId): array
    {
        $out = [];
        foreach (DB::table('fee_plans')->where('fee_item_id', $itemId)->where('active', 1)->orderBy('sort_order')->get() as $p) {
            $out[] = ['id' => (int) $p->id, 'rows' => (array) json_decode((string) $p->rows, true)];
        }

        return $out;
    }

    // ───────────────────────────── faculty ─────────────────────────────

    private function seedFaculty(string $key, array $f): void
    {
        $items = $this->loadItems($f);
        if (!isset($items['t1'], $items['hist2'], $items['reg'])) {
            $this->command?->warn('  • ' . $f['short_ar'] . ': بنود ناقصة — تم التخطي.');

            return;
        }
        $plans = ['t1' => $this->loadPlans((int) $items['t1']->id), 't2' => isset($items['t2']) ? $this->loadPlans((int) $items['t2']->id) : []];

        $students = DB::table('students as s')->leftJoin('graduation_records as g', 'g.student_id', '=', 's.id')
            ->where('s.faculty_id', $f['id'])->orderBy('s.id')
            ->get(['s.id', 's.user_id', 's.academic_year', 's.gpa', 's.department_id', 's.faculty_id', 's.academic_status', 's.earned_hours', 's.student_number', 'g.graduation_date']);
        $ids = $students->pluck('id')->map(fn ($v) => (int) $v)->all();
        $hours = $this->hoursMap($ids);
        $summer = $this->summerHours($ids);

        $before = $this->st['fees'];
        foreach ($students as $row) {
            $this->seedStudent($f, $items, $plans, $row, (int) ($hours[(int) $row->id] ?? 0), (int) ($summer[(int) $row->id] ?? 0));
            if (count($this->bufLines) > 1500) {
                $this->flushBuffers();
            }
        }
        $this->flushBuffers();
        $this->command?->line('  • ' . $f['ar'] . ': ' . ($this->st['fees'] - $before) . ' مستحق');
    }

    private function hoursMap(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = DB::table('course_enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
                ->whereIn('e.student_id', $chunk)->where('c.status', 'active')->where('e.source', '!=', 'summer')
                ->groupBy('e.student_id')->selectRaw('e.student_id as sid, sum(c.credit_hours) as h')->get();
            foreach ($rows as $r) {
                $out[(int) $r->sid] = (int) $r->h;
            }
        }

        return $out;
    }

    private function summerHours(array $ids): array
    {
        if (!DemoKit::has('summer_registrations') || !DemoKit::has('summer_terms')) {
            return [];
        }
        $term = DB::table('summer_terms')->where('university_id', $this->uniId)->where('name', 'الفصل الصيفي 2026')->value('id');
        if (!$term) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $rows = DB::table('summer_registrations as r')->join('courses as c', 'c.id', '=', 'r.course_id')
                ->where('r.term_id', $term)->where('r.status', 'approved')->whereIn('r.student_id', $chunk)
                ->groupBy('r.student_id')->selectRaw('r.student_id as sid, sum(c.credit_hours) as h')->get();
            foreach ($rows as $r) {
                $out[(int) $r->sid] = (int) $r->h;
            }
        }

        return $out;
    }

    // ───────────────────────────── student ─────────────────────────────

    private function seedStudent(array $f, array $items, array $plans, object $row, int $hours, int $summerHours): void
    {
        $s = ['id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'number' => (string) $row->student_number];
        $status = (string) $row->academic_status;
        $year = (int) $row->academic_year;
        $ready = $status === 'active' && (int) $row->earned_hours >= (int) $f['hours'];
        $studying = $status === 'active' && !$ready;
        $graduatedNow = $status === 'graduated' && $row->graduation_date && substr((string) $row->graduation_date, 0, 4) === '2026';

        $profile = DemoKit::weighted(['good' => 59, 'late' => 10, 'delinquent' => 9, 'partial' => 8, 'pending' => 7, 'rejected' => 4, 'waived' => 3]);

        // الفصل الثاني 2025/2026
        if (isset($items['hist2'])) {
            $b = null;
            if ($graduatedNow || $status === 'withdrawn' || $ready || ($studying && $year >= 2)) {
                $b = DemoKit::chance(96) ? 'good' : 'late';
            } elseif ($status === 'suspended') {
                $b = DemoKit::weighted(['delinquent' => 55, 'partial' => 25, 'good' => 20]);
            } elseif ($status === 'dismissed') {
                $b = DemoKit::weighted(['delinquent' => 50, 'partial' => 20, 'good' => 30]);
            }
            if ($b) {
                $this->issue($f, $items['hist2'], $row, $s, 0, '2026-01-20 09:00:00', $b, null, $profile);
            }
        }

        // الصيفي 2026
        if ($summerHours > 0 && isset($items['summer'])) {
            $this->issue($f, $items['summer'], $row, $s, $summerHours, '2026-06-05 09:00:00', 'good', null, $profile);
        }

        if ($ready || $studying) {
            $map = $this->profileToBehavior($profile);
            // القيد السنوي + الخدمات
            if (isset($items['reg'])) {
                $this->issue($f, $items['reg'], $row, $s, 0, '2026-09-05 09:00:00', $map['single'], null, $profile);
            }
            if (isset($items['svc'])) {
                $this->issue($f, $items['svc'], $row, $s, 0, '2026-10-01 09:00:00', $map['single'], null, $profile);
            }
        }

        if ($studying) {
            if (isset($items['t1'])) {
                $plan = null;
                if ($profile !== 'waived') {
                    $pick = DemoKit::weighted(['none' => 58, '0' => 17, '1' => 15, '2' => 10]);
                    $plan = $pick === 'none' ? null : ($plans['t1'][(int) $pick] ?? null);
                }
                $this->issue($f, $items['t1'], $row, $s, $hours, '2026-09-12 09:00:00', $map['t1'], $plan, $profile);
            }
            if (isset($items['t2'])) {
                $plan = null;
                $b = 'none';
                if ($profile === 'waived') {
                    $b = 'waived';
                } elseif ($profile === 'pending' && DemoKit::chance(60)) {
                    $b = 'pending';
                } elseif ($profile === 'good' && DemoKit::chance(14)) {
                    $b = 'early';
                }
                if ($b !== 'waived') {
                    $pick = DemoKit::weighted(['none' => 78, '0' => 12, '1' => 10]);
                    $plan = $pick === 'none' ? null : ($plans['t2'][(int) $pick] ?? null);
                }
                $this->issue($f, $items['t2'], $row, $s, 0, '2026-12-01 09:00:00', $b, $plan, $profile);
            }
        }

        if ($ready && isset($items['grad'])) {
            $r = mt_rand(1, 100);
            $b = $r <= 45 ? 'early' : ($r <= 65 ? 'pending' : 'none');
            $this->issue($f, $items['grad'], $row, $s, 0, '2026-12-01 09:00:00', $b, null, $profile);
        }
    }

    /** @return array{single:string,t1:string} */
    private function profileToBehavior(string $profile): array
    {
        return match ($profile) {
            'late' => ['single' => 'late', 't1' => 'late'],
            'delinquent' => ['single' => DemoKit::chance(50) ? 'delinquent' : 'rejected_only', 't1' => 'delinquent'],
            'partial' => ['single' => 'partial', 't1' => 'partial'],
            'pending' => ['single' => 'good', 't1' => 'pending'],
            'rejected' => ['single' => 'rejected', 't1' => 'rejected'],
            'waived' => ['single' => 'waived', 't1' => 'waived'],
            default => ['single' => 'good', 't1' => 'good'],
        };
    }

    // ───────────────────────────── issue one fee ─────────────────────────────

    private function issue(array $f, object $item, object $stu, array $s, int $hours, string $createdAt, string $b, ?array $plan, string $profile): void
    {
        $built = $this->build($item, $stu, $hours);
        if (!$built) {
            return;
        }
        $net = $built['net'];
        $createdTs = (int) strtotime($createdAt . ' UTC');
        $dueTs = (int) strtotime($item->due_at . ' UTC');

        if ($plan) {
            [$pays, $pen, $waived] = $this->simPlan($item, $net, $plan['rows'], $createdTs, $b);
            $amts = $this->split($net, array_column($plan['rows'], 'pct'));
            $dues = array_map(fn ($r) => (int) strtotime($r['due_at'] . ' UTC'), $plan['rows']);
        } else {
            [$pays, $pen, $waived] = $this->simSingle($item, $net, $dueTs, $createdTs, $b);
            $amts = $dues = [];
        }

        $total = $net + $pen;
        $confirmed = 0;
        foreach ($pays as $p) {
            if ($p['status'] === 'confirmed') {
                $confirmed += $p['amount'];
            }
        }
        if ($confirmed > $total) {              // أمان: المؤكَّد ما يتعدّاش الإجمالي
            $diff = $confirmed - $total;
            for ($i = count($pays) - 1; $i >= 0 && $diff > 0; $i--) {
                if ($pays[$i]['status'] === 'confirmed') {
                    $cut = min($diff, $pays[$i]['amount']);
                    $pays[$i]['amount'] -= $cut;
                    $diff -= $cut;
                }
            }
            $confirmed = $total;
        }
        $pays = array_values(array_filter($pays, fn ($p) => $p['amount'] > 0));

        $status = $waived ? 'waived' : ($confirmed <= 0 ? 'unpaid' : ($confirmed >= $total ? 'paid' : 'partial'));

        // موعد المستحق الفعلي (زي refreshDue)
        $effDue = $dueTs;
        if ($plan) {
            $left = $confirmed;
            $effDue = end($dues) ?: $dueTs;
            foreach ($amts as $i => $a) {
                $got = min($a, max(0, $left));
                $left -= $got;
                if ($a - $got > 0) {
                    $effDue = $dues[$i];
                    break;
                }
            }
        }
        $overdue = in_array($status, ['unpaid', 'partial'], true) && $effDue < $this->refTs;
        $remind = max(1, (int) ($item->remind_days ?? 3));

        $feeId = DemoKit::insert('student_fees', [
            'fee_item_id' => (int) $item->id, 'student_id' => $s['id'], 'amount' => $this->money($total), 'paid_amount' => $this->money($waived ? 0 : $confirmed),
            'due_on' => gmdate('Y-m-d', $effDue + 7200), 'due_at' => gmdate('Y-m-d H:i:s', $effDue), 'credit_hours' => $built['hours'],
            'status' => $status, 'plan_id' => $plan ? $plan['id'] : null,
            'waive_note' => $waived ? DemoKit::pick(['إعفاء كلي - منحة تفوق بقرار مجلس الكلية', 'إعفاء بقرار رئيس الجامعة - حالة اجتماعية (بحث اجتماعي معتمد)', 'إعفاء أبناء شهداء الواجب - مستندات مرفقة', 'منحة رياضية - بطل الجمهورية']) : null,
            'issued_email_at' => $createdAt, 'reminder_sent_at' => $effDue < $this->refTs ? gmdate('Y-m-d H:i:s', max($createdTs, $effDue - $remind * 86400)) : null,
            'overdue_sent_at' => $overdue ? gmdate('Y-m-d H:i:s', min($this->refTs, $effDue + 86400)) : null,
            'created_at' => $createdAt, 'updated_at' => $pays ? gmdate('Y-m-d H:i:s', end($pays)['at']) : $createdAt,
        ]);

        // سطور التفصيل
        $now = DemoKit::now();
        foreach ($built['lines'] as $ln) {
            $this->bufLines[] = ['student_fee_id' => $feeId, 'kind' => $ln['kind'], 'label' => $ln['label'], 'amount' => $this->money($ln['amount']),
                'meta' => $ln['meta'] ? json_encode($ln['meta'], JSON_UNESCAPED_UNICODE) : null, 'created_at' => $createdAt, 'updated_at' => $now];
        }
        if ($pen > 0) {
            $this->bufLines[] = ['student_fee_id' => $feeId, 'kind' => 'penalty', 'label' => null, 'amount' => $this->money($pen),
                'meta' => json_encode(['type' => $item->late_type, 'value' => (float) $item->late_value]), 'created_at' => $createdAt, 'updated_at' => $now];
            $this->st['penalties'] += $pen;
        }
        // الأقساط
        if ($plan) {
            foreach ($plan['rows'] as $i => $r) {
                $this->bufInst[] = ['student_fee_id' => $feeId, 'seq' => $i + 1, 'amount' => $this->money($amts[$i]), 'due_at' => $r['due_at'], 'created_at' => $createdAt, 'updated_at' => $now];
                $this->st['installments']++;
            }
        }
        foreach ($pays as $p) {
            $this->makePayment($f, $feeId, $s, $p, $item);
        }

        $this->st['fees']++;
        $this->st[$status]++;
        $this->st['collected'] += $waived ? 0 : $confirmed;
        if ($overdue) {
            $this->st['overdue']++;
        }
    }

    private function flushBuffers(): void
    {
        DemoKit::insertMany('fee_lines', $this->bufLines);
        DemoKit::insertMany('fee_installments', $this->bufInst);
        $this->bufLines = $this->bufInst = [];
    }

    // ───────────────────────────── pricing (نفس FeePricingService::build) ─────────────────────────────

    /** @return array{hours:?int,lines:array,gross:int,net:int}|null */
    private function build(object $item, object $stu, int $hours): ?array
    {
        $lines = [];
        $fixed = $this->cents($item->amount);
        $used = null;
        if (($item->pricing_mode ?? 'fixed') === 'per_credit') {
            $billable = $hours;
            if ($item->min_hours !== null) {
                $billable = max($billable, (int) $item->min_hours);
            }
            if ($item->max_hours !== null) {
                $billable = min($billable, (int) $item->max_hours);
            }
            if ($billable <= 0 && $fixed <= 0) {
                return null;
            }
            $used = $billable;
            $per = $this->cents($item->per_credit_amount);
            if ($fixed > 0) {
                $lines[] = ['kind' => 'base', 'label' => null, 'amount' => $fixed, 'meta' => ['part' => 'fixed']];
            }
            if ($billable > 0 && $per > 0) {
                $lines[] = ['kind' => 'base', 'label' => null, 'amount' => $billable * $per, 'meta' => ['part' => 'credit', 'hours' => $billable, 'rate' => $this->money($per), 'actual_hours' => $hours]];
            }
        } else {
            if ($fixed <= 0) {
                return null;
            }
            $lines[] = ['kind' => 'base', 'label' => null, 'amount' => $fixed, 'meta' => ['part' => 'fixed']];
        }
        $gross = array_sum(array_column($lines, 'amount'));
        if ($gross <= 0) {
            return null;
        }
        $off = 0;
        if ($item->apply_discounts) {
            foreach ($this->discounts as $d) {
                if ($d->faculty_id && (int) $d->faculty_id !== (int) $item->faculty_id) {
                    continue;
                }
                if ($d->applies_kind && $d->applies_kind !== $item->kind) {
                    continue;
                }
                if (!$this->discountApplies($d, $stu)) {
                    continue;
                }
                $cut = $d->type === 'percent' ? (int) round($gross * min(100, (float) $d->value) / 100) : $this->cents($d->value);
                $cut = min($cut, $gross - $off);
                if ($cut <= 0) {
                    continue;
                }
                $off += $cut;
                $lines[] = ['kind' => 'discount', 'label' => $d->name, 'amount' => -$cut, 'meta' => ['discount_id' => (int) $d->id, 'type' => $d->type, 'value' => (float) $d->value, 'note' => $d->note ?? null]];
            }
        }

        return ['hours' => $used, 'lines' => $lines, 'gross' => $gross, 'net' => $gross - $off];
    }

    private function discountApplies(object $d, object $stu): bool
    {
        if ($d->faculty_id && (int) $d->faculty_id !== (int) $stu->faculty_id) {
            return false;
        }

        return match ($d->condition) {
            'none' => true,
            'min_gpa' => $stu->gpa !== null && (float) $stu->gpa >= (float) $d->condition_value,
            'academic_year' => $stu->academic_year !== null && (int) $stu->academic_year === (int) $d->condition_value,
            'department' => $d->department_id && (int) $stu->department_id === (int) $d->department_id,
            'manual' => isset(($this->manual[(int) $d->id] ?? [])[(int) $stu->id]),
            default => false,
        };
    }

    // ───────────────────────────── late fee (نفس FeePricingService::penaltyFor) ─────────────────────────────

    private function penaltyFor(object $item, int $netCents, int $dueTs, int $nowTs): int
    {
        $type = $item->late_type ?? 'none';
        if ($type === 'none' || (float) $item->late_value <= 0 || !$dueTs) {
            return 0;
        }
        $threshold = $dueTs + ((int) $item->grace_days) * 86400;
        if ($nowTs <= $threshold) {
            return 0;
        }
        $elapsed = $nowTs - $threshold;
        $unit = $this->cents($item->late_value);
        $p = match ($type) {
            'fixed' => $unit,
            'percent' => (int) round($netCents * (float) $item->late_value / 100),
            'per_day' => $unit * ((int) floor($elapsed / 86400) + 1),
            'per_week' => $unit * ((int) floor($elapsed / 604800) + 1),
            default => 0,
        };
        if ($item->late_cap !== null && (float) $item->late_cap > 0) {
            $p = min($p, $this->cents($item->late_cap));
        }

        return max(0, $p);
    }

    // ───────────────────────────── payment simulation ─────────────────────────────

    private function pay(int $amount, int $at, string $status, ?string $note = null): array
    {
        return ['amount' => $amount, 'at' => $at, 'status' => $status, 'note' => $note];
    }

    private function dayAt(int $ts): int
    {
        return (int) strtotime(gmdate('Y-m-d', $ts) . ' 00:00:00 UTC') + mt_rand(8 * 3600, 21 * 3600 + 3599);
    }

    private function clamp(int $v, int $min, int $max): int
    {
        return max($min, min($max, $v));
    }

    private const REJECT_NOTES = [
        'صورة الإيصال غير واضحة، برجاء رفع صورة أوضح.',
        'المبلغ المحوّل لا يطابق المستحق، برجاء مراجعة المبلغ.',
        'رقم المرجع غير مطابق لكشف الحساب البنكي.',
        'الإيصال يخص طالبًا آخر، برجاء رفع إيصالك.',
    ];

    /** @return array{0:array,1:int,2:bool} [دفعات, غرامة, معفى] */
    private function simSingle(object $item, int $net, int $dueTs, int $createdTs, string $b): array
    {
        $pays = [];
        $pen = 0;
        $waived = false;
        $grace = (int) $item->grace_days;
        $max = $this->refTs - 3600;
        $min = $createdTs + 86400;

        switch ($b) {
            case 'good':
            case 'early':
                $at = $this->dayAt($dueTs - mt_rand(1, 12) * 86400);
                if ($at > $max) {
                    $at = $this->dayAt($max - mt_rand(1, 10) * 86400);
                }
                $pays[] = $this->pay($net, $this->clamp($at, $min, $max), 'confirmed');
                break;
            case 'late':
                $at = $this->clamp($this->dayAt($dueTs + ($grace + mt_rand(2, 30)) * 86400), $min, $max);
                $pen = $this->penaltyFor($item, $net, $dueTs, $at);
                $pays[] = $this->pay($net + $pen, $at, 'confirmed');
                break;
            case 'partial':
                $at = $this->clamp($this->dayAt($dueTs - mt_rand(1, 8) * 86400), $min, $max);
                $pays[] = $this->pay((int) round($net * mt_rand(30, 70) / 100), $at, 'confirmed');
                $pen = $this->penaltyFor($item, $net, $dueTs, $this->refTs);
                break;
            case 'pending':
                $at = $this->clamp($this->dayAt($this->refTs - mt_rand(1, 3) * 86400), $min, $max);
                $pen = $this->penaltyFor($item, $net, $dueTs, $this->refTs);
                $pays[] = $this->pay($net + $pen, $at, 'pending');
                break;
            case 'rejected':
            case 'rejected_only':
                $rat = $this->clamp($this->dayAt($dueTs - mt_rand(2, 6) * 86400), $min, $max);
                $pays[] = $this->pay($net, $rat, 'rejected', DemoKit::pick(self::REJECT_NOTES));
                if ($b === 'rejected') {
                    $cat = $this->clamp($this->dayAt($rat + mt_rand(2, 6) * 86400), $rat + 86400, $max);
                    $pen = $this->penaltyFor($item, $net, $dueTs, $cat);
                    $pays[] = $this->pay($net + $pen, $cat, 'confirmed');
                } else {
                    $pen = $this->penaltyFor($item, $net, $dueTs, $this->refTs);
                }
                break;
            case 'waived':
                $waived = true;
                break;
            default:   // delinquent | none
                $pen = $this->penaltyFor($item, $net, $dueTs, $this->refTs);
        }

        return [$pays, $pen, $waived];
    }

    /** @return array{0:array,1:int,2:bool} */
    private function simPlan(object $item, int $net, array $rows, int $createdTs, string $b): array
    {
        $amts = $this->split($net, array_column($rows, 'pct'));
        $dues = array_map(fn ($r) => (int) strtotime($r['due_at'] . ' UTC'), $rows);
        $n = count($rows);
        $grace = (int) $item->grace_days;
        $max = $this->refTs - 3600;
        $min = $createdTs + 86400;
        $pays = [];
        $penPaid = 0;
        $cap = ($item->late_cap !== null && (float) $item->late_cap > 0) ? $this->cents($item->late_cap) : PHP_INT_MAX;

        switch ($b) {
            case 'good':
            case 'pending':
            case 'rejected':
                foreach ($amts as $i => $a) {
                    if ($dues[$i] > $this->refTs) {
                        continue;
                    }
                    $at = $this->clamp($this->dayAt($dues[$i] - mt_rand(0, 5) * 86400), $min, $max);
                    if ($i === 0 && $b === 'rejected') {
                        $rat = $this->clamp($at - mt_rand(2, 5) * 86400, $min, $max);
                        $pays[] = $this->pay($a, $rat, 'rejected', DemoKit::pick(self::REJECT_NOTES));
                        $at = $this->clamp($rat + mt_rand(2, 4) * 86400, $rat + 3600, $max);
                    }
                    $pays[] = $this->pay($a, $at, 'confirmed');
                }
                if ($b === 'pending') {
                    for ($i = 0; $i < $n; $i++) {
                        if ($dues[$i] > $this->refTs) {
                            $pays[] = $this->pay($amts[$i], $this->clamp($this->dayAt($this->refTs - mt_rand(1, 3) * 86400), $min, $max), 'pending');
                            break;
                        }
                    }
                }
                break;
            case 'early':
                $pays[] = $this->pay($amts[0], $this->clamp($this->dayAt($this->refTs - mt_rand(1, 9) * 86400), $min, $max), 'confirmed');
                break;
            case 'late':
                foreach ($amts as $i => $a) {
                    if ($dues[$i] > $this->refTs) {
                        continue;
                    }
                    $at = $this->clamp($this->dayAt($dues[$i] + ($grace + mt_rand(1, 15)) * 86400), $min, $max);
                    $p = min($this->penaltyFor($item, $a, $dues[$i], $at), max(0, $cap - $penPaid));
                    $penPaid += $p;
                    $pays[] = $this->pay($a + $p, $at, 'confirmed');
                }
                break;
            case 'delinquent':
                if ($dues[0] <= $this->refTs) {
                    $pays[] = $this->pay($amts[0], $this->clamp($this->dayAt($dues[0] - mt_rand(0, 4) * 86400), $min, $max), 'confirmed');
                }
                break;
            case 'partial':
                if ($dues[0] <= $this->refTs) {
                    $pays[] = $this->pay($amts[0], $this->clamp($this->dayAt($dues[0] - mt_rand(0, 4) * 86400), $min, $max), 'confirmed');
                }
                if ($n > 1 && $dues[1] <= $this->refTs) {
                    $pays[] = $this->pay((int) round($amts[1] / 2), $this->clamp($this->dayAt($dues[1] - mt_rand(0, 3) * 86400), $min, $max), 'confirmed');
                }
                break;
            case 'waived':
                return [[], 0, true];
            default:
                break;
        }

        // غرامة الأقساط المتأخرة (زي planPenalty) على اللي متبقّي بعد توزيع المؤكَّد بالترتيب
        $paid = 0;
        foreach ($pays as $p) {
            if ($p['status'] === 'confirmed') {
                $paid += $p['amount'];
            }
        }
        $pen = 0;
        foreach ($amts as $i => $a) {
            $got = min($a, max(0, $paid));
            $paid -= $got;
            $bal = $a - $got;
            if ($bal > 0 && $dues[$i] < $this->refTs) {
                $pen += $this->penaltyFor($item, $bal, $dues[$i], $this->refTs);
            }
        }
        $pen = min($pen, $cap);

        return [$pays, max($pen, $penPaid), false];
    }

    /** @param array<int,int|float> $pcts */
    private function split(int $total, array $pcts): array
    {
        $out = [];
        $acc = 0;
        $n = count($pcts);
        foreach (array_values($pcts) as $i => $p) {
            if ($i === $n - 1) {
                $out[] = max(0, $total - $acc);
                break;
            }
            $v = (int) round($total * ((float) $p) / 100);
            $out[] = $v;
            $acc += $v;
        }

        return $out;
    }

    // ───────────────────────────── payment row ─────────────────────────────

    private function makePayment(array $f, int $feeId, array $s, array $p, object $item): void
    {
        $status = $p['status'];
        $method = $status === 'confirmed'
            ? DemoKit::weighted(['bank_transfer' => 40, 'instapay' => 28, 'wallet' => 14, 'cash' => 18])
            : DemoKit::weighted(['bank_transfer' => 45, 'instapay' => 35, 'wallet' => 20]);   // مفيش إخطار نقدي (الكاش بيسجّله الموظف)
        $at = (int) $p['at'];
        $amount = $this->money($p['amount']);
        $facMethod = DemoKit::chance(45) && isset($this->methodIds[$f['id'] . ':' . $method]);
        $methodId = $this->methodIds[($facMethod ? $f['id'] : 0) . ':' . $method] ?? ($this->methodIds['0:' . $method] ?? null);
        $mrow = null;
        foreach ($this->methodRows as $m) {
            if ((int) $m->id === (int) $methodId) {
                $mrow = $m;
                break;
            }
        }

        $reference = match ($method) {
            'cash' => 'CASH-' . gmdate('ymd', $at) . '-' . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT),
            'instapay' => 'IPN' . str_pad((string) mt_rand(0, 9999999999), 10, '0', STR_PAD_LEFT),
            'wallet' => 'VC' . str_pad((string) mt_rand(0, 9999999999), 10, '0', STR_PAD_LEFT),
            default => 'TRX' . str_pad((string) mt_rand(0, 999999999), 9, '0', STR_PAD_LEFT),
        };

        $decider = $status === 'pending' ? null : (DemoKit::chance(85) ? $f['user_id'] : $this->uniUserId);
        $decidedTs = null;
        if ($status !== 'pending') {
            $decidedTs = $method === 'cash' && $status === 'confirmed' ? $at : min($this->refTs, $at + mt_rand(2, 30) * 3600);
        }
        $note = $p['note'];
        $createdBy = $status === 'pending' ? $s['user_id'] : $decider;

        $row = [
            'student_fee_id' => $feeId, 'student_id' => $s['id'], 'amount' => $amount, 'method' => $method, 'reference' => $reference,
            'note' => $method === 'cash' ? 'دفع نقدي بالخزينة' : DemoKit::pick([null, null, 'تحويل من حساب ولي الأمر', 'سداد المصروفات - ' . $s['number']]),
            'status' => $status, 'receipt_no' => null, 'recorded_by_user_id' => $createdBy,
            'decision_note' => $status === 'rejected' ? $note : null,
            'decided_at' => $decidedTs ? gmdate('Y-m-d H:i:s', $decidedTs) : null,
            'created_at' => gmdate('Y-m-d H:i:s', $at), 'updated_at' => gmdate('Y-m-d H:i:s', $decidedTs ?? $at),
            'method_id' => $methodId,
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

        $id = DemoKit::insert('fee_payments', $row);
        if ($status === 'confirmed' && $id) {
            DB::table('fee_payments')->where('id', $id)->update(['receipt_no' => 'RC-' . gmdate('Y', $decidedTs ?? $at) . '-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT)]);
            $this->st['pay_conf']++;
        } elseif ($status === 'pending') {
            $this->st['pay_pend']++;
        } else {
            $this->st['pay_rej']++;
        }
    }

    // ───────────────────────────── helpers ─────────────────────────────

    private function cents($v): int
    {
        return (int) round(((float) $v) * 100);
    }

    private function money(int $cents): float
    {
        return round($cents / 100, 2);
    }
}
