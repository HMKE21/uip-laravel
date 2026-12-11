<?php

namespace Database\Seeders\Demo;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الجزء 3-أ: إعداد المصاريف (من غير إصدار على الطلاب — ده في DemoPaymentsSeeder)
 *   - طرق الدفع: 4 على مستوى الجامعة (بنك / إنستاباي / محفظة / خزينة) + طريقتين لكل كلية
 *   - الخصومات: تفوق (معدل 3.5+) / إخوة / أبناء هيئة التدريس / منحة الثانوية العامة / خصم الفرقة الرابعة (الحاسبات)
 *     + الطلاب المستفيدين من الخصومات اليدوية
 *   - بنود الرسوم لكل كلية (7 بنود): الفصل الثاني 2025/2026 · الفصل الأول 2026/2027 (بالساعة) · الفصل الثاني 2026/2027
 *     · القيد السنوي · الخدمات والتأمين · التخرج · الصيفي 2026
 *   - خطط الأقساط لبندي الفصل الأول والثاني
 *
 * لازم يشتغل بعد DemoCoreSeeder (والأفضل بعد DemoGradesSeeder). آمن للإعادة (بيتخطّى لو البنود موجودة).
 */
class DemoFeesSeeder extends Seeder
{
    private int $uniId = 0;
    private int $uniUserId = 0;

