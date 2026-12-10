<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * كروت الهوية الجامعية.
 *
 * الدورة:
 *   - بداية السنة: الجامعة/الكلية تولّد كروت (reason = new_year) لكل الطلاب أو المحدّدين وتطبعها جماعي.
 *   - بدل فاقد / تالف / مسروق: الإدارة (أو الطالب نفسه) يفتح طلب → بيتولّد **مستحق في نظام المصاريف** (student_fees)
 *     بالمبلغ المضبوط في الإعدادات، بيظهر عند الطالب في صفحة «المصاريف» فيدفعه ويبعت إخطار الدفع، والإدارة تأكّده.
 *     أول ما المستحق يبقى مدفوع (أو معفى) الكارت بيتحوّل لـ ready وساعتها بس يتطبع.
 *   - الطباعة بتسجّل مين طبع ومتى وكام مرة، وبتلغي أي كارت قديم مطبوع للطالب نفسه (الكارت الجديد هو الصالح الوحيد).
 *   - الفاقد/المسروق بيتلغى كارته القديم فورًا لحظة فتح الطلب (عشان محدّش يستخدمه)، والتالف بيتلغى عند طباعة البديل.
 *
 * `$scope` هو نفس مصفوفة FeeApiController::scope() (role, universityId, facultyId, studentId, userId).
 * الحالات: awaiting_payment → ready → printed | void.
 */
class IdCardService
{
    public const REASONS = ['initial', 'new_year', 'lost', 'damaged', 'stolen', 'data_change'];
    public const REPLACEMENT_REASONS = ['lost', 'damaged', 'stolen'];
    private const TZ = 'Africa/Cairo';

    public function __construct(
        private NotificationService $notifications,
        private FeePricingService $pricing,
        private FeeMailer $mailer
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

    private function cents($v): int
    {
        return (int) round(((float) $v) * 100);
    }

    /** السنة الدراسية الحالية بتوقيت القاهرة: من أغسطس لأغسطس. مثال 2026/2027. */
    public function studyYearLabel(?Carbon $now = null): string
    {
        $now = ($now ?: Carbon::now(self::TZ))->copy()->setTimezone(self::TZ);
        $y = (int) $now->format('Y');
        $start = ((int) $now->format('n')) >= 8 ? $y : $y - 1;
        return $start . '/' . ($start + 1);
    }

    /** أسماء السنين الافتراضية: [سنة => [إنجليزي, عربي, لون]]. الجامعة/الكلية بتعدّلها من صفحة «قواعد الكارت». */
    public const DEFAULT_LEVELS = [
        1 => ['Freshman', 'الفرقة الأولى', '#1f9d6b'],
        2 => ['Sophomore', 'الفرقة الثانية', '#2c7be5'],
        3 => ['Junior', 'الفرقة الثالثة', '#8a4fd6'],
        4 => ['Senior', 'الفرقة الرابعة', '#d2751a'],
        5 => ['Fifth Year', 'الفرقة الخامسة', '#b0243d'],
        6 => ['Sixth Year', 'الفرقة السادسة', '#0f766e'],
        7 => ['Seventh Year', 'الفرقة السابعة', '#6b7280'],
    ];

    public function defaultLevels(): array
    {
        $out = [];
        foreach (self::DEFAULT_LEVELS as $y => [$en, $ar, $color]) {
            $out[$y] = ['en' => $en, 'ar' => $ar, 'color' => $color];
        }
        return $out;
    }

    /** يدمج اللي اتكتب مع الافتراضي ويضمن 7 سنين بأسماء قصيرة وألوان صحيحة. */
    private function normalizeLevels($raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $out = $this->defaultLevels();
        foreach ($out as $y => $def) {
            $in = $raw[$y] ?? $raw[(string) $y] ?? null;
            if (!is_array($in)) {
                continue;
            }
            $en = isset($in['en']) ? trim((string) $in['en']) : '';
            $ar = isset($in['ar']) ? trim((string) $in['ar']) : '';
            $color = $in['color'] ?? null;
            $out[$y] = [
                'en' => $en !== '' ? mb_substr($en, 0, 40) : $def['en'],
                'ar' => $ar !== '' ? mb_substr($ar, 0, 40) : $def['ar'],
                'color' => (is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/', $color)) ? $color : $def['color'],
            ];
        }
        return $out;
    }

    private function decodeLevels($v): ?array
    {
        if (is_string($v) && $v !== '') {
            $v = json_decode($v, true);
        }
        return is_array($v) ? $this->normalizeLevels($v) : null;
    }

    /** المستوى الدراسي من الفرقة حسب قواعد الكارت (Freshman / Sophomore / Junior / Senior… أو أي اسم الإدارة كتبه). */
    public function level(?int $year, string $l, ?array $levels = null): array
    {
        $empty = ['key' => null, 'en' => null, 'ar' => null, 'label' => null, 'color' => null, 'year' => $year ?: null];
        if (!$year) {
            return $empty;
        }
        $row = ($levels ?? $this->defaultLevels())[$year] ?? null;
        if (!$row) {
            return $empty;
        }
        return [
            'key' => 'y' . $year, 'en' => $row['en'], 'ar' => $row['ar'], 'color' => $row['color'], 'year' => $year,
            'label' => $this->ar($l) ? ($row['ar'] ?: $row['en']) : ($row['en'] ?: $row['ar']),
        ];
    }

    private array $levelCache = [];

    private function levelsOf(int $universityId, ?int $facultyId): array
    {
        $k = $universityId . ':' . (int) $facultyId;
        return $this->levelCache[$k] ??= $this->settingsFor($universityId, $facultyId)['levels'];
    }

    private function defaults(): array
    {
        return [
            'first_issue_fee' => 0.0, 'lost_fee' => 0.0, 'damaged_fee' => 0.0, 'stolen_fee' => 0.0,
            'require_payment' => true, 'payment_due_days' => 7, 'validity_years' => 1,
            'primary_color' => '#0f4c81', 'accent_color' => '#c9a227',
            'back_text_ar' => 'هذا الكارت ملك للجامعة ويُستخدم لإثبات شخصية حامله داخل الحرم الجامعي. في حال العثور عليه يُرجى تسليمه لإدارة الجامعة.',
            'back_text_en' => 'This card is the property of the university and identifies its holder on campus. If found, please return it to the university administration.',
            'return_address' => null,
            'require_academic_year' => true,
            'levels' => $this->defaultLevels(),
            'card_design' => 'classic',
            'design_opts' => $this->emptyOpts(),
        ];
    }

    // ---------------------------------------------------------------- تصميم الكارت (classic = القديم | holo = الهولوجرام)

    public const DESIGNS = ['classic', 'holo'];

    /** بيانات التصميم الهولوجرام اللي بتتكتب على الكارت: الحروف المختصرة اللامعة، الشعارات النصية، الموقع، الإيميل. */
    private function emptyOpts(): array
    {
        return ['short_name' => '', 'tagline_en' => '', 'tagline_ar' => '', 'slogan' => '', 'website' => '', 'email' => ''];
    }

    private function cleanDesign($v): ?string
    {
        return is_string($v) && in_array($v, self::DESIGNS, true) ? $v : null;
    }

    private function normalizeOpts($raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $out = $this->emptyOpts();
        $txt = fn ($k, $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($raw[$k] ?? ''))), 0, $n);
        $out['short_name'] = mb_strtoupper(mb_substr(preg_replace('/[^\p{L}\p{N}]/u', '', (string) ($raw['short_name'] ?? '')), 0, 8));
        $out['tagline_en'] = $txt('tagline_en', 60);
        $out['tagline_ar'] = $txt('tagline_ar', 60);
        $out['slogan'] = $txt('slogan', 60);
        $out['website'] = $txt('website', 80);
        $email = $txt('email', 80);
        $out['email'] = filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
        return $out;
    }

    private function decodeOpts($v): ?array
    {
        if (is_string($v) && $v !== '') {
            $v = json_decode($v, true);
        }
        return is_array($v) ? $this->normalizeOpts($v) : null;
    }

