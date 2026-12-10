<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * الدورة الدراسية للطالب (Academic cycle) + بوابة السداد.
 *
 * الترتيب المنطقي اللي السيستم بيفرضه:
 *   1) إصدار المصروفات الدراسية على الطالب
 *   2) سداد الدفعة الأولى (القسط الأول)  ← بدونها التسجيل في أي مادة ممنوع (سيرفر + واجهة)
 *   3) فتح فترة التسجيل (لو الجامعة مفعّلة enforce_period)
 *   4) الطالب يختار جدوله (مواد + جروبات) ويبعته للمراجعة
 *   5) اعتماد الجدول → التسجيل الفعلي → الجدول الرسمي يظهر
 *
 * paymentGate() بيحسب المطلوب سداده فعليًا:
 *   - القسط الأول دايمًا (أو كامل المبلغ لو الطالب على دفعة واحدة).
 *   - وأي قسط حلّ موعده (due_at <= دلوقتي) يبقى لازم يكون اتسدد — قسط متأخر بيقفل التسجيل برضه.
 *   - المدفوع = المدفوع المؤكَّد بس (student_fees.paid_amount بيتحسب من الدفعات confirmed).
 *   - مستحق «معفى» (waived) يعدّي. وطالب من غير أي مصروفات دراسية مُصدَرة = ممنوع (ما اتسدّدش حاجة).
 * الإيقاف: سياسة التسجيل enforce_payment = false (على مستوى الجامعة أو الكلية).
 */
class AcademicCycleService
{
    private function t(string $l, string $ar, string $en): string
    {
        return $l === 'ar' ? $ar : $en;
    }

    private static function money(float $v): string
    {
        return number_format($v, 2, '.', ',');
    }

    private static function ts(?string $utc): ?int
    {
        if (!$utc) {
            return null;
        }
        $t = strtotime($utc . ' UTC');
        return $t === false ? null : $t;
    }