    public function run(): void
    {
        DemoKit::seed(20261217);
        DemoKit::flush();
        $this->command?->info('▶ Demo Fees: طرق الدفع والخصومات وبنود الرسوم وخطط الأقساط');

        foreach (['fee_items', 'fee_methods', 'fee_discounts', 'fee_plans'] as $t) {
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

        if (DB::table('fee_items')->where('university_id', $this->uniId)->where('name', 'like', '%الفصل الدراسي الأول 2026/2027%')->exists()) {
            $this->command?->warn('بنود المصاريف الوهمية موجودة بالفعل — تم التخطي.');

            return;
        }

        DB::transaction(function () {
            $facs = $this->loadFaculties();
            $this->seedMethods($facs);
            $this->seedDiscounts($facs);
            $this->seedItemsAndPlans($facs);
        });
        $this->command?->info('✓ تم إعداد المصاريف — شغّل DemoPaymentsSeeder لإصدارها على الطلاب.');
    }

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

    // ───────────────────────────── methods ─────────────────────────────

    private function seedMethods(array $facs): void
    {
        $now = DemoKit::now();
        $rows = [];
        $i = 0;
        foreach (DemoFeeCatalog::universityMethods() as $m) {
            $rows[] = $m + ['university_id' => $this->uniId, 'faculty_id' => null, 'active' => 1, 'sort_order' => ++$i,
                'created_by_user_id' => $this->uniUserId, 'created_at' => $now, 'updated_at' => $now];
        }
        foreach ($facs as $f) {
            $j = 10;
            foreach (DemoFeeCatalog::facultyMethods($f) as $m) {
                $rows[] = $m + ['university_id' => $this->uniId, 'faculty_id' => $f['id'], 'active' => 1, 'sort_order' => ++$j,
                    'created_by_user_id' => $f['user_id'], 'created_at' => $now, 'updated_at' => $now];
            }
        }
        $n = DemoKit::insertMany('fee_methods', $rows);
        $this->command?->line("  • طرق الدفع: {$n}");
    }

    // ───────────────────────────── discounts ─────────────────────────────

    private function seedDiscounts(array $facs): void
    {
        $now = DemoKit::now();
        $ids = [];
        foreach (DemoFeeCatalog::discounts() as $d) {
            $fid = isset($d['faculty_key']) ? ($facs[$d['faculty_key']]['id'] ?? null) : null;
            $ids[$d['key']] = DemoKit::insert('fee_discounts', [
                'university_id' => $this->uniId, 'faculty_id' => $fid, 'name' => $d['name'], 'type' => $d['type'], 'value' => $d['value'],
                'applies_kind' => $d['applies_kind'], 'condition' => $d['condition'], 'condition_value' => $d['condition_value'],
                'department_id' => null, 'active' => 1, 'note' => $d['note'], 'created_by_user_id' => $this->uniUserId,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        // الطلاب المستفيدين من الخصومات اليدوية (من الطلاب النشطين اللي عليهم رسوم الفصل: studying)
        $manual = [];
        foreach ($facs as $f) {
            $students = DB::table('students')->where('faculty_id', $f['id'])->where('academic_status', 'active')
                ->where('earned_hours', '<', $f['hours'])->orderBy('id')->get(['id', 'academic_year']);
            foreach ($students as $s) {
                $sid = (int) $s->id;
                if ((int) $s->academic_year === 1 && DemoKit::chance(12)) {
                    $manual['thanaweya'][] = $sid;
                } elseif (DemoKit::chance(4)) {
                    $manual['siblings'][] = $sid;
                } elseif (DemoKit::chance(2)) {
                    $manual['staff_kids'][] = $sid;
                }
            }
        }
        $rows = [];
        foreach ($manual as $key => $list) {
            foreach ($list as $sid) {
                $rows[] = ['discount_id' => $ids[$key], 'student_id' => $sid, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        DemoKit::insertMany('fee_discount_students', $rows);
        $this->command?->line('  • الخصومات: ' . count($ids) . ' — طلاب بخصم يدوي: ' . count($rows));
    }

    // ───────────────────────────── items + plans ─────────────────────────────

    private function seedItemsAndPlans(array $facs): void
    {
        $now = DemoKit::now();
        $items = 0;
        $plans = 0;
        foreach ($facs as $key => $f) {
            foreach (DemoFeeCatalog::items($key) as $slot => $it) {
                $due = Carbon::parse($it['due_at'], 'UTC');
                $row = [
                    'university_id' => $this->uniId, 'faculty_id' => $f['id'], 'department_id' => null,
                    'academic_year' => $slot === 'grad' ? $f['years'] : null,
                    'name' => $it['name'], 'kind' => $it['kind'], 'amount' => $it['amount'], 'currency' => 'EGP',
                    'due_on' => $due->copy()->setTimezone('Africa/Cairo')->format('Y-m-d'), 'due_at' => $due->format('Y-m-d H:i:s'),
                    'description' => $it['description'], 'pricing_mode' => $it['pricing_mode'],
                    'per_credit_amount' => $it['per_credit_amount'] ?? null, 'min_hours' => $it['min_hours'] ?? null, 'max_hours' => $it['max_hours'] ?? null,
                    'apply_discounts' => $it['apply_discounts'], 'late_type' => $it['late_type'], 'late_value' => $it['late_value'],
                    'late_cap' => $it['late_cap'], 'grace_days' => $it['grace_days'], 'remind_days' => $it['remind_days'] ?? 3,
                    'send_email' => 0, 'method_ids' => null, 'allow_plan_choice' => $it['allow_plan_choice'],
                    'created_by_user_id' => $f['user_id'], 'created_at' => $now, 'updated_at' => $now,
                ];
                $itemId = DemoKit::insert('fee_items', $row);
                $items++;

                $planDefs = $slot === 't1' ? DemoFeeCatalog::plansTerm1() : ($slot === 't2' ? DemoFeeCatalog::plansTerm2() : []);
                $prow = [];
                foreach ($planDefs as $i => $p) {
                    $prow[] = ['fee_item_id' => $itemId, 'name' => $p['name'], 'rows' => json_encode($p['rows'], JSON_UNESCAPED_UNICODE),
                        'is_default' => 0, 'active' => 1, 'sort_order' => $i + 1, 'created_at' => $now, 'updated_at' => $now];
                }
                $plans += DemoKit::insertMany('fee_plans', $prow);
            }
        }
        $this->command?->line("  • بنود الرسوم: {$items} — خطط الأقساط: {$plans}");
    }
}
