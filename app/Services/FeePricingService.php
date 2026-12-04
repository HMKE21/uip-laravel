<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * محرك تسعير المصاريف:
 *  - السعر: ثابت، أو بالساعة المعتمدة (مبلغ ثابت + سعر الساعة × ساعات الطالب المسجّلة، بحد أدنى/أقصى للساعات).
 *  - الخصومات: قواعد (نسبة/مبلغ) بشرط (الكل | معدل أدنى | فرقة | قسم | يدوي)، بتتحسب على إجمالي الرسوم ولا تتعدّاه.
 *  - غرامة التأخير: ثابتة | نسبة | عن كل يوم | عن كل أسبوع بعد موعد الاستحقاق + مهلة، بحد أقصى اختياري.
 * كل الحسابات بالقروش (int). المبلغ النهائي في student_fees.amount = مجموع fee_lines.
 */
class FeePricingService
{
    public const LATE_TYPES = ['none', 'fixed', 'percent', 'per_day', 'per_week'];

    public function cents($v): int
    {
        return (int) round(((float) $v) * 100);
    }

    public function money(int $cents): float
    {
        return round($cents / 100, 2);
    }

    // ---------------------------------------------------------------- hours

    /**
     * ساعات الطلاب المعتمدة الحالية (مواد نشطة مسجّل فيها، من غير الصيفي) — نفس منطق RegistrationService.
     * @param array<int,int> $studentIds
     * @return array<int,int> student_id => hours
     */
    public function hoursMap(array $studentIds): array
    {
        if (!$studentIds) {
            return [];
        }
        $out = [];
        foreach (array_chunk($studentIds, 1000) as $chunk) {
            $rows = DB::table('course_enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
                ->whereIn('e.student_id', $chunk)->where('c.status', 'active')->where('e.source', '!=', 'summer')
                ->groupBy('e.student_id')->selectRaw('e.student_id as sid, sum(c.credit_hours) as h')->get();
            foreach ($rows as $r) {
                $out[(int) $r->sid] = (int) $r->h;
            }
        }
        return $out;
    }

    // ---------------------------------------------------------------- discounts

    /** قواعد الخصم الفعّالة لبند (جامعته + كليته لو البند لكلية). */
    public function activeDiscounts(object $item): array
    {
        if (property_exists($item, 'apply_discounts') && !$item->apply_discounts) {
            return [];
        }
        $rows = DB::table('fee_discounts')->where('university_id', $item->university_id)->where('active', true)
            ->where(fn ($q) => $q->whereNull('faculty_id')->when($item->faculty_id, fn ($w) => $w->orWhere('faculty_id', $item->faculty_id)))
            ->where(fn ($q) => $q->whereNull('applies_kind')->orWhere('applies_kind', $item->kind))
            ->get()
            // خصم مخصّص لبنود معينة (item_ids) بيتطبّق على البنود دي بس
            ->filter(function ($d) use ($item) {
                if (!property_exists($d, 'item_ids') || $d->item_ids === null || $d->item_ids === '') {
                    return true;
                }
                $ids = array_map('intval', (array) json_decode((string) $d->item_ids, true));
                return !$ids || in_array((int) $item->id, $ids, true);
            })->values();
        $manual = [];
        foreach ($rows->where('condition', 'manual') as $d) {
            $manual[(int) $d->id] = DB::table('fee_discount_students')->where('discount_id', $d->id)->pluck('student_id')->map(fn ($v) => (int) $v)->flip()->all();
        }
        return ['rules' => $rows->all(), 'manual' => $manual];
    }

    private function discountApplies(object $d, object $student, array $manual): bool
    {
        if ($d->faculty_id && (int) $d->faculty_id !== (int) $student->faculty_id) {
            return false;
        }
        return match ($d->condition) {
            'none' => true,
            'min_gpa' => $student->gpa !== null && (float) $student->gpa >= (float) $d->condition_value,
            'academic_year' => $student->academic_year !== null && (int) $student->academic_year === (int) $d->condition_value,
            'department' => $d->department_id && (int) $student->department_id === (int) $d->department_id,
            'manual' => isset(($manual[(int) $d->id] ?? [])[(int) $student->id]),
            default => false,
        };
    }

    // ---------------------------------------------------------------- build

    /**
     * يحسب تفصيل مبلغ طالب لبند. null = مفيش حاجة تتحاسب (مثلًا تسعير بالساعة وعدد ساعاته صفر).
     * @return array{hours:?int,lines:array<int,array>,gross:int,net:int}|null
     */
    public function build(object $item, object $student, int $hours, array $discounts): ?array
    {
        $lines = [];
        $fixed = $this->cents($item->amount);
        $usedHours = null;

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
            $usedHours = $billable;
            $perCredit = $this->cents($item->per_credit_amount);
            if ($fixed > 0) {
                $lines[] = ['kind' => 'base', 'label' => null, 'amount' => $fixed, 'meta' => ['part' => 'fixed']];
            }
            if ($billable > 0 && $perCredit > 0) {
                $lines[] = ['kind' => 'base', 'label' => null, 'amount' => $billable * $perCredit, 'meta' => ['part' => 'credit', 'hours' => $billable, 'rate' => $this->money($perCredit), 'actual_hours' => $hours]];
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
        foreach (($discounts['rules'] ?? []) as $d) {
            if (!$this->discountApplies($d, $student, $discounts['manual'] ?? [])) {
                continue;
            }
            $cut = $d->type === 'percent' ? (int) round($gross * min(100, (float) $d->value) / 100) : $this->cents($d->value);
            $cut = min($cut, $gross - $off);
            if ($cut <= 0) {
                continue;
            }
            $off += $cut;
            $lines[] = ['kind' => 'discount', 'label' => $d->name, 'amount' => -$cut, 'meta' => ['discount_id' => (int) $d->id, 'type' => $d->type, 'value' => (float) $d->value, 'note' => property_exists($d, 'note') ? $d->note : null]];
        }

        return ['hours' => $usedHours, 'lines' => $lines, 'gross' => $gross, 'net' => $gross - $off];
    }

    // ---------------------------------------------------------------- lines storage

    /** يستبدل سطور الأساس والخصم (الغرامة والتعديلات اليدوية بتفضل). */
    public function writeLines(int $feeId, array $lines): void
    {
        $now = now();
        DB::table('fee_lines')->where('student_fee_id', $feeId)->whereIn('kind', ['base', 'discount'])->delete();
        if ($lines) {
            DB::table('fee_lines')->insert(array_map(fn ($ln) => [
                'student_fee_id' => $feeId, 'kind' => $ln['kind'], 'label' => $ln['label'], 'amount' => $this->money($ln['amount']),
                'meta' => $ln['meta'] ? json_encode($ln['meta']) : null, 'created_at' => $now, 'updated_at' => $now,
            ], $lines));
        }
    }

    /** مبلغ مستحق قديم (من غير سطور): نعمل له سطر أساس بنفس المبلغ عشان الغرامة تتحسب فوقه. */
    private function ensureLines(object $f): void
    {
        if (DB::table('fee_lines')->where('student_fee_id', $f->id)->exists()) {
            return;
        }
        DB::table('fee_lines')->insert([
            'student_fee_id' => $f->id, 'kind' => 'base', 'label' => null, 'amount' => $f->amount,
            'meta' => json_encode(['part' => 'fixed']), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** amount = مجموع السطور، وبعدين نحدّث الحالة حسب المدفوع. */
    public function rebuildAmount(int $feeId): void
    {
        $f = DB::table('student_fees')->where('id', $feeId)->first();
        if (!$f || $f->status === 'waived') {
            return;
        }
        $total = $this->cents(DB::table('fee_lines')->where('student_fee_id', $feeId)->sum('amount'));
        $paid = $this->cents(DB::table('fee_payments')->where('student_fee_id', $feeId)->where('status', 'confirmed')->sum('amount'));
        $status = $paid <= 0 ? 'unpaid' : ($paid >= $total ? 'paid' : 'partial');
        DB::table('student_fees')->where('id', $feeId)->update(['amount' => $this->money($total), 'paid_amount' => $this->money($paid), 'status' => $status, 'updated_at' => now()]);
    }

    // ---------------------------------------------------------------- late fees

    /** موعد الاستحقاق الفعلي (timestamp UTC): due_at بتاع المستحق، وإلا بتاع البند، وإلا نهاية يوم due_on. */
    public function dueTs(object $row): ?int
    {
        foreach (['f_due_at', 'due_at'] as $k) {
            if (!empty($row->{$k})) {
                $t = strtotime($row->{$k} . ' UTC');
                if ($t) {
                    return $t;
                }
            }
        }
        if (!empty($row->due_on)) {
            $t = strtotime($row->due_on . ' 23:59:59 UTC');
            return $t ?: null;
        }
        return null;
    }

    public function penaltyFor(object $item, int $netCents, ?int $dueTs, ?int $nowTs = null): int
    {
        $type = $item->late_type ?? 'none';
        if ($type === 'none' || (float) $item->late_value <= 0 || !$dueTs) {
            return 0;
        }
        $now = $nowTs ?? time();
        $threshold = $dueTs + ((int) $item->grace_days) * 86400;
        if ($now <= $threshold) {
            return 0;
        }
        $elapsed = $now - $threshold;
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

    /**
     * يطبّق غرامات التأخير على المستحقات المتأخرة (unpaid/partial). آمن للتكرار.
     * @param array<int,int>|null $feeIds null = كل المتأخرين
     * @return array<int,array{fee_id:int,penalty:int,first:bool}> اللي اتغيّرت غرامتهم
     */
    public function applyLateFees(?array $feeIds = null): array
    {
        $q = DB::table('student_fees as f')->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')
            ->whereIn('f.status', ['unpaid', 'partial'])->where('i.late_type', '!=', 'none')->where('i.late_value', '>', 0);
        if ($feeIds !== null) {
            if (!$feeIds) {
                return [];
            }
            $q->whereIn('f.id', $feeIds);
        }
        $changed = [];
        $q->select(['f.*', 'f.due_at as f_due_at', 'i.due_at as due_at_item', 'i.late_type', 'i.late_value', 'i.late_cap', 'i.grace_days'])
            ->orderBy('f.id')->chunk(500, function ($rows) use (&$changed) {
                foreach ($rows as $r) {
                    $row = (object) array_merge((array) $r, ['due_at' => $r->f_due_at ?: $r->due_at_item]);
                    $ts = $this->dueTs($row);
                    if (!$ts || time() <= $ts + ((int) $r->grace_days) * 86400) {
                        continue;
                    }
                    $this->ensureLines($r);
                    $net = $this->cents(DB::table('fee_lines')->where('student_fee_id', $r->id)->where('kind', '!=', 'penalty')->sum('amount'));
                    $pen = $this->penaltyFor($r, $net, $ts);
                    $existing = DB::table('fee_lines')->where('student_fee_id', $r->id)->where('kind', 'penalty')->first();
                    $old = $existing ? $this->cents($existing->amount) : 0;
                    if ($pen === $old) {
                        continue;
                    }
                    $meta = json_encode(['type' => $r->late_type, 'value' => (float) $r->late_value]);
                    if ($pen <= 0) {
                        DB::table('fee_lines')->where('id', $existing->id)->delete();
                    } elseif ($existing) {
                        DB::table('fee_lines')->where('id', $existing->id)->update(['amount' => $this->money($pen), 'meta' => $meta, 'updated_at' => now()]);
                    } else {
                        DB::table('fee_lines')->insert(['student_fee_id' => $r->id, 'kind' => 'penalty', 'label' => null, 'amount' => $this->money($pen), 'meta' => $meta, 'created_at' => now(), 'updated_at' => now()]);
                    }
                    $this->rebuildAmount((int) $r->id);
                    $changed[] = ['fee_id' => (int) $r->id, 'penalty' => $pen, 'first' => $old === 0];
                }
            });
        return $changed;
    }
}