    private function presentSettings(?object $r, ?int $facultyId, bool $inherited, ?array $fallbackLevels = null, ?array $fallbackDesign = null): array
    {
        $d = $this->defaults();
        if ($r) {
            foreach (['first_issue_fee', 'lost_fee', 'damaged_fee', 'stolen_fee'] as $k) {
                $d[$k] = (float) $r->{$k};
            }
            $d['require_payment'] = (bool) $r->require_payment;
            $d['payment_due_days'] = (int) $r->payment_due_days;
            $d['validity_years'] = max(1, (int) $r->validity_years);
            $d['require_academic_year'] = isset($r->require_academic_year) ? (bool) $r->require_academic_year : true;
            $d['levels'] = $this->decodeLevels($r->levels ?? null) ?? $fallbackLevels ?? $d['levels'];
            $d['card_design'] = $this->cleanDesign($r->card_design ?? null) ?? ($fallbackDesign['card_design'] ?? $d['card_design']);
            $d['design_opts'] = $this->decodeOpts($r->design_opts ?? null) ?? ($fallbackDesign['design_opts'] ?? $d['design_opts']);
            foreach (['primary_color', 'accent_color', 'back_text_ar', 'back_text_en', 'return_address'] as $k) {
                if ($r->{$k} !== null && $r->{$k} !== '') {
                    $d[$k] = $r->{$k};
                }
            }
        }
        if (!$r && $fallbackLevels) {
            $d['levels'] = $fallbackLevels;
        }
        if (!$r && $fallbackDesign) {
            $d['card_design'] = $fallbackDesign['card_design'] ?? $d['card_design'];
            $d['design_opts'] = $fallbackDesign['design_opts'] ?? $d['design_opts'];
        }
        return $d + ['faculty_id' => $facultyId, 'inherited' => $inherited];
    }

    /** إعدادات الكلية لو ليها override، وإلا إعدادات الجامعة، وإلا الافتراضي. أسماء السنين بتورث من الجامعة لو الكلية ماحدّدتهاش. */
    public function settingsFor(int $universityId, ?int $facultyId): array
    {
        $uni = DB::table('id_card_settings')->where('university_id', $universityId)->whereNull('faculty_id')->first();
        // التصميم (classic/holo) وبياناته بتورّث من الجامعة زي أسماء السنين لو الكلية ماحدّدتهاش.
        $uniDesign = $uni ? [
            'card_design' => $this->cleanDesign($uni->card_design ?? null) ?? 'classic',
            'design_opts' => $this->decodeOpts($uni->design_opts ?? null) ?? $this->emptyOpts(),
        ] : null;
        if ($facultyId) {
            $r = DB::table('id_card_settings')->where('university_id', $universityId)->where('faculty_id', $facultyId)->first();
            if ($r) {
                return $this->presentSettings($r, $facultyId, false, $this->decodeLevels($uni->levels ?? null), $uniDesign);
            }
        }
        return $this->presentSettings($uni, $facultyId, (bool) $facultyId);
    }

    private function feeFor(array $settings, string $reason): float
    {
        return match ($reason) {
            'lost' => (float) $settings['lost_fee'],
            'damaged' => (float) $settings['damaged_fee'],
            'stolen' => (float) $settings['stolen_fee'],
            'initial', 'new_year' => (float) $settings['first_issue_fee'],
            default => 0.0,
        };
    }

    private function studentsBase(array $scope)
    {
        $q = DB::table('students as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.university_id', $scope['universityId']);
        return ($scope['role'] ?? null) === 'faculty' ? $q->where('s.faculty_id', (int) $scope['facultyId']) : $q;
    }

    private function scopedStudent(array $scope, int $studentId): ?object
    {
        return $this->studentsBase($scope)
            ->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id')
            ->where('s.id', $studentId)
            ->first(['s.*', 'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.avatar_path', 'fc.name_ar as fac_ar', 'fc.name_en as fac_en']);
    }

    private function nameOf(object $r, string $l): string
    {
        $n = $this->ar($l) ? ($r->name_ar ?: $r->full_name ?: $r->name_en) : ($r->name_en ?: $r->full_name ?: $r->name_ar);
        return (string) ($n ?: '');
    }

    private function photos(): ProfilePhotoService
    {
        return app(ProfilePhotoService::class);
    }

    private function staffCards(): StaffIdCardService
    {
        return app(StaffIdCardService::class);
    }

    private function notify(?int $userId, string $title, ?string $body, string $link = '/student/id-card'): void
    {
        if (!$userId) {
            return;
        }
        try {
            $this->notifications->notify($userId, 'id_card', $title, $body, $link, 'normal');
        } catch (\Throwable $e) {
        }
    }

    // ---------------------------------------------------------------- payment sync

    /**
     * أي كارت منتظر دفع ومستحقه اتسدّد (أو اتعفى) يتحوّل لـ ready. بيتنادى قبل أي عرض عشان الحالة تبقى حقيقية
     * من غير ما نعدّل على FeeService.
     */
    public function syncPayments(int $universityId, ?int $facultyId = null, ?int $studentId = null): int
    {
        $q = DB::table('student_id_cards as c')
            ->join('student_fees as f', 'f.id', '=', 'c.student_fee_id')
            ->where('c.university_id', $universityId)
            ->where('c.status', 'awaiting_payment')
            ->whereIn('f.status', ['paid', 'waived']);
        if ($facultyId) {
            $q->where('c.faculty_id', $facultyId);
        }
        if ($studentId) {
            $q->where('c.student_id', $studentId);
        }
        $rows = $q->get(['c.id', 'c.student_id', 'c.serial']);
        foreach ($rows as $r) {
            $n = DB::table('student_id_cards')->where('id', $r->id)->where('status', 'awaiting_payment')
                ->update(['status' => 'ready', 'updated_at' => now()]);
            if ($n) {
                $uid = DB::table('students')->where('id', $r->student_id)->value('user_id');
                $this->notify($uid ? (int) $uid : null, 'كارت الهوية جاهز للطباعة', 'تم سداد رسوم البطاقة، وستطبعها الإدارة وتسلّمها لك. رقم البطاقة: ' . $r->serial);
            }
        }
        return $rows->count();
    }

    // ---------------------------------------------------------------- settings

    public function settings(array $scope, ?int $facultyId, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $fid = ($scope['role'] === 'faculty') ? (int) $scope['facultyId'] : ($facultyId ?: null);
        $faculties = $scope['role'] === 'faculty' ? [] : DB::table('faculties')->where('university_id', $scope['universityId'])->orderBy('name_ar')
            ->get(['id', 'name_ar', 'name_en'])->map(fn ($f) => ['id' => (int) $f->id, 'name' => $this->ar($l) ? ($f->name_ar ?: $f->name_en) : ($f->name_en ?: $f->name_ar)])->all();
        return $this->ok([
            'settings' => $this->settingsFor((int) $scope['universityId'], $fid),
            'faculties' => $faculties,
            'study_year' => $this->studyYearLabel(),
            'default_levels' => $this->defaultLevels(),
            'designs' => self::DESIGNS,
            'university' => (function () use ($scope) {
                $u = DB::table('universities')->where('id', $scope['universityId'])->first(['official_name_ar', 'official_name_en', 'website']);
                return ['name_ar' => $u->official_name_ar ?? null, 'name_en' => $u->official_name_en ?? null, 'website' => $u->website ?? null];
            })(),
            // الشعارات اللي بتتطبع على الكارت: شعار الجامعة (خلفية + الهيدر) وشعار الكلية المختارة (الهيدر).
            'logos' => [
                'university' => DB::table('universities')->where('id', $scope['universityId'])->value('logo_path'),
                'faculty' => $fid ? DB::table('faculties')->where('id', $fid)->value('logo_path') : null,
                'faculty_id' => $fid,
            ],
        ]);
    }

