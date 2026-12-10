<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * كروت الهوية لهيئة التدريس والعاملين في الجامعة: دكتور / معيد / عميد (وقيادات) / موظف إداري.
 * نفس فكرة IdCardService للطلاب بس من غير رسوم:
 *   - الإدارة (جامعة/كلية) تصدر كارت لعضو (فردي أو جماعي لبداية السنة) → الحالة ready → تطبعه → printed.
 *   - العضو نفسه يقدر يبلّغ فاقد/تالف/مسروق → كارت بديل جاهز للطباعة والقديم بيتلغي.
 *   - الشكل والصلاحية والألوان من نفس إعدادات كروت الجامعة (id_card_settings) — مفيش شاشة إعدادات تانية.
 *   - الـ QR وصفحة التحقق العامة /verify-id-card بيشتغلوا لكروت الطلاب والهيئة معًا (الرقم IDF-2026-000123).
 *
 * نوع الكارت (kind) بيتحدد من رتبة العضو في academic_ranks + مناصبه الحالية في staff_assignments:
 *   dean     = عميد / وكيل / رئيس قسم / رئيس جامعة / نائبه (برتبته الأساسية أو بمنصب فعّال)
 *   ta       = مدرس مساعد / معيد / معيد مساعد تدريس
 *   employee = أي رتبة تصنيفها administrative (موظف إداري…)
 *   doctor   = الباقي (أستاذ / مشارك / مساعد / مدرس)
 *
 * `$scope` = ['role' => university|faculty|academic_staff, 'userId', 'universityId', 'facultyId', 'staffId'].
 */
class StaffIdCardService
{
    public const REASONS = ['initial', 'new_year', 'lost', 'damaged', 'stolen', 'data_change'];
    public const REPLACEMENT_REASONS = ['lost', 'damaged', 'stolen'];
    private const LEAD = ['Dean', 'Vice Dean', 'Head of Department', 'University President', 'Vice President'];
    private const TA = ['Assistant Lecturer', 'Demonstrator', 'Teaching Assistant'];
    private const KINDS = [
        'doctor' => ['en' => 'Faculty Member', 'ar' => 'عضو هيئة تدريس', 'color' => '#0f766e'],
        'ta' => ['en' => 'Teaching Assistant', 'ar' => 'هيئة معاونة', 'color' => '#2c7be5'],
        'dean' => ['en' => 'Academic Leadership', 'ar' => 'قيادة أكاديمية', 'color' => '#b0243d'],
        'employee' => ['en' => 'Staff', 'ar' => 'موظف', 'color' => '#d2751a'],
    ];
    private const LATEST_CARD = "(select max(c2.id) from staff_id_cards c2 where c2.staff_id = s.id and c2.status <> 'void')";

    public function __construct(
        private NotificationService $notifications,
        private IdCardService $cards
    ) {
    }

    // ---------------------------------------------------------------- helpers

    private function ar(string $l): bool
    {
        return $l === 'ar';
    }

    private function fail(string $l, string $ar, string $en, int $code = 422): array
    {
        return ['success' => false, 'message' => $this->ar($l) ? $ar : $en, 'code' => $code];
    }

    private function ok($data, string $message = 'OK'): array
    {
        return ['success' => true, 'message' => $message, 'data' => $data];
    }

    private function isManager(array $scope): bool
    {
        return ($scope['role'] ?? null) === 'university' || (($scope['role'] ?? null) === 'faculty' && !empty($scope['facultyId']));
    }

    private function photos(): ProfilePhotoService
    {
        return app(ProfilePhotoService::class);
    }

    private function nameOf(object $r, string $l): string
    {
        $n = $this->ar($l) ? ($r->name_ar ?: $r->full_name ?: $r->name_en) : ($r->name_en ?: $r->full_name ?: $r->name_ar);
        return (string) ($n ?: '');
    }

    private function notify(?int $userId, string $title, ?string $body): void
    {
        if (!$userId) {
            return;
        }
        try {
            $this->notifications->notify($userId, 'id_card', $title, $body, '/academic-staff/id-card', 'normal');
        } catch (\Throwable $e) {
        }
    }

    private function inList(array $names): string
    {
        return "'" . implode("','", $names) . "'";
    }

    /** SQL: العضو قيادي (برتبته أو بمنصب فعّال). بيعتمد على alias s (academic_staff) و r (academic_ranks). */
    private function leadSql(): string
    {
        $in = $this->inList(self::LEAD);
        return "(coalesce(r.name_en in ($in), 0) or exists (select 1 from staff_assignments a join academic_ranks ar on ar.id = a.academic_rank_id "
            . "where a.academic_staff_id = s.id and a.is_active = 1 and (a.end_date is null or a.end_date >= curdate()) and ar.name_en in ($in)))";
    }