    /**
     * @return array{required:bool,satisfied:bool,code:?string,message:?string,fee_id:?int,currency:string,
     *               first_installment:float,must_have_paid:float,paid:float,remaining:float,due_at:?string,overdue:bool}
     */
    public function paymentGate(int $studentId, bool $enforce, string $l): array
    {
        $out = [
            'required' => $enforce, 'satisfied' => true, 'code' => null, 'message' => null, 'fee_id' => null, 'currency' => 'EGP',
            'first_installment' => 0.0, 'must_have_paid' => 0.0, 'paid' => 0.0, 'remaining' => 0.0, 'due_at' => null, 'overdue' => false,
        ];
        if (!$enforce) {
            return $out;
        }

        $fees = DB::table('student_fees as f')->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')
            ->where('f.student_id', $studentId)->where('i.kind', 'tuition')
            ->orderBy('f.id')->get(['f.id', 'f.amount', 'f.paid_amount', 'f.status', 'i.currency']);

        if ($fees->isEmpty()) {
            $out['satisfied'] = false;
            $out['code'] = 'no_fee';
            $out['message'] = $this->t(
                $l,
                'لم تصدر مصروفاتك الدراسية بعد. يجب إصدارها ودفع الدفعة الأولى قبل التسجيل في أي مادة — تواصل مع شؤون الطلاب.',
                'Your tuition fees have not been issued yet. You must have them issued and pay the first installment before enrolling in any course — contact student affairs.'
            );
            return $out;
        }

        $installments = collect();
        if (Schema::hasTable('fee_installments')) {
            $installments = DB::table('fee_installments')->whereIn('student_fee_id', $fees->pluck('id')->all())
                ->orderBy('student_fee_id')->orderBy('seq')->get()->groupBy('student_fee_id');
        }

        $now = time();
        $worst = null;
        foreach ($fees as $f) {
            if ($f->status === 'waived') {
                continue;
            }
            $amount = (float) $f->amount;
            $paid = (float) $f->paid_amount;
            $rows = $installments->get($f->id, collect());
            $first = $rows->isNotEmpty() ? (float) $rows->first()->amount : $amount;
            $firstDue = $rows->isNotEmpty() ? $rows->first()->due_at : null;
            $dueSum = 0.0;
            $nextDue = null;
            foreach ($rows as $r) {
                $ts = self::ts($r->due_at);
                if ($ts !== null && $ts <= $now) {
                    $dueSum += (float) $r->amount;
                }
            }
            $must = min($amount, max($first, $dueSum));
            if ($paid + 0.005 >= $must) {
                continue;
            }
            $remaining = round($must - $paid, 2);
            $isFirst = $paid + 0.005 < $first;
            $cand = [
                'code'      => $isFirst ? 'first_installment' : 'overdue_installment',
                'fee_id'    => (int) $f->id,
                'currency'  => $f->currency ?: 'EGP',
                'first'     => $first,
                'must'      => $must,
                'paid'      => $paid,
                'remaining' => $remaining,
                'due_at'    => $firstDue,
                'overdue'   => !$isFirst || (self::ts($firstDue) !== null && self::ts($firstDue) <= $now),
            ];
            if (!$worst || $cand['remaining'] > $worst['remaining']) {
                $worst = $cand;
            }
        }

        if (!$worst) {
            return $out;
        }

        $cur = $worst['currency'] === 'EGP' ? $this->t($l, 'جنيه', 'EGP') : $worst['currency'];
        $amt = self::money($worst['remaining']) . ' ' . $cur;
        $out = array_merge($out, [
            'satisfied'         => false,
            'code'              => $worst['code'],
            'fee_id'            => $worst['fee_id'],
            'currency'          => $worst['currency'],
            'first_installment' => round($worst['first'], 2),
            'must_have_paid'    => round($worst['must'], 2),
            'paid'              => round($worst['paid'], 2),
            'remaining'         => $worst['remaining'],
            'due_at'            => $worst['due_at'],
            'overdue'           => $worst['overdue'],
        ]);
        $out['message'] = $worst['code'] === 'first_installment'
            ? $this->t(
                $l,
                "يجب دفع الدفعة الأولى من المصروفات الدراسية (المتبقّي {$amt}) قبل التسجيل في أي مادة.",
                "You must pay the first tuition installment ({$amt} remaining) before enrolling in any course."
            )
            : $this->t(
                $l,
                "لديك قسط متأخر من المصروفات الدراسية (المتبقّي {$amt}). سدّده أولًا لتتمكن من التسجيل.",
                "You have an overdue tuition installment ({$amt} remaining). Pay it first to be able to enrol."
            );
        return $out;
    }

    /** بوابة السداد حسب سياسة الطالب (كلية ← جامعة ← config). */
    public function gateFor(array $scope, string $l): array
    {
        $policy = app(RegistrationService::class)->effectivePolicy($scope['facultyId'] ?? null, $scope['universityId'] ?? null);
        return $this->paymentGate((int) $scope['studentId'], !empty($policy['enforce_payment']), $l);
    }