    public function saveSettings(array $scope, array $d, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $fid = ($scope['role'] === 'faculty') ? (int) $scope['facultyId'] : (!empty($d['faculty_id']) ? (int) $d['faculty_id'] : null);
        if ($fid && !DB::table('faculties')->where('id', $fid)->where('university_id', $scope['universityId'])->exists()) {
            return $this->fail($l, 'الكلية غير موجودة.', 'Faculty not found.', 404);
        }
        $color = fn ($v, $def) => (is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v)) ? $v : $def;
        $row = [
            'first_issue_fee' => round(max(0, (float) ($d['first_issue_fee'] ?? 0)), 2),
            'lost_fee' => round(max(0, (float) ($d['lost_fee'] ?? 0)), 2),
            'damaged_fee' => round(max(0, (float) ($d['damaged_fee'] ?? 0)), 2),
            'stolen_fee' => round(max(0, (float) ($d['stolen_fee'] ?? 0)), 2),
            'require_payment' => !empty($d['require_payment']),
            'payment_due_days' => max(1, min(60, (int) ($d['payment_due_days'] ?? 7))),
            'validity_years' => max(1, min(8, (int) ($d['validity_years'] ?? 1))),
            'primary_color' => $color($d['primary_color'] ?? null, '#0f4c81'),
            'accent_color' => $color($d['accent_color'] ?? null, '#c9a227'),
            'back_text_ar' => isset($d['back_text_ar']) && trim((string) $d['back_text_ar']) !== '' ? mb_substr(trim((string) $d['back_text_ar']), 0, 600) : null,
            'back_text_en' => isset($d['back_text_en']) && trim((string) $d['back_text_en']) !== '' ? mb_substr(trim((string) $d['back_text_en']), 0, 600) : null,
            'return_address' => isset($d['return_address']) && trim((string) $d['return_address']) !== '' ? mb_substr(trim((string) $d['return_address']), 0, 300) : null,
            'updated_by_user_id' => $scope['userId'] ?? null,
            'updated_at' => now(),
        ];
        $key = ['university_id' => $scope['universityId'], 'faculty_id' => $fid];
        $exists = DB::table('id_card_settings')->where('university_id', $scope['universityId'])
            ->when($fid, fn ($q) => $q->where('faculty_id', $fid), fn ($q) => $q->whereNull('faculty_id'))->first();
        if ($exists) {
            DB::table('id_card_settings')->where('id', $exists->id)->update($row);
        } else {
            DB::table('id_card_settings')->insert($key + $row + ['created_at' => now()]);
        }
        return $this->ok($this->settingsFor((int) $scope['universityId'], $fid), $this->ar($l) ? 'تم حفظ إعدادات الكروت.' : 'ID card settings saved.');
    }

    /**
     * قواعد الكارت: اسم ولون كل سنة دراسية + هل الفرقة الناقصة بتمنع الطباعة.
     * لو الكلية معندهاش صف إعدادات لسه، بنعمل صف جديد منسوخ فيه الإعدادات الفعّالة (رسوم/ألوان…) عشان قواعد السنين
     * ما تصفّرش الرسوم اللي كانت موروثة من الجامعة.
     */
    public function saveRules(array $scope, array $d, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $uid = (int) $scope['universityId'];
        $fid = ($scope['role'] === 'faculty') ? (int) $scope['facultyId'] : (!empty($d['faculty_id']) ? (int) $d['faculty_id'] : null);
        if ($fid && !DB::table('faculties')->where('id', $fid)->where('university_id', $uid)->exists()) {
            return $this->fail($l, 'الكلية غير موجودة.', 'Faculty not found.', 404);
        }
        $row = [
            'levels' => json_encode($this->normalizeLevels($d['levels'] ?? null), JSON_UNESCAPED_UNICODE),
            'require_academic_year' => !empty($d['require_academic_year']),
            'updated_by_user_id' => $scope['userId'] ?? null,
            'updated_at' => now(),
        ];
        // تصميم الكارت: بيتحفظ بس لو الواجهة بعتته (عشان أي عميل قديم يحفظ القواعد من غير ما يصفّر التصميم).
        if (array_key_exists('card_design', $d)) {
            $row['card_design'] = $this->cleanDesign($d['card_design']) ?? 'classic';
        }
        if (array_key_exists('design_opts', $d)) {
            $row['design_opts'] = json_encode($this->normalizeOpts($d['design_opts']), JSON_UNESCAPED_UNICODE);
        }
        // ألوان الكارت (الأساسي/التمييز) من صفحة القواعد: بتتحفظ بس لو الواجهة بعتتها وكانت #RRGGBB صحيحة.
        foreach (['primary_color', 'accent_color'] as $ck) {
            if (isset($d[$ck]) && is_string($d[$ck]) && preg_match('/^#[0-9a-fA-F]{6}$/', $d[$ck])) {
                $row[$ck] = strtolower($d[$ck]);
            }
        }
        $exists = DB::table('id_card_settings')->where('university_id', $uid)
            ->when($fid, fn ($q) => $q->where('faculty_id', $fid), fn ($q) => $q->whereNull('faculty_id'))->first();
        if ($exists) {
            DB::table('id_card_settings')->where('id', $exists->id)->update($row);
        } else {
            $eff = $this->settingsFor($uid, $fid);
            $copy = [];
            foreach (['first_issue_fee', 'lost_fee', 'damaged_fee', 'stolen_fee', 'payment_due_days', 'validity_years', 'primary_color', 'accent_color', 'back_text_ar', 'back_text_en', 'return_address'] as $k) {
                $copy[$k] = $eff[$k];
            }
            $copy['require_payment'] = (bool) $eff['require_payment'];
            DB::table('id_card_settings')->insert(['university_id' => $uid, 'faculty_id' => $fid] + $row + $copy + ['created_at' => now()]);
        }
        $this->levelCache = [];
        return $this->ok($this->settingsFor($uid, $fid), $this->ar($l) ? 'تم حفظ قواعد الكارت.' : 'Card rules saved.');
    }

    // ---------------------------------------------------------------- roster

    private const LATEST_CARD = "(select max(c2.id) from student_id_cards c2 where c2.student_id = s.id and c2.status <> 'void')";

    private function rosterBase(array $scope)
    {
        return $this->studentsBase($scope)
            ->whereNull('u.deleted_at')
            ->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id')
            ->leftJoin('student_id_cards as c', 'c.id', '=', DB::raw(self::LATEST_CARD));
    }

    private function presentCard(object $c, string $l): array
    {
        return [
            'id' => (int) $c->id, 'serial' => $c->serial, 'reason' => $c->reason, 'status' => $c->status,
            'academic_year' => $c->academic_year !== null ? (int) $c->academic_year : null,
            'study_year' => $c->study_year_label, 'fee_amount' => (float) $c->fee_amount,
            'student_fee_id' => $c->student_fee_id ? (int) $c->student_fee_id : null,
            'valid_until' => $c->valid_until, 'printed_at' => $c->printed_at ? Carbon::parse($c->printed_at, 'UTC')->toIso8601String() : null,
            'print_count' => (int) $c->print_count, 'note' => $c->note, 'void_reason' => $c->void_reason,
            'created_at' => $c->created_at ? Carbon::parse($c->created_at, 'UTC')->toIso8601String() : null,
        ];
    }

    public function roster(array $scope, array $f, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $this->syncPayments((int) $scope['universityId'], $scope['role'] === 'faculty' ? (int) $scope['facultyId'] : null);
        $label = $this->studyYearLabel();
        $repo = app(\App\Repositories\StudentRepository::class);
        $repoScope = $scope['role'] === 'faculty' ? 'faculty' : 'university';

        // فلاتر الطلاب المشتركة (نفس شاشة الطلاب): البحث (بالاسم/الرقم/الإيميل/الموبايل/رقم الكارت) والكلية/القسم/المجموعة/الفرقة/الفصل/
        // الحالة/الدعوة/النوع/الناقص/الصورة/GPA/التسجيل + الكارنيه.
        $sf = (array) ($f['filters'] ?? []);
        if (!empty($f['q']) && empty($sf['search'])) {
            $sf['search'] = trim((string) $f['q']);
        }
        // التاب القديم (status=ready…) لسه شغال: بيتحوّل لفلتر كارنيه لو الفلتر الجديد مش مبعوت.
        $legacy = (string) ($f['status'] ?? '');
        if (empty($sf['id_card']) && in_array($legacy, \App\Support\StudentFilters::ID_CARD, true)) {
            $sf['id_card'] = $legacy;
            if ($legacy === 'needs_renewal') {
                $sf['study_year_label'] = $label;
            }
        }
        if (!empty($f['faculty_id']) && empty($sf['faculty_ids'])) {
            $sf['faculty_ids'] = [(int) $f['faculty_id']];
        }
        if (!empty($f['academic_year']) && empty($sf['academic_years'])) {
            $sf['academic_years'] = [(string) (int) $f['academic_year']];
        }

        // عدّادات التابات: بنفس البحث والفلاتر (من غير فلتر الكارنيه نفسه — هو التاب).
        $countFilters = $sf;
        unset($countFilters['id_card']);
        $agg = $repo->applyFilters($this->rosterBase($scope), $repoScope, $countFilters, true)->selectRaw(
            "count(*) as total, sum(c.id is null) as none, sum(c.status = 'awaiting_payment') as awaiting, sum(c.status = 'ready') as ready, "
            . "sum(c.status = 'printed') as printed, sum(c.id is null or c.study_year_label is null or c.study_year_label <> ?) as renew, sum(s.academic_year is null) as noyear",
            [$label]
        )->first();
        // «إصدار كروت السنة» بيشتغل على الحساب كله (مش على الفلاتر) — عدد المحتاجين فيه.
        $needing = (int) ($this->rosterBase($scope)->where('u.status', 'active')
            ->whereRaw('(c.id is null or c.study_year_label is null or c.study_year_label <> ?)', [$label])->count());

        $q = $repo->applyFilters($this->rosterBase($scope), $repoScope, $sf, true);

        $total = (clone $q)->count();
        $per = max(5, min(100, (int) ($f['per_page'] ?? 20)));
        $page = max(1, (int) ($f['page'] ?? 1));
        $sorts = ['full_name' => 'u.full_name', 'student_number' => 's.student_number', 'academic_year' => 's.academic_year', 'created_at' => 's.created_at', 'gpa' => 's.gpa', 'status' => 'u.status'];
        $sortCol = $sorts[(string) ($f['sort'] ?? 'full_name')] ?? 'u.full_name';
        $dir = strtolower((string) ($f['order'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        $rows = $q->orderBy($sortCol, $dir)->orderBy('s.id')->offset(($page - 1) * $per)->limit($per)->get([
            's.id', 's.user_id', 's.student_number', 's.academic_year', 's.faculty_id', 's.faculty as faculty_text',
            'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.avatar_path', 'u.status as account_status',
            'fc.name_ar as fac_ar', 'fc.name_en as fac_en',
            'c.id as card_id', 'c.serial', 'c.status as card_status', 'c.reason as card_reason', 'c.study_year_label',
            'c.valid_until', 'c.printed_at', 'c.print_count', 'c.fee_amount', 'c.student_fee_id',
        ]);

        $uid = (int) $scope['universityId'];
        $data = $rows->map(function ($r) use ($l, $label, $uid) {
            $lv = $this->level($r->academic_year !== null ? (int) $r->academic_year : null, $l, $this->levelsOf((int) $uid, $r->faculty_id ? (int) $r->faculty_id : null));
            return [
                'id' => (int) $r->id, 'name' => $this->nameOf($r, $l), 'name_ar' => $r->name_ar ?: $r->full_name, 'name_en' => $r->name_en ?: $r->full_name,
                'email' => $r->email, 'student_number' => $r->student_number, 'avatar_path' => $r->avatar_path,
                'faculty_id' => $r->faculty_id ? (int) $r->faculty_id : null,
                'faculty' => $this->ar($l) ? ($r->fac_ar ?: $r->fac_en ?: $r->faculty_text) : ($r->fac_en ?: $r->fac_ar ?: $r->faculty_text),
                'academic_year' => $r->academic_year !== null ? (int) $r->academic_year : null, 'level' => $lv,
                'account_status' => $r->account_status,
                'card' => $r->card_id ? [
                    'id' => (int) $r->card_id, 'serial' => $r->serial, 'status' => $r->card_status, 'reason' => $r->card_reason,
                    'study_year' => $r->study_year_label, 'valid_until' => $r->valid_until,
                    'printed_at' => $r->printed_at ? Carbon::parse($r->printed_at, 'UTC')->toIso8601String() : null,
                    'print_count' => (int) $r->print_count, 'fee_amount' => (float) $r->fee_amount,
                ] : null,
                'needs_renewal' => !$r->card_id || $r->study_year_label !== $label,
                'has_photo' => !empty($r->avatar_path),
                // null = مفيش صورة، false = الصورة مش 4×6 (اترفعت قبل الشرط أو جاية من جوجل)، true = مطابقة.
                'photo_ok' => $r->avatar_path ? $this->photos()->isIdPhotoCompliant((int) $r->user_id) : null,
                'missing_year' => $r->academic_year === null,
            ];
        })->values()->all();

        return $this->ok($data) + ['meta' => [
            'total' => $total, 'page' => $page, 'per_page' => $per, 'study_year' => $label, 'needing_total' => $needing,
            'counts' => [
                'total' => (int) ($agg->total ?? 0), 'none' => (int) ($agg->none ?? 0), 'awaiting_payment' => (int) ($agg->awaiting ?? 0),
                'ready' => (int) ($agg->ready ?? 0), 'printed' => (int) ($agg->printed ?? 0), 'needs_renewal' => (int) ($agg->renew ?? 0), 'missing_year' => (int) ($agg->noyear ?? 0),
            ],
        ]];
    }

    // ---------------------------------------------------------------- issuing / requests

    private function newSerial(): string
    {
        return 'TMP-' . bin2hex(random_bytes(8));
    }

    /** يعمل كارت (وبيعمل مستحق مصاريف لو عليه رسوم). مبيتحققش من الصلاحيات — الكالر هو المسؤول. */
    private function createCard(array $scope, object $student, string $reason, ?string $note, string $l, ?array $settingsCache = null): array
    {
        $uid = (int) $scope['universityId'];
        $settings = $settingsCache ?: $this->settingsFor($uid, $student->faculty_id ? (int) $student->faculty_id : null);
        $fee = $this->feeFor($settings, $reason);
        $needsPay = $fee > 0 && $settings['require_payment'];
        $label = $this->studyYearLabel();
        $now = now();

        $out = DB::transaction(function () use ($scope, $student, $reason, $note, $uid, $settings, $fee, $needsPay, $label, $now, $l) {
            $feeId = null;
            $itemId = null;
            if ($fee > 0) {
                $dueDays = (int) $settings['payment_due_days'];
                $dueAt = Carbon::now('UTC')->addDays($dueDays);
                $reasonName = match ($reason) {
                    'lost' => 'بدل فاقد', 'damaged' => 'بدل تالف', 'stolen' => 'بدل مسروق', default => 'إصدار',
                };
                $itemId = (int) DB::table('fee_items')->insertGetId([
                    'university_id' => $uid, 'faculty_id' => $student->faculty_id ?: null,
                    'name' => "{$reasonName} كارت هوية — " . ($student->student_number ?: ('#' . $student->id)),
                    'kind' => 'service', 'amount' => $fee, 'currency' => 'EGP', 'due_on' => $dueAt->format('Y-m-d'), 'due_at' => $dueAt->format('Y-m-d H:i:s'),
                    'description' => 'رسوم كارت الهوية الجامعية (' . $reasonName . ')', 'pricing_mode' => 'fixed', 'apply_discounts' => 0,
                    'late_type' => 'none', 'late_value' => 0, 'grace_days' => 0, 'remind_days' => 2, 'send_email' => 1, 'source' => 'id_card',
                    'created_by_user_id' => $scope['userId'] ?? null, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $feeId = (int) DB::table('student_fees')->insertGetId([
                    'fee_item_id' => $itemId, 'student_id' => $student->id, 'amount' => $fee, 'paid_amount' => 0,
                    'due_on' => $dueAt->format('Y-m-d'), 'due_at' => $dueAt->format('Y-m-d H:i:s'), 'status' => 'unpaid', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->pricing->writeLines($feeId, [['kind' => 'base', 'label' => null, 'amount' => $this->cents($fee), 'meta' => null]]);
            }

            // الفاقد/المسروق: الكارت القديم المطبوع يبطل فورًا.
            if (in_array($reason, ['lost', 'stolen'], true)) {
                DB::table('student_id_cards')->where('student_id', $student->id)->where('status', 'printed')
                    ->update(['status' => 'void', 'voided_at' => $now, 'void_reason' => $reason === 'lost' ? 'الكارت اتبلّغ فاقد' : 'الكارت اتبلّغ مسروق', 'updated_at' => $now]);
            }

            $id = (int) DB::table('student_id_cards')->insertGetId([
                'university_id' => $uid, 'faculty_id' => $student->faculty_id ?: null, 'student_id' => $student->id,
                'serial' => $this->newSerial(), 'qr_token' => bin2hex(random_bytes(16)), 'reason' => $reason,
                'status' => $needsPay ? 'awaiting_payment' : 'ready',
                'academic_year' => $student->academic_year, 'study_year_label' => $label,
                'student_fee_id' => $feeId, 'fee_item_id' => $itemId, 'fee_amount' => $needsPay || $feeId ? $fee : 0,
                'requested_by_user_id' => $scope['userId'] ?? null, 'requested_by_role' => $scope['role'] ?? null,
                'note' => $note ? mb_substr($note, 0, 500) : null, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $serial = sprintf('IDC-%s-%06d', substr($label, 0, 4), $id);
            DB::table('student_id_cards')->where('id', $id)->update(['serial' => $serial]);
            return ['id' => $id, 'serial' => $serial, 'fee_id' => $feeId, 'fee' => $fee, 'needs_payment' => $needsPay, 'due_at' => $feeId ? ($dueAt ?? null) : null];
        });

        if ($out['fee_id']) {
            // فصل المهام (حوكمة الموظفين): اللي أنشأ الكارت مايقدرش يأكد دفع رسومه.
            app(StaffGovernanceService::class)->recordDuty($scope, 'card_issue', 'student_fee', (int) $out['fee_id']);
        }
        if ($out['fee_id'] && $needsPay) {
            $this->notify(
                (int) $student->user_id,
                'مطالبة جديدة: بدل كارت الهوية',
                number_format($out['fee'], 2) . ' جنيه — ادفعها من صفحة المصاريف وهيتم طباعة كارتك بعد تأكيد الدفع.',
                '/student/fees'
            );
            try {
                $this->mailer->issued([$out['fee_id']]);
            } catch (\Throwable $e) {
            }
        } else {
            $this->notify((int) $student->user_id, 'كارت الهوية جاهز للطباعة', 'رقم الكارت: ' . $out['serial']);
        }
        return $out;
    }

    private function openCard(int $studentId): ?object
    {
        return DB::table('student_id_cards')->where('student_id', $studentId)->whereIn('status', ['awaiting_payment', 'ready'])->orderByDesc('id')->first();
    }

    /** طلب كارت لطالب واحد (إدارة أو الطالب نفسه في حالات الفاقد/التالف/المسروق). */
    public function request(array $scope, int $studentId, string $reason, ?string $note, string $l): array
    {
        if (!in_array($reason, self::REASONS, true)) {
            return $this->fail($l, 'سبب الإصدار غير صحيح.', 'Invalid reason.');
        }
        $byStudent = ($scope['role'] ?? null) === 'student';
        if ($byStudent) {
            if ((int) ($scope['studentId'] ?? 0) !== $studentId || !in_array($reason, self::REPLACEMENT_REASONS, true)) {
                return $this->fail($l, 'يمكنك طلب بدل فاقد/تالف/مسروق لبطاقتك فقط.', 'You can only request a replacement for your own card.', 403);
            }
            $student = DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id')
                ->where('s.id', $studentId)->where('s.university_id', $scope['universityId'])
                ->first(['s.*', 'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.avatar_path']);
        } elseif ($this->isManager($scope)) {
            $student = $this->scopedStudent($scope, $studentId);
        } else {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        if (!$student) {
            return $this->fail($l, 'الطالب غير موجود.', 'Student not found.', 404);
        }

        $open = $this->openCard($studentId);
        if ($open) {
            return $this->fail(
                $l,
                $open->status === 'awaiting_payment' ? 'يوجد طلب بطاقة مفتوح لهذا الطالب في انتظار السداد — يجب دفعه أو إلغاؤه أولًا.' : 'توجد بطاقة جاهزة للطباعة بالفعل لهذا الطالب.',
                $open->status === 'awaiting_payment' ? 'This student already has an open card request awaiting payment.' : 'This student already has a card ready to print.',
                409
            );
        }
        if (in_array($reason, ['initial', 'new_year'], true)) {
            $has = DB::table('student_id_cards')->where('student_id', $studentId)->where('status', 'printed')->where('study_year_label', $this->studyYearLabel())->exists();
            if ($has) {
                return $this->fail($l, 'لدى الطالب بطاقة مطبوعة لهذه السنة الدراسية بالفعل. وإذا ضاعت أو تلفت فاطلب «بدل فاقد/تالف».', 'The student already has a printed card for this study year. Use a replacement reason if it was lost or damaged.', 409);
            }
        }
        if ($reason !== 'lost' && $reason !== 'stolen' && !$byStudent && $reason === 'data_change' && !DB::table('student_id_cards')->where('student_id', $studentId)->where('status', 'printed')->exists()) {
            $reason = 'initial';
        }

        $res = $this->createCard($scope, $student, $reason, $note, $l);
        $msg = $res['needs_payment']
            ? ($this->ar($l) ? 'تم فتح مطالبة بـ ' . number_format($res['fee'], 2) . ' جنيه على الطالب. وستُطبع البطاقة بعد السداد.' : 'A charge of EGP ' . number_format($res['fee'], 2) . ' was opened. The card can be printed after payment.')
            : ($this->ar($l) ? 'الكارت جاهز للطباعة.' : 'The card is ready to print.');
        return $this->ok($this->cardById((int) $res['id'], $l), $msg);
    }

    /** إصدار جماعي لبداية السنة: studentIds محدّدين، أو all=true لكل طلاب النطاق اللي محتاجين كارت. */
    public function bulkIssue(array $scope, array $studentIds, bool $allNeeding, string $reason, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        if (!in_array($reason, ['initial', 'new_year'], true)) {
            $reason = 'new_year';
        }
        $label = $this->studyYearLabel();
        $q = $this->studentsBase($scope)->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id');
        if ($allNeeding) {
            $q->where('u.status', 'active');
        } else {
            $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds))));
            if (!$ids) {
                return $this->fail($l, 'اختار طلاب أو «كل المحتاجين».', 'Select students or choose "all that need a card".');
            }
            $q->whereIn('s.id', array_slice($ids, 0, 2000));
        }
        $students = $q->get(['s.*', 'u.full_name', 'u.name_ar', 'u.name_en', 'u.email', 'u.avatar_path']);

        $cache = [];
        $created = 0;
        $skipped = 0;
        $cardIds = [];
        foreach ($students as $s) {
            $has = DB::table('student_id_cards')->where('student_id', $s->id)
                ->where(fn ($w) => $w->whereIn('status', ['awaiting_payment', 'ready'])->orWhere(fn ($x) => $x->where('status', 'printed')->where('study_year_label', $label)))
                ->exists();
            if ($has) {
                $skipped++;
                continue;
            }
            $fk = (int) ($s->faculty_id ?: 0);
            $cache[$fk] ??= $this->settingsFor((int) $scope['universityId'], $fk ?: null);
            $r = $this->createCard($scope, $s, $reason, null, $l, $cache[$fk]);
            $cardIds[] = (int) $r['id'];
            $created++;
        }
        return $this->ok(['created' => $created, 'skipped' => $skipped, 'card_ids' => $cardIds], $this->ar($l)
            ? "تم إصدار {$created} كارت" . ($skipped ? " (تم تخطي {$skipped} طالب لديهم بطاقة لهذه السنة)" : '') . '.'
            : "Issued {$created} cards" . ($skipped ? " ({$skipped} skipped — already have a card this year)" : '') . '.');
    }

    /**
     * «طلاب محددين → كروت جاهزة للطباعة»: بيصدر كارت السنة لكل طالب نشط مالوش، وبيرجّع IDs الكروت الجاهزة (ready) —
     * وكمان اللي اتطبعت السنة دي لو include_printed — عشان الواجهة تبعتها لـ print(). مفيش طباعة هنا ولا تغيير حالة.
     * الطلاب خارج النطاق (حساب كلية) بيتتجاهلوا، والمش نشطين بيتعدّوا ومبيتصدرلهمش كروت.
     *
     * @param  int[]  $studentIds  (حد أقصى 2000 في المرة)
     */
    public function prepare(array $scope, array $studentIds, string $reason, bool $includePrinted, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds))));
        if (!$ids) {
            return $this->fail($l, 'اختار طلاب الأول.', 'Select students first.');
        }
        $ids = array_slice($ids, 0, 2000);

        $owned = $this->studentsBase($scope)->whereIn('s.id', $ids)->get(['s.id', 'u.status as account_status']);
        $activeIds = [];
        $inactive = 0;
        foreach ($owned as $o) {
            if ($o->account_status === 'active') {
                $activeIds[] = (int) $o->id;
            } else {
                $inactive++;
            }
        }
        $outOfScope = count($ids) - count($owned);

        $created = 0;
        $skipped = 0;
        if ($activeIds) {
            $issued = $this->bulkIssue($scope, $activeIds, false, $reason, $l);
            if (!$issued['success']) {
                return $issued;
            }
            $created = (int) ($issued['data']['created'] ?? 0);
            $skipped = (int) ($issued['data']['skipped'] ?? 0);
        }

        $label = $this->studyYearLabel();
        $latest = "(select max(c2.id) from student_id_cards c2 where c2.student_id = c.student_id and c2.status <> 'void')";
        $cards = $activeIds
            ? DB::table('student_id_cards as c')->whereIn('c.student_id', $activeIds)->whereRaw("c.id = {$latest}")->get(['c.id', 'c.status', 'c.study_year_label'])
            : collect();

        $ready = [];
        $reprint = [];
        $awaiting = 0;
        foreach ($cards as $c) {
            if ($c->status === 'ready') {
                $ready[] = (int) $c->id;
            } elseif ($c->status === 'awaiting_payment') {
                $awaiting++;
            } elseif ($c->status === 'printed' && $c->study_year_label === $label) {
                $reprint[] = (int) $c->id;
            }
        }
        $cardIds = $includePrinted ? array_merge($ready, $reprint) : $ready;

        return $this->ok([
            'created' => $created, 'skipped' => $skipped, 'inactive' => $inactive, 'out_of_scope' => max(0, $outOfScope),
            'awaiting_payment' => $awaiting, 'ready' => count($ready), 'printed_this_year' => count($reprint),
            'card_ids' => $cardIds, 'study_year' => $label,
        ], $this->ar($l)
            ? 'جهّزنا ' . count($cardIds) . ' كارت للطباعة' . ($awaiting ? " — {$awaiting} منتظر سداد الرسوم" : '') . '.'
            : 'Prepared ' . count($cardIds) . ' card(s) to print' . ($awaiting ? " — {$awaiting} awaiting payment" : '') . '.');
    }

    // ---------------------------------------------------------------- print

    private function cardById(int $id, string $l): ?array
    {
        $c = DB::table('student_id_cards')->where('id', $id)->first();
        return $c ? $this->presentCard($c, $l) : null;
    }

    /** payload الكارت المطلوب رسمه (واجهة الطباعة بتعتمد عليه). */
    private function printPayload(object $c, string $l): array
    {
        $s = DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id')
            ->leftJoin('departments as d', 'd.id', '=', 's.department_id')
            ->where('s.id', $c->student_id)
            ->first(['s.user_id', 's.student_number', 's.academic_year', 's.faculty as faculty_text', 'u.full_name', 'u.name_ar', 'u.name_en', 'u.avatar_path',
                'fc.name_ar as fac_ar', 'fc.name_en as fac_en', 'fc.logo_path as fac_logo', 'd.name_ar as dep_ar', 'd.name_en as dep_en']);
        $uni = DB::table('universities')->where('id', $c->university_id)->first(['official_name_ar', 'official_name_en', 'logo_path', 'website']);
        $settings = $this->settingsFor((int) $c->university_id, $c->faculty_id ? (int) $c->faculty_id : null);
        // الكارت المطبوع بيثبّت فرقة وقت الطباعة؛ اللي لسه ما اتطبعش بياخد فرقة الطالب الحالية.
        $frozen = in_array($c->status, ['printed', 'void'], true);
        $pick = $frozen ? ($c->academic_year ?? $s->academic_year) : ($s->academic_year ?? $c->academic_year);
        $year = $pick !== null ? (int) $pick : null;
        $validUntil = $c->valid_until ?: Carbon::now('UTC')->addYears((int) $settings['validity_years'])->format('Y-m-d');
        return [
            'holder' => 'student',
            'card_id' => (int) $c->id, 'serial' => $c->serial, 'qr_token' => $c->qr_token, 'reason' => $c->reason, 'status' => $c->status,
            'name_ar' => $s->name_ar ?: $s->full_name, 'name_en' => $s->name_en ?: $s->full_name,
            // photo_path = نسخة 4×6 (400×600) اللي بتتطبع على الكارت؛ avatar_path = الصورة المصغّرة (fallback).
            'student_number' => $s->student_number, 'avatar_path' => $s->avatar_path, 'photo_path' => $this->photos()->idPhotoFor((int) $s->user_id),
            'faculty_ar' => $s->fac_ar ?: $s->faculty_text, 'faculty_en' => $s->fac_en ?: $s->faculty_text,
            'department_ar' => $s->dep_ar, 'department_en' => $s->dep_en, 'faculty_logo' => $s->fac_logo,
            'university_ar' => $uni->official_name_ar ?? null, 'university_en' => $uni->official_name_en ?? null, 'university_logo' => $uni->logo_path ?? null, 'university_website' => $uni->website ?? null,
            'level' => $this->level($year, $l, $settings['levels']), 'study_year' => $c->study_year_label ?: $this->studyYearLabel(),
            'valid_until' => $validUntil, 'print_count' => (int) $c->print_count, 'settings' => $settings,
        ];
    }

    /**
     * تجهيز الطباعة. الكروت ready تتحوّل printed (وبتتلغى الكروت القديمة المطبوعة لنفس الطالب)،
     * والكروت printed اتطبعت قبل كده → إعادة طباعة (عدّاد بس). منتظر الدفع → بيترفض بالاسم.
     */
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
        $this->syncPayments((int) $scope['universityId'], $scope['role'] === 'faculty' ? (int) $scope['facultyId'] : null);

        $q = DB::table('student_id_cards')->where('university_id', $scope['universityId'])->whereIn('id', $ids);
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
            if ($c->status === 'awaiting_payment') {
                $blocked[] = ['card_id' => (int) $c->id, 'serial' => $c->serial, 'reason' => 'awaiting_payment'];
                continue;
            }
            $cardSettings = $this->settingsFor((int) $c->university_id, $c->faculty_id ? (int) $c->faculty_id : null);
            $studentYear = DB::table('students')->where('id', $c->student_id)->value('academic_year');
            $yearForCard = $c->status === 'printed' ? ($c->academic_year ?? $studentYear) : ($studentYear ?? $c->academic_year);
            if ($yearForCard === null && $cardSettings['require_academic_year']) {
                $blocked[] = ['card_id' => (int) $c->id, 'serial' => $c->serial, 'reason' => 'no_year'];
                continue;
            }
            $validUntil = $c->valid_until ?: Carbon::now('UTC')->addYears((int) $cardSettings['validity_years'])->format('Y-m-d');
            DB::transaction(function () use ($c, $scope, $now, $validUntil, $yearForCard) {
                DB::table('student_id_cards')->where('student_id', $c->student_id)->where('status', 'printed')->where('id', '<>', $c->id)
                    ->update(['status' => 'void', 'voided_at' => $now, 'void_reason' => 'حلّت محلها بطاقة جديدة', 'updated_at' => $now]);
                DB::table('student_id_cards')->where('id', $c->id)->update([
                    'status' => 'printed', 'valid_until' => $validUntil, 'academic_year' => $yearForCard, 'printed_by_user_id' => $scope['userId'] ?? null,
                    'printed_at' => $now, 'print_count' => DB::raw('print_count + 1'), 'updated_at' => $now,
                ]);
            });
            $fresh = DB::table('student_id_cards')->where('id', $c->id)->first();
            $payloads[] = $this->printPayload($fresh, $l);
            if ($c->status === 'ready') {
                $uid = DB::table('students')->where('id', $c->student_id)->value('user_id');
                $this->notify($uid ? (int) $uid : null, 'تم طباعة كارت الهوية', 'كارتك اتطبع — استلمه من إدارة الجامعة/الكلية. رقم الكارت: ' . $c->serial);
            }
        }
        if (!$payloads) {
            return $this->fail(
                $l,
                $blocked ? 'لا توجد بطاقة جاهزة للطباعة — البطاقات المحدّدة في انتظار السداد أو ملغاة أو فرقة الطالب غير محددة.' : 'الكروت المحدّدة غير موجودة.',
                $blocked ? 'No card is ready — the selected cards await payment, are void, or the student has no academic year.' : 'Selected cards not found.',
                $blocked ? 409 : 404
            );
        }
        return $this->ok(['cards' => $payloads, 'blocked' => $blocked], $this->ar($l) ? 'الكروت جاهزة للطباعة.' : 'Cards are ready to print.');
    }

    /** معاينة شكل كارت من غير ما نغيّر حالته (للمعاينة قبل الطباعة وللطالب). */
    public function preview(array $scope, int $cardId, string $l): array
    {
        $c = DB::table('student_id_cards')->where('id', $cardId)->where('university_id', $scope['universityId'])->first();
        if (!$c) {
            return $this->fail($l, 'الكارت غير موجود.', 'Card not found.', 404);
        }
        $allowed = $this->isManager($scope) && ($scope['role'] !== 'faculty' || (int) $c->faculty_id === (int) $scope['facultyId']);
        $own = ($scope['role'] ?? null) === 'student' && (int) ($scope['studentId'] ?? 0) === (int) $c->student_id;
        if (!$allowed && !$own) {
            return $this->fail($l, 'غير مسموح.', 'Not allowed.', 403);
        }
        return $this->ok($this->printPayload($c, $l));
    }

    // ---------------------------------------------------------------- void

    public function void(array $scope, int $cardId, ?string $reason, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $q = DB::table('student_id_cards')->where('id', $cardId)->where('university_id', $scope['universityId']);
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
        DB::transaction(function () use ($c, $reason) {
            DB::table('student_id_cards')->where('id', $c->id)->update([
                'status' => 'void', 'voided_at' => now(), 'void_reason' => $reason ? mb_substr($reason, 0, 300) : null, 'updated_at' => now(),
            ]);
            // لو المطالبة لسه متدفعتش خالص ومفيش عليها حركة → نشيلها عشان متفضلش معلّقة عند الطالب.
            if ($c->status === 'awaiting_payment' && $c->student_fee_id) {
                $f = DB::table('student_fees')->where('id', $c->student_fee_id)->first();
                $payments = DB::table('fee_payments')->where('student_fee_id', $c->student_fee_id)->count();
                if ($f && $f->status === 'unpaid' && $payments === 0) {
                    DB::table('fee_lines')->where('student_fee_id', $f->id)->delete();
                    DB::table('student_fees')->where('id', $f->id)->delete();
                    if ($c->fee_item_id && !DB::table('student_fees')->where('fee_item_id', $c->fee_item_id)->exists()) {
                        DB::table('fee_items')->where('id', $c->fee_item_id)->where('source', 'id_card')->delete();
                    }
                    DB::table('student_id_cards')->where('id', $c->id)->update(['student_fee_id' => null, 'fee_item_id' => null]);
                }
            }
        });
        return $this->ok(null, $this->ar($l) ? 'تم إلغاء الكارت.' : 'Card voided.');
    }

    // ---------------------------------------------------------------- history / student view / verify

    public function history(array $scope, int $studentId, string $l): array
    {
        if (!$this->isManager($scope)) {
            return $this->fail($l, 'للجامعة والكلية فقط.', 'University and faculty only.', 403);
        }
        $s = $this->scopedStudent($scope, $studentId);
        if (!$s) {
            return $this->fail($l, 'الطالب غير موجود.', 'Student not found.', 404);
        }
        $this->syncPayments((int) $scope['universityId'], null, $studentId);
        $cards = DB::table('student_id_cards')->where('student_id', $studentId)->orderByDesc('id')->get();
        $fees = DB::table('student_fees')->whereIn('id', $cards->pluck('student_fee_id')->filter()->unique())->get(['id', 'status', 'amount', 'paid_amount'])->keyBy('id');
        $settings = $this->settingsFor((int) $scope['universityId'], $s->faculty_id ? (int) $s->faculty_id : null);
        return $this->ok([
            'student' => [
                'id' => (int) $s->id, 'name' => $this->nameOf($s, $l), 'student_number' => $s->student_number, 'avatar_path' => $s->avatar_path,
                'photo_ok' => $s->avatar_path ? $this->photos()->isIdPhotoCompliant((int) $s->user_id) : null,
                'faculty' => $this->ar($l) ? ($s->fac_ar ?: $s->faculty) : ($s->fac_en ?: $s->faculty), 'level' => $this->level($s->academic_year !== null ? (int) $s->academic_year : null, $l, $this->levelsOf((int) $scope['universityId'], $s->faculty_id ? (int) $s->faculty_id : null)),
            ],
            'cards' => $cards->map(function ($c) use ($l, $fees) {
                $f = $c->student_fee_id ? $fees->get($c->student_fee_id) : null;
                return $this->presentCard($c, $l) + ['fee_status' => $f?->status, 'fee_paid' => $f ? (float) $f->paid_amount : null];
            })->values()->all(),
            'settings' => ['lost_fee' => $settings['lost_fee'], 'damaged_fee' => $settings['damaged_fee'], 'stolen_fee' => $settings['stolen_fee'], 'first_issue_fee' => $settings['first_issue_fee'], 'require_payment' => $settings['require_payment']],
            'study_year' => $this->studyYearLabel(),
        ]);
    }

    /** صفحة الطالب: حالة كارته + رسوم البدل + الطلبات السابقة. */
    public function mine(array $scope, string $l): array
    {
        if (($scope['role'] ?? null) !== 'student' || empty($scope['studentId'])) {
            return $this->fail($l, 'للطلاب فقط.', 'Students only.', 403);
        }
        $sid = (int) $scope['studentId'];
        $this->syncPayments((int) $scope['universityId'], null, $sid);
        $s = DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id')
            ->where('s.id', $sid)->first(['s.*', 'u.full_name', 'u.name_ar', 'u.name_en', 'u.avatar_path', 'fc.name_ar as fac_ar', 'fc.name_en as fac_en']);
        if (!$s) {
            return $this->fail($l, 'الطالب غير موجود.', 'Student not found.', 404);
        }
        $cards = DB::table('student_id_cards')->where('student_id', $sid)->orderByDesc('id')->limit(30)->get();
        $fees = DB::table('student_fees as f')->join('fee_items as i', 'i.id', '=', 'f.fee_item_id')
            ->whereIn('f.id', $cards->pluck('student_fee_id')->filter()->unique())->get(['f.id', 'f.status', 'f.amount', 'f.paid_amount', 'f.due_at', 'i.currency'])->keyBy('id');
        $settings = $this->settingsFor((int) $scope['universityId'], $s->faculty_id ? (int) $s->faculty_id : null);
        $current = $cards->first(fn ($c) => in_array($c->status, ['awaiting_payment', 'ready', 'printed'], true));
        return $this->ok([
            'student' => [
                'id' => $sid, 'name' => $this->nameOf($s, $l), 'student_number' => $s->student_number, 'avatar_path' => $s->avatar_path,
                'faculty' => $this->ar($l) ? ($s->fac_ar ?: $s->faculty) : ($s->fac_en ?: $s->faculty),
                'level' => $this->level($s->academic_year !== null ? (int) $s->academic_year : null, $l, $this->levelsOf((int) $scope['universityId'], $s->faculty_id ? (int) $s->faculty_id : null)),
            ],
            'current' => $current ? $this->presentCard($current, $l) + $this->feeInfo($fees->get($current->student_fee_id)) : null,
            'history' => $cards->map(fn ($c) => $this->presentCard($c, $l) + $this->feeInfo($fees->get($c->student_fee_id)))->values()->all(),
            'fees' => ['lost' => $settings['lost_fee'], 'damaged' => $settings['damaged_fee'], 'stolen' => $settings['stolen_fee'], 'require_payment' => $settings['require_payment']],
            'has_photo' => !empty($s->avatar_path),
            'photo_ok' => $s->avatar_path ? $this->photos()->isIdPhotoCompliant((int) $s->user_id) : null,
            'can_request' => !$this->openCard($sid),
            'study_year' => $this->studyYearLabel(),
        ]);
    }

    private function feeInfo(?object $f): array
    {
        if (!$f) {
            return ['fee_status' => null, 'fee_balance' => null, 'fee_due_at' => null];
        }
        $bal = max(0, $this->cents($f->amount) - $this->cents($f->paid_amount));
        return ['fee_status' => $f->status, 'fee_balance' => round($bal / 100, 2), 'fee_due_at' => $f->due_at ? Carbon::parse($f->due_at, 'UTC')->toIso8601String() : null];
    }

    /**
     * تحقق يدوي بأي من: كود/لينك الـ QR، رقم الكارت (IDC-2026-000004 للطلاب · IDF-2026-000004 لهيئة التدريس والعاملين)،
     * الرقم الجامعي / رقم عضو هيئة التدريس، أو الاسم (٣ كلمات على الأقل).
     * الكارت/الـ QR بيرجّع كارت واحد؛ الرقم والاسم بيرجّعوا قايمة (أقصى ٥) بحالة كارت كل شخص (طالب أو عضو/موظف).
     */
    public function verifyManual(string $code, string $l): array
    {
        $code = trim(preg_replace('/\s+/u', ' ', $code));
        if ($code === '') {
            return $this->fail($l, 'اكتب الاسم الثلاثي أو الرقم الجامعي أو رقم الكارت.', 'Enter the full name, university ID or card number.', 422);
        }
        if (preg_match('~([0-9a-f]{32})~i', $code, $m)) {
            return $this->verify(strtolower($m[1]), $l);
        }
        if (preg_match('/^I?DC[\s\-_]*(\d{4})[\s\-_]*(\d{6})$/i', $code, $m) || preg_match('/^(\d{4})[\-_](\d{6})$/', $code, $m)) {
            $serial = sprintf('IDC-%s-%s', $m[1], $m[2]);
            $token = DB::table('student_id_cards')->where('serial', $serial)->value('qr_token');
            return $token ? $this->verify($token, $l) : $this->fail($l, 'الكارت غير موجود.', 'Card not found.', 404);
        }
        if (preg_match('/^IDF[\s\-_]*(\d{4})[\s\-_]*(\d{6})$/i', $code, $m)) {
            $serial = sprintf('IDF-%s-%s', $m[1], $m[2]);
            $token = DB::table('staff_id_cards')->where('serial', $serial)->value('qr_token');
            return $token ? $this->verify($token, $l) : $this->fail($l, 'الكارت غير موجود.', 'Card not found.', 404);
        }
        // رقم جامعي (أرقام) أو رقم عضو هيئة تدريس (مثل T260001).
        if (preg_match('/^\d{4,20}$/', $code) || preg_match('/^[A-Za-z]{1,4}[\-_]?\d{3,20}$/', $code)) {
            return $this->lookupPeople('number', $code, $l);
        }
        // اسم: نشيل التشكيل والتطويل ونطلب ٣ كلمات على الأقل عشان محدش يستخدمها لتصفّح أسماء الناس.
        $name = trim(preg_replace('/[\x{064B}-\x{065F}\x{0640}]/u', '', $code));
        if (count(array_filter(explode(' ', $name))) < 3 || mb_strlen($name) > 120) {
            return $this->fail($l, 'اكتب الاسم الثلاثي كامل، أو الرقم الجامعي، أو رقم الكارت (IDC-2026-000004).', 'Enter the full three-part name, the university ID, or the card number (IDC-2026-000004).', 422);
        }
        return $this->lookupPeople('name', $name, $l);
    }

    private function maskNumber(?string $n): ?string
    {
        return $n ? (mb_strlen($n) > 4 ? str_repeat('•', mb_strlen($n) - 3) . mb_substr($n, -3) : $n) : null;
    }

    /** طلاب + هيئة تدريس/عاملين مطابقين (أقصى ٥ بالمجموع). الصورة بتظهر بس لو فيه كارت مطبوع (ساري/منتهي/ملغي). */
    private function lookupPeople(string $by, string $q, string $l): array
    {
        $b = DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id')
            ->leftJoin('universities as un', 'un.id', '=', 's.university_id');
        if ($by === 'number') {
            $b->where('s.student_number', $q);
        } else {
            $like = addcslashes($q, '%_\\') . '%';
            $b->where(fn ($w) => $w->where('u.full_name', 'like', $like)->orWhere('u.name_ar', 'like', $like)->orWhere('u.name_en', 'like', $like));
        }
        $rows = $b->orderBy('u.full_name')->limit(6)->get(['s.id', 's.user_id', 's.student_number', 'u.full_name', 'u.name_ar', 'u.name_en',
            'fc.name_ar as fac_ar', 'fc.name_en as fac_en', 'un.official_name_ar as uni_ar', 'un.official_name_en as uni_en']);
        $today = gmdate('Y-m-d');
        $out = [];
        foreach ($rows->take(5) as $r) {
            $c = DB::table('student_id_cards')->where('student_id', $r->id)->whereIn('status', ['printed', 'void'])
                ->orderByRaw("status = 'printed' desc")->orderByDesc('id')->first(['serial', 'status', 'valid_until']);
            $state = !$c ? 'none' : ($c->status === 'void' ? 'void' : (($c->valid_until && $c->valid_until < $today) ? 'expired' : 'valid'));
            $out[] = [
                'holder' => 'student', 'state' => $state, 'serial' => $c->serial ?? null, 'valid_until' => $c->valid_until ?? null,
                'name' => $this->nameOf((object) ['full_name' => $r->full_name, 'name_ar' => $r->name_ar, 'name_en' => $r->name_en], $l),
                'student_number' => $this->maskNumber($r->student_number),
                'photo' => $state === 'none' ? null : $this->photos()->idPhotoFor((int) $r->user_id),
                'faculty' => $this->ar($l) ? ($r->fac_ar ?: $r->fac_en) : ($r->fac_en ?: $r->fac_ar),
                'university' => $this->ar($l) ? ($r->uni_ar ?: $r->uni_en) : ($r->uni_en ?: $r->uni_ar),
            ];
        }
        $more = $rows->count() > 5;
        try {
            $staff = $this->staffCards()->lookup($by, $q, $l);
        } catch (\Throwable $e) {
            $staff = []; // جدول كروت الهيئة لسه متعملش (migration ماتنفذتش) — مايبوّظش التحقق للطلاب.
        }
        foreach ($staff as $row) {
            if (count($out) >= 5) {
                $more = true;
                break;
            }
            $out[] = $row;
        }
        if (!$out) {
            return $this->fail($l, 'لا توجد نتيجة مطابقة. راجع الاسم أو الرقم.', 'No matching person. Check the name or ID number.', 404);
        }
        return $this->ok(['mode' => 'list', 'results' => $out, 'more' => $more]);
    }

    /** تحقق عام من الـ QR: اسم + كلية + صلاحية + صورة 4×6 (من غير إيميل). بيدوّر في كروت الطلاب وبعدين كروت هيئة التدريس/العاملين. */
    public function verify(string $token, string $l): array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return $this->fail($l, 'الكارت غير موجود.', 'Card not found.', 404);
        }
        $c = DB::table('student_id_cards')->where('qr_token', $token)->first();
        if (!$c) {
            try {
                return $this->staffCards()->verify($token, $l);
            } catch (\Throwable $e) {
                return $this->fail($l, 'الكارت غير موجود أو لم يُطبع بعد.', 'Card not found or not printed yet.', 404);
            }
        }
        if ($c->status === 'awaiting_payment' || $c->status === 'ready') {
            return $this->fail($l, 'الكارت غير موجود أو لم يُطبع بعد.', 'Card not found or not printed yet.', 404);
        }
        $s = DB::table('students as s')->join('users as u', 'u.id', '=', 's.user_id')->leftJoin('faculties as fc', 'fc.id', '=', 's.faculty_id')
            ->where('s.id', $c->student_id)->first(['s.user_id', 's.student_number', 'u.full_name', 'u.name_ar', 'u.name_en', 'fc.name_ar as fac_ar', 'fc.name_en as fac_en']);
        $uni = DB::table('universities')->where('id', $c->university_id)->first(['official_name_ar', 'official_name_en']);
        $expired = $c->valid_until && $c->valid_until < gmdate('Y-m-d');
        $state = $c->status === 'void' ? 'void' : ($expired ? 'expired' : 'valid');
        return $this->ok([
            'holder' => 'student',
            'state' => $state, 'serial' => $c->serial, 'valid_until' => $c->valid_until,
            'name' => $this->nameOf((object) ['full_name' => $s->full_name, 'name_ar' => $s->name_ar, 'name_en' => $s->name_en], $l),
            'student_number' => $this->maskNumber($s->student_number), 'faculty' => $this->ar($l) ? ($s->fac_ar ?: $s->fac_en) : ($s->fac_en ?: $s->fac_ar),
            'photo' => $this->photos()->idPhotoFor((int) $s->user_id),
            'university' => $this->ar($l) ? ($uni->official_name_ar ?? null) : ($uni->official_name_en ?? null),
        ]);
    }
}
