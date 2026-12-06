<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * متابعة رسوم كروت الهوية (صلاحية idcards.fees) — قراءة فقط.
 *
 * موظف الكروت يشوف مين دفع رسوم الكارت (إصدار أول / بدل فاقد / تالف / مسروق) ومين لسه، ومعاه اسم الطالب والكارت والمتأخر،
 * من غير ما يلمس ملف مالية الطالب نفسه. تأكيد/رفض الدفع بيفضل لموظف المالية (fees.manage) — فصل المهام: اللي يصدر الكارت
 * مش هو اللي يأكد دفعه.
 *
 * الرسوم دي هي صفوف student_fees اللي fee_items.source = 'id_card' (IdCardService بينشئها وقت طلب الكارت).
 * النطاق: جامعة كاملة أو كلية واحدة (من $scope اللي بيطلّعه IdCardApiController::scope()).
 */
class IdCardFeeFollowService
{
    private const STATUSES = ['unpaid', 'partial', 'paid', 'waived'];

    /**
     * @param array{universityId:int,facultyId:?int} $scope
     * @param array{q?:string,status?:string,reason?:string (initial|new_year|lost|damaged|stolen|data_change),overdue?:bool,faculty_id?:int,page?:int,per_page?:int} $params
     */
    public function list(array $scope, array $params, string $l): array
    {
        $uid = (int) ($scope['universityId'] ?? 0);
        if ($uid < 1) {
            return ['success' => false, 'message' => $l === 'ar' ? 'حسابك غير مرتبط بجامعة.' : 'Your account is not linked to a university.', 'code' => 403];
        }
        $ar = $l === 'ar';
        $now = gmdate('Y-m-d H:i:s');
        $page = max(1, (int) ($params['page'] ?? 1));
        $per = min(100, max(5, (int) ($params['per_page'] ?? 20)));

        $base = fn () => DB::table('student_fees as f')
            ->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')
            ->join('students as s', 's.id', '=', 'f.student_id')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('student_id_cards as c', 'c.student_fee_id', '=', 'f.id')
            ->where('i.source', 'id_card')
            ->where('i.university_id', $uid)
            ->when(!empty($scope['facultyId']), fn ($q) => $q->where('s.faculty_id', (int) $scope['facultyId']))
            ->when(empty($scope['facultyId']) && !empty($params['faculty_id']), fn ($q) => $q->where('s.faculty_id', (int) $params['faculty_id']))
            // موظف مقيّد بأقسام: يشوف رسوم طلاب أقسامه بس (العدّادات فوق كمان).
            ->when(!empty($params['department_ids']), fn ($q) => $q->whereIn('s.department_id', array_map('intval', (array) $params['department_ids'])));

        // الفلاتر اللي بتأثر على القايمة (مش على العدّادات فوق).
        $filtered = function () use ($base, $params, $now) {
            $q = $base();
            $term = trim((string) ($params['q'] ?? ''));
            if ($term !== '') {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';
                $q->where(function ($w) use ($like) {
                    $w->where('u.full_name', 'like', $like)->orWhere('u.name_ar', 'like', $like)->orWhere('u.name_en', 'like', $like)
                        ->orWhere('s.student_number', 'like', $like)->orWhere('c.serial', 'like', $like);
                });
            }
            $status = (string) ($params['status'] ?? '');
            if (in_array($status, self::STATUSES, true)) {
                $q->where('f.status', $status);
            }
            if (in_array((string) ($params['reason'] ?? ''), ['initial', 'new_year', 'lost', 'damaged', 'stolen', 'data_change'], true)) {
                $q->where('c.reason', (string) $params['reason']);
            }
            if (!empty($params['overdue'])) {
                $q->whereIn('f.status', ['unpaid', 'partial'])
                    ->whereRaw('(f.due_at < ? or (f.due_at is null and f.due_on < ?))', [$now, substr($now, 0, 10)]);
            }

            return $q;
        };

        // عدّادات الصفحة (على النطاق كله من غير فلاتر البحث).
        $t = $base()->selectRaw(
            "count(*) as n, coalesce(sum(case when f.status <> 'waived' then f.amount else 0 end),0) as billed, coalesce(sum(f.paid_amount),0) as paid,
             sum(f.status = 'paid') as paid_n, sum(f.status in ('unpaid','partial')) as open_n,
             sum(f.status in ('unpaid','partial') and (f.due_at < ? or (f.due_at is null and f.due_on < ?))) as late_n,
             sum(f.status = 'waived') as waived_n",
            [$now, substr($now, 0, 10)]
        )->first();
        $billed = round((float) ($t->billed ?? 0), 2);
        $paid = round((float) ($t->paid ?? 0), 2);

        $total = (int) $filtered()->count('f.id');
        $rows = $filtered()
            ->orderByRaw("case f.status when 'unpaid' then 0 when 'partial' then 1 when 'paid' then 2 else 3 end")
            ->orderByDesc('f.id')
            ->forPage($page, $per)
            ->get([
                'f.id', 'f.status', 'f.amount', 'f.paid_amount', 'f.due_on', 'f.due_at', 'f.student_id',
                's.student_number', 'u.full_name', 'u.name_ar', 'u.name_en',
                'c.id as card_id', 'c.serial', 'c.status as card_status', 'c.reason',
            ]);

        $items = $rows->map(function ($r) use ($ar, $now) {
            $name = $ar ? ($r->name_ar ?: $r->full_name ?: $r->name_en) : ($r->name_en ?: $r->full_name ?: $r->name_ar);
            $amount = round((float) $r->amount, 2);
            $paidAmount = round((float) $r->paid_amount, 2);
            $balance = $r->status === 'waived' ? 0.0 : max(0.0, round($amount - $paidAmount, 2));
            $due = $r->due_at ?: ($r->due_on ? $r->due_on . ' 23:59:59' : null);
            $overdue = in_array($r->status, ['unpaid', 'partial'], true) && $due !== null && $due < $now;

            return [
                'fee_id' => (int) $r->id, 'student_id' => (int) $r->student_id, 'student_name' => (string) $name, 'student_number' => $r->student_number,
                'card_id' => $r->card_id ? (int) $r->card_id : null, 'card_serial' => $r->serial, 'card_status' => $r->card_status, 'reason' => $r->reason,
                'amount' => $amount, 'paid' => $paidAmount, 'balance' => $balance, 'status' => $r->status, 'overdue' => $overdue,
                'due_at' => $due ? gmdate('c', strtotime($due . ' UTC')) : null,
            ];
        })->values()->all();

        return [
            'success' => true,
            'data' => [
                'items' => $items,
                'totals' => [
                    'count' => (int) ($t->n ?? 0), 'billed' => $billed, 'paid' => $paid, 'outstanding' => round(max(0, $billed - $paid), 2),
                    'paid_count' => (int) ($t->paid_n ?? 0), 'open_count' => (int) ($t->open_n ?? 0), 'overdue_count' => (int) ($t->late_n ?? 0), 'waived_count' => (int) ($t->waived_n ?? 0),
                ],
            ],
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $per, 'last_page' => max(1, (int) ceil($total / $per))],
        ];
    }
}