    private function kindSql(string $kind): string
    {
        $lead = $this->leadSql();
        $ta = 'coalesce(r.name_en in (' . $this->inList(self::TA) . '), 0)';
        $emp = "coalesce(r.category = 'administrative', 0)";
        return match ($kind) {
            'dean' => $lead,
            'ta' => "(not $lead and $ta)",
            'employee' => "(not $lead and not $ta and $emp)",
            default => "(not $lead and not $ta and not $emp)",
        };
    }

    /** @return array<int, array{ar:string,en:string}> أعلى منصب قيادي فعّال لكل عضو (staffId => [ar,en]). */
    private function leadershipOf(array $staffIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $staffIds))));
        if (!$ids) {
            return [];
        }
        $rows = DB::table('staff_assignments as a')->join('academic_ranks as r', 'r.id', '=', 'a.academic_rank_id')
            ->whereIn('a.academic_staff_id', $ids)->where('a.is_active', 1)
            ->where(fn ($w) => $w->whereNull('a.end_date')->orWhere('a.end_date', '>=', gmdate('Y-m-d')))
            ->whereIn('r.name_en', self::LEAD)->orderBy('r.sort_order')
            ->get(['a.academic_staff_id', 'r.name_ar', 'r.name_en']);
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->academic_staff_id] ??= ['ar' => (string) $r->name_ar, 'en' => (string) $r->name_en];
        }
        return $out;
    }

    /**
     * يحدد نوع الكارت والمسمى المطبوع.
     * @return array{key:string, title_ar:?string, title_en:?string, en:string, ar:string, color:string, label:string}
     */
    private function kindOf(object $r, ?array $lead, string $l): array
    {
        if ($lead || in_array((string) $r->rank_en, self::LEAD, true)) {
            $key = 'dean';
            $tAr = $lead['ar'] ?? $r->rank_ar;
            $tEn = $lead['en'] ?? $r->rank_en;
        } elseif (in_array((string) $r->rank_en, self::TA, true)) {
            $key = 'ta';
            $tAr = $r->rank_ar;
            $tEn = $r->rank_en;
        } elseif (($r->rank_cat ?? null) === 'administrative') {
            $key = 'employee';
            $tAr = $r->rank_ar;
            $tEn = $r->rank_en;
        } else {
            $key = 'doctor';
            $tAr = $r->rank_ar;
            $tEn = $r->rank_en;
        }
        $m = self::KINDS[$key];
        $tAr = $tAr ?: $m['ar'];
        $tEn = $tEn ?: $m['en'];
        return [
            'key' => $key, 'title_ar' => $tAr, 'title_en' => $tEn, 'en' => $tEn, 'ar' => $tAr, 'color' => $m['color'],
            'label' => $this->ar($l) ? $m['ar'] : $m['en'],
        ];
    }

    private function staffBase(array $scope)
    {
        $q = DB::table('academic_staff as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.university_id', $scope['universityId']);
        return ($scope['role'] ?? null) === 'faculty' ? $q->where('s.faculty_id', (int) $scope['facultyId']) : $q;
    }

    private function staffRow(int $staffId, ?array $scope = null): ?object
    {
        $q = DB::table('academic_staff as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id')
            ->leftJoin('departments as d', 'd.id', '=', 's.department_id')
            ->leftJoin('academic_ranks as r', 'r.id', '=', 's.academic_rank_id')
            ->where('s.id', $staffId);
        if ($scope) {
            $q->where('s.university_id', $scope['universityId']);
            if (($scope['role'] ?? null) === 'faculty') {
                $q->where('s.faculty_id', (int) $scope['facultyId']);
            }
        }
        return $q->first([
            's.id', 's.user_id', 's.university_id', 's.faculty_id', 's.staff_number', 's.status',
            'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.avatar_path',
            'fc.name_ar as fac_ar', 'fc.name_en as fac_en', 'fc.logo_path as fac_logo',
            'd.name_ar as dep_ar', 'd.name_en as dep_en',
            'r.name_ar as rank_ar', 'r.name_en as rank_en', 'r.category as rank_cat',
        ]);
    }

    private function presentCard(object $c): array
    {
        return [
            'id' => (int) $c->id, 'serial' => $c->serial, 'reason' => $c->reason, 'status' => $c->status, 'kind' => $c->kind,
            'study_year' => $c->study_year_label, 'valid_until' => $c->valid_until,
            'printed_at' => $c->printed_at ? Carbon::parse($c->printed_at, 'UTC')->toIso8601String() : null,
            'print_count' => (int) $c->print_count, 'note' => $c->note, 'void_reason' => $c->void_reason,
            'created_at' => $c->created_at ? Carbon::parse($c->created_at, 'UTC')->toIso8601String() : null,
        ];
    }

    // ---------------------------------------------------------------- roster

    private function rosterBase(array $scope)
    {
        return $this->staffBase($scope)
            ->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id')
            ->leftJoin('departments as d', 'd.id', '=', 's.department_id')
            ->leftJoin('academic_ranks as r', 'r.id', '=', 's.academic_rank_id')
            ->leftJoin('staff_id_cards as c', 'c.id', '=', DB::raw(self::LATEST_CARD));
    }

    public function roster(array $scope, array $f, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $label = $this->cards->studyYearLabel();

        $agg = $this->rosterBase($scope)->selectRaw(
            "count(*) as total, sum(c.id is null) as none, sum(c.status = 'ready') as ready, sum(c.status = 'printed') as printed, "
            . "sum(c.id is null or c.study_year_label is null or c.study_year_label <> ?) as renew, "
            . 'sum(' . $this->kindSql('doctor') . ') as k_doctor, sum(' . $this->kindSql('ta') . ') as k_ta, '
            . 'sum(' . $this->kindSql('dean') . ') as k_dean, sum(' . $this->kindSql('employee') . ') as k_employee',
            [$label]
        )->first();

        $q = $this->rosterBase($scope);
        if (!empty($f['q'])) {
            $like = '%' . addcslashes(trim((string) $f['q']), '%_\\') . '%';
            $q->where(function ($w) use ($like) {
                $w->where('u.full_name', 'like', $like)->orWhere('u.name_ar', 'like', $like)->orWhere('u.name_en', 'like', $like)
                    ->orWhere('u.email', 'like', $like)->orWhere('s.staff_number', 'like', $like)->orWhere('c.serial', 'like', $like);
            });
        }
        if (!empty($f['faculty_id']) && $scope['role'] !== 'faculty') {
            $q->where('s.faculty_id', (int) $f['faculty_id']);
        }
        $kind = (string) ($f['kind'] ?? '');
        if (isset(self::KINDS[$kind])) {
            $q->whereRaw($this->kindSql($kind));
        }
        $status = (string) ($f['status'] ?? '');
        if ($status === 'none') {
            $q->whereNull('c.id');
        } elseif ($status === 'needs_renewal') {
            $q->where(fn ($w) => $w->whereNull('c.id')->orWhereNull('c.study_year_label')->orWhere('c.study_year_label', '<>', $label));
        } elseif (in_array($status, ['ready', 'printed'], true)) {
            $q->where('c.status', $status);
        }

        $total = (clone $q)->count();
        $per = max(5, min(100, (int) ($f['per_page'] ?? 20)));
        $page = max(1, (int) ($f['page'] ?? 1));
        $rows = $q->orderBy('u.full_name')->offset(($page - 1) * $per)->limit($per)->get([
            's.id', 's.user_id', 's.staff_number', 's.faculty_id', 's.status as staff_status',
            'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.avatar_path',
            'fc.name_ar as fac_ar', 'fc.name_en as fac_en', 'd.name_ar as dep_ar', 'd.name_en as dep_en',
            'r.name_ar as rank_ar', 'r.name_en as rank_en', 'r.category as rank_cat',
            'c.id as card_id', 'c.serial', 'c.status as card_status', 'c.reason as card_reason', 'c.study_year_label',
            'c.valid_until', 'c.printed_at', 'c.print_count',
        ]);
        $lead = $this->leadershipOf($rows->pluck('id')->all());

        $data = $rows->map(function ($r) use ($l, $label, $lead) {
            $k = $this->kindOf($r, $lead[(int) $r->id] ?? null, $l);
            return [
                'id' => (int) $r->id, 'name' => $this->nameOf($r, $l), 'name_ar' => $r->name_ar ?: $r->full_name, 'name_en' => $r->name_en ?: $r->full_name,
                'email' => $r->email, 'staff_number' => $r->staff_number, 'avatar_path' => $r->avatar_path,
                'faculty_id' => $r->faculty_id ? (int) $r->faculty_id : null,
                'faculty' => $this->ar($l) ? ($r->fac_ar ?: $r->fac_en) : ($r->fac_en ?: $r->fac_ar),
                'department' => $this->ar($l) ? ($r->dep_ar ?: $r->dep_en) : ($r->dep_en ?: $r->dep_ar),
                'kind' => ['key' => $k['key'], 'label' => $k['label'], 'color' => $k['color']],
                'title' => $this->ar($l) ? $k['title_ar'] : $k['title_en'],
                'account_status' => $r->staff_status,
                'card' => $r->card_id ? [
                    'id' => (int) $r->card_id, 'serial' => $r->serial, 'status' => $r->card_status, 'reason' => $r->card_reason,
                    'study_year' => $r->study_year_label, 'valid_until' => $r->valid_until,
                    'printed_at' => $r->printed_at ? Carbon::parse($r->printed_at, 'UTC')->toIso8601String() : null,
                    'print_count' => (int) $r->print_count, 'fee_amount' => 0,
                ] : null,
                'needs_renewal' => !$r->card_id || $r->study_year_label !== $label,
                'has_photo' => !empty($r->avatar_path),
                'photo_ok' => $r->avatar_path ? $this->photos()->isIdPhotoCompliant((int) $r->user_id) : null,
            ];
        })->values()->all();

        return $this->ok($data) + ['meta' => [
            'total' => $total, 'page' => $page, 'per_page' => $per, 'study_year' => $label,
            'counts' => [
                'total' => (int) ($agg->total ?? 0), 'none' => (int) ($agg->none ?? 0), 'ready' => (int) ($agg->ready ?? 0),
                'printed' => (int) ($agg->printed ?? 0), 'needs_renewal' => (int) ($agg->renew ?? 0),
                'doctor' => (int) ($agg->k_doctor ?? 0), 'ta' => (int) ($agg->k_ta ?? 0), 'dean' => (int) ($agg->k_dean ?? 0), 'employee' => (int) ($agg->k_employee ?? 0),
            ],
        ]];
    }

    // ---------------------------------------------------------------- issuing / requests

    private function createCard(array $scope, object $staff, string $reason, ?string $note, string $l): array
    {
        $uid = (int) $staff->university_id;
        $label = $this->cards->studyYearLabel();
        $kind = $this->kindOf($staff, $this->leadershipOf([(int) $staff->id])[(int) $staff->id] ?? null, $l)['key'];
        $now = now();

        $out = DB::transaction(function () use ($scope, $staff, $reason, $note, $uid, $label, $kind, $now) {
            // الفاقد/المسروق: الكارت القديم المطبوع يبطل فورًا.
            if (in_array($reason, ['lost', 'stolen'], true)) {
                DB::table('staff_id_cards')->where('staff_id', $staff->id)->where('status', 'printed')
                    ->update(['status' => 'void', 'voided_at' => $now, 'void_reason' => $reason === 'lost' ? 'أُبلغ عن فقدان البطاقة' : 'أُبلغ عن سرقة البطاقة', 'updated_at' => $now]);
            }
            $id = (int) DB::table('staff_id_cards')->insertGetId([
                'university_id' => $uid, 'faculty_id' => $staff->faculty_id ?: null, 'staff_id' => $staff->id,
                'serial' => 'TMP-' . bin2hex(random_bytes(8)), 'qr_token' => bin2hex(random_bytes(16)), 'reason' => $reason,
                'status' => 'ready', 'kind' => $kind, 'study_year_label' => $label,
                'requested_by_user_id' => $scope['userId'] ?? null, 'requested_by_role' => $scope['role'] ?? null,
                'note' => $note ? mb_substr($note, 0, 500) : null, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $serial = sprintf('IDF-%s-%06d', substr($label, 0, 4), $id);
            DB::table('staff_id_cards')->where('id', $id)->update(['serial' => $serial]);
            return ['id' => $id, 'serial' => $serial];
        });

        $this->notify((int) $staff->user_id, 'كارت الهوية جاهز للطباعة', 'رقم الكارت: ' . $out['serial']);
        return $out;
    }

    private function openCard(int $staffId): ?object
    {
        return DB::table('staff_id_cards')->where('staff_id', $staffId)->where('status', 'ready')->orderByDesc('id')->first();
    }

    /** طلب كارت لعضو (إدارة: أي سبب — العضو نفسه: بدل فاقد/تالف/مسروق لكارته بس). */
    public function request(array $scope, int $staffId, string $reason, ?string $note, string $l): array
    {
        if (!in_array($reason, self::REASONS, true)) {
            return $this->fail($l, 'سبب الإصدار غير صحيح.', 'Invalid reason.');
        }
        $bySelf = ($scope['role'] ?? null) === 'academic_staff';
        if ($bySelf) {
            if ((int) ($scope['staffId'] ?? 0) !== $staffId || !in_array($reason, self::REPLACEMENT_REASONS, true)) {
                return $this->fail($l, 'يمكنك طلب بدل فاقد/تالف/مسروق لبطاقتك فقط.', 'You can only request a replacement for your own card.', 403);
            }
            $staff = $this->staffRow($staffId, ['role' => 'university', 'universityId' => $scope['universityId']]);
        } elseif ($this->isManager($scope)) {
            $staff = $this->staffRow($staffId, $scope);
        } else {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        if (!$staff) {
            return $this->fail($l, 'العضو غير موجود.', 'Staff member not found.', 404);
        }
        if ($this->openCard($staffId)) {
            return $this->fail($l, 'توجد بطاقة جاهزة للطباعة بالفعل لهذا العضو.', 'This person already has a card ready to print.', 409);
        }
        if (in_array($reason, ['initial', 'new_year'], true)
            && DB::table('staff_id_cards')->where('staff_id', $staffId)->where('status', 'printed')->where('study_year_label', $this->cards->studyYearLabel())->exists()) {
            return $this->fail($l, 'لدى العضو بطاقة مطبوعة لهذه السنة الدراسية بالفعل. وإذا ضاعت أو تلفت فاطلب «بدل فاقد/تالف».', 'A printed card already exists for this study year. Use a replacement reason if it was lost or damaged.', 409);
        }
        if ($reason === 'data_change' && !DB::table('staff_id_cards')->where('staff_id', $staffId)->where('status', 'printed')->exists()) {
            $reason = 'initial';
        }
        $res = $this->createCard($scope, $staff, $reason, $note, $l);
        return $this->ok($this->cardById((int) $res['id']), $this->ar($l) ? 'الكارت جاهز للطباعة.' : 'The card is ready to print.');
    }

    /** إصدار جماعي لبداية السنة: staffIds محدّدين، أو allNeeding لكل الأعضاء النشطين اللي محتاجين كارت. */
    public function bulkIssue(array $scope, array $staffIds, bool $allNeeding, string $reason, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        if (!in_array($reason, ['initial', 'new_year'], true)) {
            $reason = 'new_year';
        }
        $label = $this->cards->studyYearLabel();
        $q = $this->staffBase($scope);
        if ($allNeeding) {
            $q->where('s.status', 'active')->where('u.status', 'active');
        } else {
            $ids = array_values(array_unique(array_filter(array_map('intval', $staffIds))));
            if (!$ids) {
                return $this->fail($l, 'اختار أعضاء أو «كل المحتاجين».', 'Select people or choose "all that need a card".');
            }
            $q->whereIn('s.id', array_slice($ids, 0, 2000));
        }
        $list = $q->pluck('s.id')->all();
        $created = 0;
        $skipped = 0;
        $cardIds = [];
        foreach ($list as $sid) {
            $has = DB::table('staff_id_cards')->where('staff_id', $sid)
                ->where(fn ($w) => $w->where('status', 'ready')->orWhere(fn ($x) => $x->where('status', 'printed')->where('study_year_label', $label)))
                ->exists();
            if ($has) {
                $skipped++;
                continue;
            }
            $staff = $this->staffRow((int) $sid, $scope);
            if (!$staff) {
                continue;
            }
            $r = $this->createCard($scope, $staff, $reason, null, $l);
            $cardIds[] = (int) $r['id'];
            $created++;
        }
        return $this->ok(['created' => $created, 'skipped' => $skipped, 'card_ids' => $cardIds], $this->ar($l)
            ? "تم إصدار {$created} كارت" . ($skipped ? " (تم تخطي {$skipped} لديهم بطاقة لهذه السنة)" : '') . '.'
            : "Issued {$created} cards" . ($skipped ? " ({$skipped} skipped — already have a card this year)" : '') . '.');
    }

    // ---------------------------------------------------------------- print / preview

    private function cardById(int $id): ?array
    {
        $c = DB::table('staff_id_cards')->where('id', $id)->first();
        return $c ? $this->presentCard($c) : null;
    }

    /** payload الكارت المطلوب رسمه — نفس شكل كارت الطالب (level = شارة النوع/المسمى) + holder = staff. */
    private function printPayload(object $c, string $l): array
    {
        $s = $this->staffRow((int) $c->staff_id);
        $uni = DB::table('universities')->where('id', $c->university_id)->first(['official_name_ar', 'official_name_en', 'logo_path', 'website']);
        $settings = $this->cards->settingsFor((int) $c->university_id, $c->faculty_id ? (int) $c->faculty_id : null);
        $k = $this->kindOf($s ?: (object) ['rank_en' => null, 'rank_ar' => null, 'rank_cat' => null], $s ? ($this->leadershipOf([(int) $s->id])[(int) $s->id] ?? null) : null, $l);
        // الكارت المطبوع بيثبّت النوع وقت الطباعة؛ اللي لسه ما اتطبعش بياخد النوع الحالي.
        if (in_array($c->status, ['printed', 'void'], true) && isset(self::KINDS[$c->kind])) {
            $k['key'] = $c->kind;
            $k['color'] = self::KINDS[$c->kind]['color'];
        }
        $validUntil = $c->valid_until ?: Carbon::now('UTC')->addYears((int) $settings['validity_years'])->format('Y-m-d');
        return [
            'holder' => 'staff',
            'card_id' => (int) $c->id, 'serial' => $c->serial, 'qr_token' => $c->qr_token, 'reason' => $c->reason, 'status' => $c->status,
            'name_ar' => $s ? ($s->name_ar ?: $s->full_name) : null, 'name_en' => $s ? ($s->name_en ?: $s->full_name) : null,
            'staff_number' => $s->staff_number ?? null, 'student_number' => $s->staff_number ?? null,
            'avatar_path' => $s->avatar_path ?? null, 'photo_path' => $s ? $this->photos()->idPhotoFor((int) $s->user_id) : null,
            'faculty_ar' => $s->fac_ar ?? null, 'faculty_en' => $s->fac_en ?? null, 'faculty_logo' => $s->fac_logo ?? null,
            'department_ar' => $s->dep_ar ?? null, 'department_en' => $s->dep_en ?? null,
            'university_ar' => $uni->official_name_ar ?? null, 'university_en' => $uni->official_name_en ?? null, 'university_logo' => $uni->logo_path ?? null, 'university_website' => $uni->website ?? null,
            'title_ar' => $k['title_ar'], 'title_en' => $k['title_en'],
            'kind' => ['key' => $k['key'], 'ar' => self::KINDS[$k['key']]['ar'], 'en' => self::KINDS[$k['key']]['en'], 'color' => $k['color']],
            'level' => ['key' => 'k_' . $k['key'], 'en' => $k['title_en'], 'ar' => $k['title_ar'], 'color' => $k['color'], 'label' => $this->ar($l) ? $k['title_ar'] : $k['title_en'], 'year' => null],
            'study_year' => $c->study_year_label ?: $this->cards->studyYearLabel(),
            'valid_until' => $validUntil, 'print_count' => (int) $c->print_count, 'settings' => $settings,
        ];
    }

    /** الكروت ready تتحوّل printed (والقديمة المطبوعة لنفس العضو بتتلغي)، والـ printed → إعادة طباعة (عدّاد بس). */
    public function print(array $scope, array $cardIds, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $cardIds))));
        if (!$ids) {
            return $this->fail($l, 'لا توجد بطاقات للطباعة.', 'No cards to print.');
        }
        $ids = array_slice($ids, 0, 500);
        $q = DB::table('staff_id_cards')->where('university_id', $scope['universityId'])->whereIn('id', $ids);
        if ($scope['role'] === 'faculty') {
            $q->where('faculty_id', (int) $scope['facultyId']);
        }
        $cards = $q->orderBy('id')->get();

        $payloads = [];
        $blocked = [];
        $now = now();
        foreach ($cards as $c) {
            if ($c->status === 'void') {
                $blocked[] = ['card_id' => (int) $c->id, 'serial' => $c->serial, 'reason' => 'void'];
                continue;
            }
            $settings = $this->cards->settingsFor((int) $c->university_id, $c->faculty_id ? (int) $c->faculty_id : null);
            $validUntil = $c->valid_until ?: Carbon::now('UTC')->addYears((int) $settings['validity_years'])->format('Y-m-d');
            $staff = $this->staffRow((int) $c->staff_id);
            $kind = $staff ? $this->kindOf($staff, $this->leadershipOf([(int) $staff->id])[(int) $staff->id] ?? null, $l)['key'] : $c->kind;
            DB::transaction(function () use ($c, $scope, $now, $validUntil, $kind) {
                DB::table('staff_id_cards')->where('staff_id', $c->staff_id)->where('status', 'printed')->where('id', '<>', $c->id)
                    ->update(['status' => 'void', 'voided_at' => $now, 'void_reason' => 'حلّت محلها بطاقة جديدة', 'updated_at' => $now]);
                $upd = [
                    'status' => 'printed', 'valid_until' => $validUntil, 'printed_by_user_id' => $scope['userId'] ?? null,
                    'printed_at' => $now, 'print_count' => DB::raw('print_count + 1'), 'updated_at' => $now,
                ];
                if ($c->status === 'ready') {
                    $upd['kind'] = $kind;
                }
                DB::table('staff_id_cards')->where('id', $c->id)->update($upd);
            });
            $fresh = DB::table('staff_id_cards')->where('id', $c->id)->first();
            $payloads[] = $this->printPayload($fresh, $l);
            if ($c->status === 'ready' && $staff) {
                $this->notify((int) $staff->user_id, 'تم طباعة كارت الهوية', 'كارتك اتطبع — استلمه من إدارة الجامعة/الكلية. رقم الكارت: ' . $c->serial);
            }
        }
        if (!$payloads) {
            return $this->fail($l, $blocked ? 'الكروت المحدّدة ملغية.' : 'الكروت المحدّدة غير موجودة.', $blocked ? 'The selected cards are void.' : 'Selected cards not found.', $blocked ? 409 : 404);
        }
        return $this->ok(['cards' => $payloads, 'blocked' => $blocked], $this->ar($l) ? 'الكروت جاهزة للطباعة.' : 'Cards are ready to print.');
    }

    public function preview(array $scope, int $cardId, string $l): array
    {
        $c = DB::table('staff_id_cards')->where('id', $cardId)->where('university_id', $scope['universityId'])->first();
        if (!$c) {
            return $this->fail($l, 'الكارت غير موجود.', 'Card not found.', 404);
        }
        $allowed = $this->isManager($scope) && ($scope['role'] !== 'faculty' || (int) $c->faculty_id === (int) $scope['facultyId']);
        $own = ($scope['role'] ?? null) === 'academic_staff' && (int) ($scope['staffId'] ?? 0) === (int) $c->staff_id;
        if (!$allowed && !$own) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        return $this->ok($this->printPayload($c, $l));
    }

    public function void(array $scope, int $cardId, ?string $reason, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $q = DB::table('staff_id_cards')->where('id', $cardId)->where('university_id', $scope['universityId']);
        if ($scope['role'] === 'faculty') {
            $q->where('faculty_id', (int) $scope['facultyId']);
        }
        $c = $q->first();
        if (!$c) {
            return $this->fail($l, 'الكارت غير موجود.', 'Card not found.', 404);
        }
        if ($c->status === 'void') {
            return $this->fail($l, 'الكارت ملغي بالفعل.', 'The card is already void.', 409);
        }
        DB::table('staff_id_cards')->where('id', $c->id)->update([
            'status' => 'void', 'voided_at' => now(), 'void_reason' => $reason ? mb_substr($reason, 0, 300) : null, 'updated_at' => now(),
        ]);
        return $this->ok(null, $this->ar($l) ? 'تم إلغاء الكارت.' : 'Card voided.');
    }

    // ---------------------------------------------------------------- history / own card

    public function history(array $scope, int $staffId, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $s = $this->staffRow($staffId, $scope);
        if (!$s) {
            return $this->fail($l, 'العضو غير موجود.', 'Staff member not found.', 404);
        }
        $k = $this->kindOf($s, $this->leadershipOf([$staffId])[$staffId] ?? null, $l);
        $cards = DB::table('staff_id_cards')->where('staff_id', $staffId)->orderByDesc('id')->get();
        return $this->ok([
            'staff' => [
                'id' => (int) $s->id, 'name' => $this->nameOf($s, $l), 'staff_number' => $s->staff_number, 'avatar_path' => $s->avatar_path,
                'photo_ok' => $s->avatar_path ? $this->photos()->isIdPhotoCompliant((int) $s->user_id) : null,
                'faculty' => $this->ar($l) ? ($s->fac_ar ?: $s->fac_en) : ($s->fac_en ?: $s->fac_ar),
                'department' => $this->ar($l) ? ($s->dep_ar ?: $s->dep_en) : ($s->dep_en ?: $s->dep_ar),
                'title' => $this->ar($l) ? $k['title_ar'] : $k['title_en'],
                'kind' => ['key' => $k['key'], 'label' => $k['label'], 'color' => $k['color']],
            ],
            'cards' => $cards->map(fn ($c) => $this->presentCard($c))->values()->all(),
            'study_year' => $this->cards->studyYearLabel(),
        ]);
    }

    /** صفحة العضو: حالة كارته + معاينته + طلب بدل. */
    public function mine(array $scope, string $l): array
    {
        if (($scope['role'] ?? null) !== 'academic_staff' || empty($scope['staffId'])) {
            return $this->fail($l, 'لأعضاء هيئة التدريس والعاملين فقط.', 'Faculty and staff only.', 403);
        }
        $sid = (int) $scope['staffId'];
        $s = $this->staffRow($sid);
        if (!$s) {
            return $this->fail($l, 'العضو غير موجود.', 'Staff member not found.', 404);
        }
        $k = $this->kindOf($s, $this->leadershipOf([$sid])[$sid] ?? null, $l);
        $cards = DB::table('staff_id_cards')->where('staff_id', $sid)->orderByDesc('id')->limit(30)->get();
        $current = $cards->first(fn ($c) => in_array($c->status, ['ready', 'printed'], true));
        return $this->ok([
            'staff' => [
                'id' => $sid, 'name' => $this->nameOf($s, $l), 'staff_number' => $s->staff_number, 'avatar_path' => $s->avatar_path,
                'faculty' => $this->ar($l) ? ($s->fac_ar ?: $s->fac_en) : ($s->fac_en ?: $s->fac_ar),
                'department' => $this->ar($l) ? ($s->dep_ar ?: $s->dep_en) : ($s->dep_en ?: $s->dep_ar),
                'title' => $this->ar($l) ? $k['title_ar'] : $k['title_en'],
                'kind' => ['key' => $k['key'], 'label' => $k['label'], 'color' => $k['color']],
            ],
            'current' => $current ? $this->presentCard($current) : null,
            'history' => $cards->map(fn ($c) => $this->presentCard($c))->values()->all(),
            'has_photo' => !empty($s->avatar_path),
            'photo_ok' => $s->avatar_path ? $this->photos()->isIdPhotoCompliant((int) $s->user_id) : null,
            'can_request' => !$this->openCard($sid),
            'study_year' => $this->cards->studyYearLabel(),
        ]);
    }

    // ---------------------------------------------------------------- public verification (بيناديها IdCardService)

    private function verifyState(object $c): string
    {
        $expired = $c->valid_until && $c->valid_until < gmdate('Y-m-d');
        return $c->status === 'void' ? 'void' : ($expired ? 'expired' : 'valid');
    }

    private function maskNumber(?string $n): ?string
    {
        return $n ? (mb_strlen($n) > 4 ? str_repeat('•', mb_strlen($n) - 3) . mb_substr($n, -3) : $n) : null;
    }

    private function publicRow(object $s, string $state, ?object $c, string $l): array
    {
        $k = $this->kindOf($s, $this->leadershipOf([(int) $s->id])[(int) $s->id] ?? null, $l);
        if ($c && isset(self::KINDS[$c->kind])) {
            $k['key'] = $c->kind;
        }
        $uni = DB::table('universities')->where('id', $s->university_id)->first(['official_name_ar', 'official_name_en']);
        return [
            'holder' => 'staff', 'state' => $state, 'serial' => $c->serial ?? null, 'valid_until' => $c->valid_until ?? null,
            'name' => $this->nameOf($s, $l), 'staff_number' => $this->maskNumber($s->staff_number),
            'kind' => $k['key'], 'kind_label' => $this->ar($l) ? self::KINDS[$k['key']]['ar'] : self::KINDS[$k['key']]['en'],
            'title' => $this->ar($l) ? $k['title_ar'] : $k['title_en'],
            'department' => $this->ar($l) ? ($s->dep_ar ?: $s->dep_en) : ($s->dep_en ?: $s->dep_ar),
            'faculty' => $this->ar($l) ? ($s->fac_ar ?: $s->fac_en) : ($s->fac_en ?: $s->fac_ar),
            'university' => $this->ar($l) ? ($uni->official_name_ar ?? null) : ($uni->official_name_en ?? null),
            'photo' => $state === 'none' ? null : $this->photos()->idPhotoFor((int) $s->user_id),
        ];
    }

    public function verify(string $token, string $l): array
    {
        $c = DB::table('staff_id_cards')->where('qr_token', $token)->first();
        if (!$c || $c->status === 'ready') {
            return $this->fail($l, 'الكارت غير موجود أو لم يُطبع بعد.', 'Card not found or not printed yet.', 404);
        }
        $s = $this->staffRow((int) $c->staff_id);
        if (!$s) {
            return $this->fail($l, 'الكارت غير موجود.', 'Card not found.', 404);
        }
        return $this->ok($this->publicRow($s, $this->verifyState($c), $c, $l));
    }

    /** بحث بالرقم أو الاسم الثلاثي (بيناديه IdCardService::lookupPeople). @return array<int, array> */
    public function lookup(string $by, string $q, string $l): array
    {
        $b = DB::table('academic_staff as s')->join('users as u', 'u.id', '=', 's.user_id');
        if ($by === 'number') {
            $b->where('s.staff_number', $q);
        } else {
            $like = addcslashes($q, '%_\\') . '%';
            $b->where(fn ($w) => $w->where('u.full_name', 'like', $like)->orWhere('u.name_ar', 'like', $like)->orWhere('u.name_en', 'like', $like));
        }
        $ids = $b->orderBy('u.full_name')->limit(5)->pluck('s.id')->all();
        $out = [];
        foreach ($ids as $id) {
            $s = $this->staffRow((int) $id);
            if (!$s) {
                continue;
            }
            $c = DB::table('staff_id_cards')->where('staff_id', $id)->whereIn('status', ['printed', 'void'])
                ->orderByRaw("status = 'printed' desc")->orderByDesc('id')->first();
            $out[] = $this->publicRow($s, $c ? $this->verifyState($c) : 'none', $c, $l);
        }
        return $out;
    }
}