    /**
     * مراحل الدورة الدراسية للطالب (للـ stepper في صفحة الجدول وصفحة التسجيل).
     * state: done | current | locked   — current = المرحلة اللي الطالب واقف عندها دلوقتي.
     */
    public function studentCycle(array $scope, string $l): array
    {
        $sid = (int) $scope['studentId'];
        $facultyId = $scope['facultyId'] ?? null;
        $uniId = $scope['universityId'] ?? null;
        $reg = app(RegistrationService::class);
        $policy = $reg->effectivePolicy($facultyId, $uniId);
        $gate = $this->paymentGate($sid, !empty($policy['enforce_payment']), $l);

        $term = ScheduleRegistrationService::currentTerm();
        $periods = $reg->openPeriods($facultyId, $uniId, 'enroll');
        $next = $reg->nextPeriod($facultyId, $uniId);
        $windowOpen = empty($policy['enforce_period']) || !empty($periods);
        $sub = DB::table('schedule_submissions')->where('student_id', $sid)->where('term_label', $term)->orderByDesc('id')->first();
        $enrolled = (int) DB::table('course_enrollments as e')->join('courses as c', 'c.id', '=', 'e.course_id')
            ->where('e.student_id', $sid)->where('c.status', 'active')->count();
        $feesIssued = !$gate['required'] || $gate['code'] !== 'no_fee';

        $steps = [];
        $steps[] = [
            'key' => 'fees', 'done' => $feesIssued,
            'title' => $this->t($l, 'إصدار المصروفات', 'Fees issued'),
            'detail' => $feesIssued
                ? $this->t($l, 'تم إصدار مصروفاتك الدراسية.', 'Your tuition has been issued.')
                : $this->t($l, 'في انتظار إصدار المصروفات من الكلية.', 'Waiting for the faculty to issue your tuition.'),
        ];
        $paid = $gate['satisfied'];
        $steps[] = [
            'key' => 'payment', 'done' => $feesIssued && $paid,
            'title' => $this->t($l, 'سداد الدفعة الأولى', 'First installment paid'),
            'detail' => !$gate['required']
                ? $this->t($l, 'السداد المسبق غير مطلوب.', 'Upfront payment is not required.')
                : ($paid
                    ? $this->t($l, 'تم سداد الدفعة الأولى — التسجيل متاح.', 'First installment paid — registration is open to you.')
                    : (string) $gate['message']),
        ];
        $steps[] = [
            'key' => 'window', 'done' => $windowOpen && ($sub !== null || $enrolled > 0),
            'title' => $this->t($l, 'فترة التسجيل', 'Registration window'),
            'detail' => $windowOpen
                ? $this->t($l, 'التسجيل مفتوح.', 'Registration is open.')
                : ($next
                    ? $this->t($l, "التسجيل بيفتح في {$next['opens_at']} (UTC).", "Registration opens at {$next['opens_at']} (UTC).")
                    : $this->t($l, 'التسجيل مقفول حاليًا.', 'Registration is currently closed.')),
        ];
        $subState = $sub->status ?? null;
        $steps[] = [
            'key' => 'schedule', 'done' => $subState === 'approved' || ($subState === null && $enrolled > 0),
            'title' => $this->t($l, 'اختيار الجدول واعتماده', 'Schedule chosen & approved'),
            'detail' => match (true) {
                $subState === 'approved' => $this->t($l, 'جدولك معتمد.', 'Your schedule is approved.'),
                $subState === 'pending' => $this->t($l, 'جدولك قيد المراجعة.', 'Your schedule is under review.'),
                $subState === 'rejected' => $this->t($l, 'رُفض جدولك — عدّله وأرسله مرة أخرى.', 'Your schedule was rejected — edit and resubmit it.'),
                $enrolled > 0 => $this->t($l, 'مسجّل في مواد.', 'Enrolled in courses.'),
                default => $this->t($l, 'اختار موادك وجروباتك وابعت الجدول للمراجعة.', 'Pick your courses and groups, then submit for review.'),
            },
        ];
        $steps[] = [
            'key' => 'timetable', 'done' => $enrolled > 0,
            'title' => $this->t($l, 'جدول المحاضرات الرسمي', 'Official timetable'),
            'detail' => $enrolled > 0
                ? $this->t($l, "مسجّل في {$enrolled} مادة.", "Enrolled in {$enrolled} course(s).")
                : $this->t($l, 'بيظهر هنا بعد اعتماد التسجيل.', 'Appears here once your enrolment is approved.'),
        ];

        // أول مرحلة مش مكتملة هي الحالية، وكل اللي بعدها مقفول.
        $current = null;
        foreach ($steps as $i => $s) {
            if (!$s['done'] && $current === null) {
                $current = $s['key'];
                $steps[$i]['state'] = 'current';
            } elseif ($s['done']) {
                $steps[$i]['state'] = 'done';
            } else {
                $steps[$i]['state'] = 'locked';
            }
            unset($steps[$i]['done']);
        }

        return [
            'term'        => $term,
            'steps'       => $steps,
            'current_key' => $current,
            'payment'     => $gate,
            'enrolled'    => $enrolled,
        ];
    }
}
