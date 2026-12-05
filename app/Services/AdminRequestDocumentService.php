<?php

namespace App\Services;

use App\Services\Export\PdfWriter;
use App\Support\SafePath;
use Illuminate\Support\Facades\DB;

/**
 * المستندات الرسمية للطلبات الإدارية.
 *
 *  buildSnapshot() : لقطة ثابتة لبيانات المستند لحظة الإصدار (الطالب / الجامعة / الكلية / المُصدِر / كشف الدرجات...) بتتخزّن في
 *                    admin_requests.doc_snapshot، فالمستند الصادر عمره ما يتغيّر حتى لو بيانات الطالب اتعدّلت بعدها.
 *  pdf()           : بيجمّع الصور (لوجو / ختم / توقيعات / صورة الطالب 4×6) ويبعتها لـ render().
 *  render()        : بيرسم PDF رسمي بـ mPDF — إطار مزدوج متكرر في كل صفحة + ترويسة ثنائية اللغة بلوجو الجامعة + علامة مائية +
 *                    صورة الطالب + بيانات + نص رسمي + ختم (لو الجامعة مرفعتش ختم بيترسم ختم افتراضي) + توقيعات + QR للتحقق +
 *                    سطر حماية مصغّر + حالة (مُبطل / منتهي) + «نسخة i من N» + ترقيم صفحات. عربي / إنجليزي / الاتنين.
 *                    render() مفيهاش أي استعلام DB عشان تتجرّب لوحدها.
 *                    لو mPDF مش متاح بنرجع لـ PdfWriter العادي عشان التحميل ميتعطّلش.
 */
class AdminRequestDocumentService
{
    private const NAVY = '#16224f';
    private const GOLD = '#a8832a';

    private const YEARS_AR = [1 => 'الأولى', 2 => 'الثانية', 3 => 'الثالثة', 4 => 'الرابعة', 5 => 'الخامسة', 6 => 'السادسة', 7 => 'السابعة'];

    /** key => [ar, en] */
    private const L = [
        'name' => ['الاسم', 'Name'], 'number' => ['الرقم الجامعي', 'Student No.'], 'nid' => ['الرقم القومي', 'National ID'],
        'faculty' => ['الكلية', 'Faculty'], 'department' => ['القسم', 'Department'], 'program' => ['البرنامج', 'Program'],
        'year' => ['الفرقة', 'Year'], 'semester' => ['الفصل الدراسي', 'Semester'], 'ay' => ['العام الدراسي', 'Academic year'],
        'start' => ['بداية الدراسة', 'Study start'], 'grad' => ['التخرج المتوقع', 'Expected graduation'], 'status' => ['الحالة', 'Status'],
        'dob' => ['تاريخ الميلاد', 'Date of birth'], 'pob' => ['محل الميلاد', 'Place of birth'], 'nat' => ['الجنسية', 'Nationality'],
        'gpa' => ['المعدل التراكمي', 'Cumulative GPA'], 'hours' => ['الساعات المنجزة', 'Earned hours'], 'purpose' => ['مقدّم إلى', 'Issued to'],
        'copies' => ['عدد النسخ', 'Copies'], 'enrolled' => ['مقيّد حاليًا', 'Currently enrolled'], 'gender' => ['النوع', 'Gender'],
        'father' => ['اسم الأب', "Father's name"], 'religion' => ['الديانة', 'Religion'], 'address' => ['محل الإقامة', 'Residence'],
        'military' => ['الموقف من التجنيد', 'Military status'], 'duration' => ['مدة الدراسة بالبرنامج', 'Program duration'],
    ];

    private const MILITARY = ['completed' => ['أدّى الخدمة العسكرية', 'Completed'], 'exempted' => ['معفى', 'Exempted'], 'postponed' => ['مؤجل', 'Postponed'], 'not_required' => ['غير مطلوب', 'Not required']];
    private const GROUPS = ['p' => ['البيانات الشخصية', 'Personal data'], 'a' => ['البيانات الأكاديمية', 'Academic data']];

    /** سبب فشل آخر محاولة رسم (للتشخيص) — بيتملي لما render() ترجّع false. */
    public ?string $lastRenderError = null;

    private function esc($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function d(?string $s): string
    {
        return $s ? date('Y-m-d', strtotime($s)) : '—';
    }

    private function academicYear(?string $date = null): string
    {
        $ts = $date ? strtotime($date) : time();
        $y = (int) date('Y', $ts);
        $start = (int) date('n', $ts) >= 9 ? $y : $y - 1;
        return $start . '/' . ($start + 1);
    }

    // ================================================================ snapshot

    /**
     * @param array{name_ar:?string,name_en:?string,role:?string} $issuer
     */
    public function buildSnapshot(object $r, array $issuer, GradingService $grading): array
    {
        $st = DB::table('students as s')
            ->leftJoin('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('student_personal_data as p', 'p.student_id', '=', 's.id')
            ->leftJoin('faculties as f', 'f.id', '=', 's.faculty_id')
            ->leftJoin('departments as d', 'd.id', '=', 's.department_id')
            ->leftJoin('programs as pr', 'pr.id', '=', 's.program_id')
            ->where('s.id', $r->student_id)
            ->first(['s.faculty_id', 'p.religion', 'p.father_name', 'p.address', 'p.city', 'p.residence_governorate', 'p.governorate', 'p.military_status',
                'pr.name_ar as prog_ar', 'pr.name_en as prog_en', 'pr.duration_years as prog_years', 's.user_id', 's.student_number', 's.academic_year', 's.current_semester', 's.study_start_date', 's.expected_graduation_date', 's.gpa',
                'u.full_name', 'u.name_ar', 'u.name_en', 'p.national_id', 'p.gender', 'p.birth_date', 'p.birth_place', 'p.nationality',
                'f.name_ar as fac_ar', 'f.name_en as fac_en', 'd.name_ar as dep_ar', 'd.name_en as dep_en']);
        $uni = DB::table('universities')->where('id', $r->university_id)->first();

        $snap = [
            'version' => 2,
            'issued_on' => date('Y-m-d'),
            'academic_year' => $this->academicYear(),
            'student' => [
                'user_id' => isset($st->user_id) ? (int) $st->user_id : null, 'faculty_id' => ($st->faculty_id ?? null) ? (int) $st->faculty_id : null,
                'religion' => $st->religion ?? null, 'father_name' => $st->father_name ?? null, 'military_status' => $st->military_status ?? null,
                'address' => implode('، ', array_filter([$st->address ?? null, $st->city ?? null, $st->residence_governorate ?? null])) ?: null,
                'program_years' => ($st->prog_years ?? null) !== null ? (float) $st->prog_years : null,
                'name_ar' => ($st->name_ar ?? null) ?: ($st->full_name ?? null), 'name_en' => ($st->name_en ?? null) ?: ($st->full_name ?? null), 'full_name' => $st->full_name ?? null,
                'number' => $st->student_number ?? null, 'national_id' => $st->national_id ?? null, 'gender' => $st->gender ?? null,
                'birth_date' => $st->birth_date ?? null, 'birth_place' => $st->birth_place ?? null, 'nationality' => $st->nationality ?? null,
                'faculty_ar' => $st->fac_ar ?? null, 'faculty_en' => $st->fac_en ?? null, 'department_ar' => $st->dep_ar ?? null, 'department_en' => $st->dep_en ?? null,
                'program_ar' => $st->prog_ar ?? null, 'program_en' => $st->prog_en ?? null,
                'year' => ($st->academic_year ?? null) ? (int) $st->academic_year : null, 'semester' => $st->current_semester ?? null,
                'study_start' => $st->study_start_date ?? null, 'expected_graduation' => $st->expected_graduation_date ?? null,
            ],
            'university' => [
                'name_ar' => $uni->official_name_ar ?? null, 'name_en' => $uni->official_name_en ?? null, 'city' => $uni->city ?? null, 'country' => $uni->country ?? null,
                'website' => $uni->website ?? null, 'dean_name_ar' => $uni->dean_name_ar ?? null, 'dean_name_en' => $uni->dean_name_en ?? null,
                'dean_title_ar' => $uni->dean_title_ar ?? null, 'dean_title_en' => $uni->dean_title_en ?? null,
            ],
            'issuer' => $issuer,
            'request' => ['ref_no' => $r->ref_no, 'type' => $r->type, 'purpose' => $r->purpose, 'copies' => (int) $r->copies, 'created_at' => (string) $r->created_at,
                'wet_stamp' => $this->wetStampFor((int) $r->university_id, (string) $r->type)],
            'extra' => [],
        ];

        if ($r->type === 'transcript') {
            $snap['extra']['transcript'] = ['ar' => $grading->transcriptData((int) $r->student_id, 'ar'), 'en' => $grading->transcriptData((int) $r->student_id, 'en')];
            $snap['student']['gpa'] = $snap['extra']['transcript']['ar']['cumulative']['gpa'] ?? null;
            $snap['student']['earned_hours'] = $snap['extra']['transcript']['ar']['cumulative']['earned_hours'] ?? null;
        }
        if ($r->type === 'clearance') {
            $snap['extra']['outstanding'] = $this->outstanding((int) $r->student_id);
        }
        return $snap;
    }

    /** النوع ده محتاج ختم فعلي؟ (إعداد الجامعة، وإلا الافتراضي بتاع النوع). */
    public function wetStampFor(int $universityId, string $type): bool
    {
        $default = (bool) (AdminRequestService::DEFAULTS[$type]['wet_stamp'] ?? false);
        try {
            if (!\Illuminate\Support\Facades\Schema::hasColumn('admin_request_types', 'wet_stamp')) {
                return $default;
            }
            $v = DB::table('admin_request_types')->where('university_id', $universityId)->where('type_key', $type)->value('wet_stamp');
            return $v === null ? $default : (bool) $v;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /** عدد المستحقات غير المسدّدة (من غير رسوم الطلبات الإدارية نفسها). */
    public function outstanding(int $studentId): int
    {
        return (int) DB::table('student_fees')->where('student_id', $studentId)->whereIn('status', ['unpaid', 'partial'])
            ->whereNotIn('fee_item_id', DB::table('fee_items')->where('source', 'admin_req')->select('id'))->count();
    }

    // ================================================================ images

    /**
     * صورة الطالب: بتجرّب صورة الكارت 4×6 ← صورة الحساب (avatar_path) ← الأصل المحمي.
     * أول واحدة موجودة فعلًا على الديسك (أو متسترجعة من S3) هي اللي بتتحط.
     *
     * @return array{0:?array,1:string} [الصورة، سبب الغياب (للتشخيص)]
     */
    private function studentPhoto(int $uid): array
    {
        if (!$uid) {
            return [null, 'no user'];
        }
        $cands = [];
        try {
            $cands['card'] = app(ProfilePhotoService::class)->idPhotoFor($uid);
        } catch (\Throwable $e) {
            $cands['card'] = null;
            @error_log('[AdminRequestDoc] idPhotoFor failed: ' . $e->getMessage());
        }
        try {
            $cands['avatar'] = DB::table('users')->where('id', $uid)->value('avatar_path');
            if (\Illuminate\Support\Facades\Schema::hasTable('user_profile_photos')) {
                $cands['original'] = DB::table('user_profile_photos')->where('user_id', $uid)->value('original_path');
            }
        } catch (\Throwable $e) {
        }
        $why = [];
        foreach ($cands as $k => $rel) {
            $rel = trim((string) $rel);
            if ($rel === '') {
                $why[] = $k . ':empty';
                continue;
            }
            if (preg_match('~^https?://~i', $rel)) {
                $why[] = $k . ':external-url';
                continue;
            }
            $img = $this->image($rel);
            if ($img) {
                return [$img, ''];
            }
            $why[] = $k . ':' . (is_file(FileUploadService::absolutePath((string) (SafePath::clean($rel) ?? ''))) ? 'unreadable' : 'missing');
        }
        $msg = implode(' ', $why);
        @error_log('[AdminRequestDoc] student photo not found for user ' . $uid . ': ' . $msg);
        return [null, $msg];
    }

    /**
     * صورة كـ data-URI. المسار بيتحل بـ FileUploadService::absolutePath (الملفات الخاصة زي صور الطلبة + الاسترجاع من S3 لو الديسك اتمسح).
     * webp / gif بيتحوّلوا PNG والصور الكبيرة بتتصغّر (GD) عشان mPDF.
     *
     * @return array{data:string,file:?string}|null
     */
    private function image(?string $path): ?array
    {
        $rel = $path ? SafePath::clean((string) $path) : null;
        if (!$rel) {
            return null;
        }
        $full = FileUploadService::absolutePath($rel);
        $ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
        if (!is_file($full) || filesize($full) > 8 * 1024 * 1024 || !in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            return null;
        }
        $bin = (string) file_get_contents($full);
        $mime = 'image/' . ($ext === 'jpg' ? 'jpeg' : $ext);
        $file = $full;
        $needsGd = in_array($ext, ['webp', 'gif'], true) || strlen($bin) > 1536 * 1024;
        if ($needsGd && function_exists('imagecreatefromstring')) {
            $im = @imagecreatefromstring($bin);
            if ($im) {
                $w = imagesx($im);
                $h = imagesy($im);
                $k = min(1, 1200 / max($w, $h));
                if ($k < 1) {
                    $re = imagescale($im, max(1, (int) round($w * $k)), max(1, (int) round($h * $k)));
                    if ($re) {
                        $im = $re;
                    }
                }
                imagealphablending($im, false);
                imagesavealpha($im, true);
                ob_start();
                imagepng($im);
                $out = (string) ob_get_clean();
                if ($out !== '') {
                    $bin = $out;
                    $mime = 'image/png';
                    $file = null;   // مفيش ملف أصلي مطابق للنسخة المحوّلة
                }
            }
        }
        return ['data' => 'data:' . $mime . ';base64,' . base64_encode($bin), 'file' => $file];
    }

    // ================================================================ text pieces

    private function pick(array $a, string $key, string $lang): ?string
    {
        $v = $a[$key . '_' . $lang] ?? null;
        return $v !== null && $v !== '' ? (string) $v : ($a[$key . '_' . ($lang === 'ar' ? 'en' : 'ar')] ?? null);
    }

    private function yearLabel(?int $y, string $lang): string
    {
        if (!$y) {
            return '—';
        }
        return $lang === 'ar' ? 'الفرقة ' . (self::YEARS_AR[$y] ?? $y) : 'Year ' . $y;
    }

    /** نص الشهادة بلغة واحدة. */
    private function paragraph(string $type, string $lang, array $snap): string
    {
        $s = $snap['student'];
        $u = $snap['university'];
        $ar = $lang === 'ar';
        $f = ($s['gender'] ?? null) === 'female';
        $name = (string) ($this->pick($s, 'name', $lang) ?: ($s['full_name'] ?? ''));
        $uni = (string) ($this->pick($u, 'name', $lang) ?? '');
        $fac = (string) ($this->pick($s, 'faculty', $lang) ?? '');
        $dep = (string) ($this->pick($s, 'department', $lang) ?? '');
        $year = $this->yearLabel($s['year'] ?? null, $lang);
        $ay = $snap['academic_year'];
        $purpose = $snap['request']['purpose'] ?? null;
        $num = (string) ($s['number'] ?? '');
        $nid = $s['national_id'] ?? null;
        $on = $this->d($snap['issued_on'] ?? null);

        if ($ar) {
            $stu = $f ? 'الطالبة' : 'الطالب';
            $enr = $f ? 'مقيّدة' : 'مقيّد';
            $still = $f ? 'ولا تزال مقيّدة' : 'ولا يزال مقيّدًا';
            $who = "{$stu}/ {$name}، الرقم الجامعي {$num}" . ($nid ? "، الرقم القومي {$nid}" : '');
            $where = "{$enr} بـ{$year}" . ($dep ? " — قسم {$dep}" : '') . " للعام الدراسي {$ay}";
            $head = "تشهد {$uni}" . ($fac ? " — {$fac}" : '') . " بأن {$who}، ";
            return match ($type) {
                'statement' => "إلى: " . ($purpose ?: '—') . "\nتحية طيبة وبعد،،\n" . $head . "{$where}، {$still} بالجامعة حتى تاريخه. وقد أُعطيت " . ($f ? 'لها' : 'له') . " هذه الإفادة بناءً على طلب" . ($f ? 'ها' : 'ه') . " لتقديمها إلى الجهة المذكورة أعلاه، دون أدنى مسؤولية على الجامعة.\nوتفضلوا بقبول فائق الاحترام،،",
                'military_deferment' => $head . "{$where}، " . (!empty($s['study_start']) ? ($f ? 'وقد بدأت' : 'وقد بدأ') . ' الدراسة بتاريخ ' . $this->d($s['study_start']) . '، ' : '')
                    . (!empty($s['expected_graduation']) ? 'ومن المتوقع التخرج في ' . $this->d($s['expected_graduation']) . '، ' : '')
                    . "{$still} بالجامعة حتى تاريخه. وقد أُعطيت " . ($f ? 'لها' : 'له') . ' هذه الإفادة لتقديمها إلى ' . ($purpose ?: 'مكتب التجنيد') . '.',
                'good_conduct' => $head . "{$where}، " . ($f ? 'وقد كانت' : 'وقد كان') . ' حسن السير والسلوك طوال فترة ' . ($f ? 'دراستها' : 'دراسته') . ' بالجامعة وفق ما هو مثبت بسجلات الكلية حتى تاريخ إصدار هذه الشهادة' . ($purpose ? "، وذلك لتقديمها إلى: {$purpose}" : '') . '.',
                'clearance' => $head . "{$where}، لا توجد عليه أي مستحقات مالية للجامعة حتى تاريخ {$on} وفق سجلات المصاريف وقت الإصدار" . ($purpose ? "، وذلك لتقديمها إلى: {$purpose}" : '') . '.',
                'transcript' => "بيان بالدرجات المعتمدة لـ{$stu}/ {$name}، الرقم الجامعي {$num}" . ($fac ? "، {$fac}" : '') . "، وفق السجلات الأكاديمية حتى تاريخ {$on}.",
                default => $head . "{$where}، {$still} بالجامعة حتى تاريخ إصدار هذه الشهادة. وقد أُعطيت " . ($f ? 'لها' : 'له') . ' هذه الشهادة بناءً على طلب' . ($f ? 'ها' : 'ه') . ($purpose ? " لتقديمها إلى: {$purpose}" : '') . "، دون أدنى مسؤولية على الجامعة.",
            };
        }

        $who = "{$name} (Student No. {$num}" . ($nid ? ", National ID {$nid}" : '') . ')';
        $where = "is enrolled in {$year}" . ($dep ? ", {$dep} department" : '') . ", for the academic year {$ay}";
        $head = "This is to certify that {$who}, a student at " . ($fac ? "{$fac}, " : '') . "{$uni}, ";
        return match ($type) {
            'statement' => 'To: ' . ($purpose ?: '—') . "\nDear Sir/Madam,\n" . $head . "{$where}, and remains enrolled as of today. This letter is issued upon the student's request to be presented to the party named above, without any liability on the university.\nYours faithfully,",
            'military_deferment' => $head . "{$where}, " . (!empty($s['study_start']) ? 'having started on ' . $this->d($s['study_start']) . ', ' : '')
                . (!empty($s['expected_graduation']) ? 'with expected graduation on ' . $this->d($s['expected_graduation']) . ', ' : '')
                . 'and remains enrolled as of today. This letter is issued to be presented to ' . ($purpose ?: 'the military recruitment office') . '.',
            'good_conduct' => $head . "{$where}, and has shown good conduct throughout the period of study, as recorded in the faculty's records up to the date of issue" . ($purpose ? ", to be presented to: {$purpose}" : '') . '.',
            'clearance' => $head . "{$where}, and has no outstanding financial obligations to the university as of {$on}, according to the fee records at the time of issue" . ($purpose ? ", to be presented to: {$purpose}" : '') . '.',
            'transcript' => "Statement of published results for {$name} (Student No. {$num})" . ($fac ? ", {$fac}" : '') . ", per academic records as of {$on}.",
            default => $head . "{$where}, and remains enrolled as of the date of issue. This certificate is issued upon the student's request" . ($purpose ? " to be presented to: {$purpose}" : '') . ', without any liability on the university.',
        };
    }

    private function lbl(string $key, string $lang): string
    {
        return self::L[$key][$lang === 'ar' ? 0 : 1];
    }

    private function gender(?string $g, string $lang): ?string
    {
        if (!$g) {
            return null;
        }
        return $g === 'female' ? ($lang === 'ar' ? 'أنثى' : 'Female') : ($lang === 'ar' ? 'ذكر' : 'Male');
    }

    /** صفوف جدول البيانات: [labelKey, ar value, en value, group p|a]. */
    private function dataRows(string $type, array $snap): array
    {
        $s = $snap['student'];
        $mk = fn (string $g, string $k, $ar, $en = null) => ($ar === null || $ar === '') && ($en === null || $en === '') ? null : [$k, (string) ($ar ?? $en), (string) ($en ?? $ar), $g];
        $dt = fn ($v) => !empty($v) ? $this->d((string) $v) : null;
        $full = in_array($type, ['enrollment_certificate', 'military_deferment', 'good_conduct'], true);
        $name = $s['name_ar'] ?? $s['full_name'] ?? null;
        $nameEn = $s['name_en'] ?? $s['full_name'] ?? null;

        $rows = [$mk('p', 'name', $name ?: $nameEn, $nameEn ?: $name)];
        if ($type !== 'transcript') {
            $rows[] = $mk('p', 'nid', $s['national_id'] ?? null);
        }
        if ($full) {
            $rows[] = $mk('p', 'gender', $this->gender($s['gender'] ?? null, 'ar'), $this->gender($s['gender'] ?? null, 'en'));
            $rows[] = $mk('p', 'dob', $dt($s['birth_date'] ?? null));
            $rows[] = $mk('p', 'pob', $s['birth_place'] ?? null);
            $rows[] = $mk('p', 'nat', $s['nationality'] ?? null);
            $rows[] = $mk('p', 'religion', $s['religion'] ?? null);
            $rows[] = $mk('p', 'father', $s['father_name'] ?? null);
            $rows[] = $mk('p', 'address', $s['address'] ?? null);
            if ($type === 'military_deferment' && !empty($s['military_status'])) {
                $m = self::MILITARY[$s['military_status']] ?? null;
                $rows[] = $mk('p', 'military', $m[0] ?? $s['military_status'], $m[1] ?? $s['military_status']);
            }
        }

        $rows[] = $mk('a', 'number', $s['number'] ?? null);
        $rows[] = $mk('a', 'faculty', $s['faculty_ar'] ?? null, $s['faculty_en'] ?? null);
        $rows[] = $mk('a', 'department', $s['department_ar'] ?? null, $s['department_en'] ?? null);
        $rows[] = $mk('a', 'program', $s['program_ar'] ?? null, $s['program_en'] ?? null);
        $rows[] = $mk('a', 'year', $this->yearLabel($s['year'] ?? null, 'ar'), $this->yearLabel($s['year'] ?? null, 'en'));
        if (in_array($type, ['enrollment_certificate', 'statement', 'military_deferment'], true) && !empty($s['semester'])) {
            $rows[] = $mk('a', 'semester', (string) $s['semester']);
        }
        $rows[] = $mk('a', 'ay', $snap['academic_year'] ?? null);
        if (in_array($type, ['military_deferment', 'enrollment_certificate', 'statement'], true)) {
            $rows[] = $mk('a', 'start', $dt($s['study_start'] ?? null));
        }
        if (in_array($type, ['military_deferment', 'enrollment_certificate'], true)) {
            $rows[] = $mk('a', 'grad', $dt($s['expected_graduation'] ?? null));
            if (!empty($s['program_years'])) {
                $y = rtrim(rtrim(number_format((float) $s['program_years'], 1), '0'), '.');
                $rows[] = $mk('a', 'duration', $y . ' سنوات', $y . ' years');
            }
        }
        if ($type === 'transcript') {
            $rows[] = $mk('a', 'gpa', isset($s['gpa']) && $s['gpa'] !== null ? (string) $s['gpa'] : null);
            $rows[] = $mk('a', 'hours', isset($s['earned_hours']) ? (string) $s['earned_hours'] : null);
        } else {
            $rows[] = $mk('a', 'status', self::L['enrolled'][0], self::L['enrolled'][1]);
        }
        if (!empty($snap['request']['purpose']) && $type !== 'statement') {
            $rows[] = $mk('a', 'purpose', $snap['request']['purpose']);
        }
        return array_values(array_filter($rows));
    }

    private function dataTable(string $type, array $snap, string $lang): string
    {
        $rows = $this->dataRows($type, $snap);
        $both = $lang === 'both';
        $dir = $lang === 'en' ? 'ltr' : 'rtl';
        $o = '<table class="kv" width="100%" cellspacing="0" cellpadding="0">';
        $i = 0;
        $group = null;
        foreach ($rows as [$k, $ar, $en, $g]) {
            if ($g !== $group) {
                $group = $g;
                $i = 0;
                $o .= '<tr><td class="gh" colspan="' . ($both ? 3 : 2) . '" dir="' . $dir . '">' . $this->esc($both ? self::GROUPS[$g][0] . ' · ' . self::GROUPS[$g][1] : self::GROUPS[$g][$lang === 'en' ? 1 : 0]) . '</td></tr>';
            }
            $z = ($i++ % 2) ? ' class="z"' : '';
            if ($both) {
                $o .= "<tr{$z}><td class=\"kl\" dir=\"rtl\" width=\"24%\">" . $this->esc($this->lbl($k, 'ar')) . '</td><td class="kv2" width="52%" align="center">'
                    . '<span dir="rtl">' . $this->esc($ar) . '</span>' . ($ar !== $en ? '<br><span dir="ltr" class="sub">' . $this->esc($en) . '</span>' : '')
                    . '</td><td class="kl" dir="ltr" width="24%" align="left">' . $this->esc($this->lbl($k, 'en')) . '</td></tr>';
            } else {
                $val = $lang === 'ar' ? $ar : $en;
                $o .= "<tr{$z}><td class=\"kl\" dir=\"{$dir}\" width=\"34%\">" . $this->esc($this->lbl($k, $lang)) . "</td><td class=\"kv2\" dir=\"{$dir}\">" . $this->esc($val) . '</td></tr>';
            }
        }
        return $o . '</table>';
    }

    private function transcriptTables(array $snap, string $lang): string
    {
        $t = $snap['extra']['transcript'][$lang === 'en' ? 'en' : 'ar'] ?? null;
        if (!$t) {
            return '';
        }
        $ar = $lang === 'ar';
        $dir = $ar ? 'rtl' : 'ltr';
        $o = '';
        foreach ($t['terms'] ?? [] as $term) {
            $label = (!empty($term['academic_year']) ? ($ar ? 'السنة ' : 'Year ') . $term['academic_year'] : '') . (!empty($term['semester']) ? ($ar ? ' — الفصل ' : ' — Semester ') . $term['semester'] : '');
            $o .= '<div class="th" dir="' . $dir . '">' . $this->esc(trim($label) ?: ($ar ? 'أخرى' : 'Other')) . '</div>';
            $o .= '<table class="tr" width="100%" cellspacing="0" cellpadding="0" dir="' . $dir . '"><tr>'
                . '<th width="14%">' . ($ar ? 'الكود' : 'Code') . '</th><th>' . ($ar ? 'المادة' : 'Course') . '</th><th width="10%">' . ($ar ? 'الساعات' : 'Hrs') . '</th>'
                . '<th width="11%">%</th><th width="11%">' . ($ar ? 'التقدير' : 'Grade') . '</th><th width="11%">' . ($ar ? 'النقاط' : 'Pts') . '</th></tr>';
            foreach ($term['courses'] ?? [] as $c) {
                $o .= '<tr><td>' . $this->esc($c['code'] ?? '') . '</td><td>' . $this->esc($c['name'] ?? '') . '</td><td align="center">' . $this->esc($c['credit_hours'] ?? '—') . '</td>'
                    . '<td align="center">' . $this->esc($c['percentage'] ?? '') . '</td><td align="center">' . $this->esc($c['letter'] ?? '') . '</td><td align="center">' . number_format((float) ($c['grade_points'] ?? 0), 2) . '</td></tr>';
            }
            $o .= '<tr class="sum"><td colspan="2">' . ($ar ? 'معدل الفصل / التراكمي' : 'Term / Cumulative GPA') . '</td><td align="center">' . $this->esc($term['attempted_hours'] ?? '') . '</td>'
                . '<td colspan="3" align="center">' . $this->esc($term['gpa'] ?? '—') . ' / ' . $this->esc($term['cumulative_gpa'] ?? '—') . '</td></tr></table>';
        }
        $c = $t['cumulative'] ?? [];
        $o .= '<table class="tr total" width="100%" cellspacing="0" cellpadding="0" dir="' . $dir . '"><tr><td>' . ($ar ? 'المعدل التراكمي النهائي (GPA)' : 'Final cumulative GPA') . '</td><td align="center"><b>' . $this->esc($c['gpa'] ?? '—') . '</b></td>'
            . '<td>' . ($ar ? 'الساعات المنجزة / المحاولة' : 'Earned / attempted hours') . '</td><td align="center"><b>' . $this->esc($c['earned_hours'] ?? '—') . ' / ' . $this->esc($c['attempted_hours'] ?? '—') . '</b></td></tr></table>';
        return $o;
    }

    // ================================================================ html

    private function css(): string
    {
        $n = self::NAVY;
        $g = self::GOLD;
        return <<<CSS
body { font-family: dejavusans; font-size: 10pt; color: #1b1f2a; }
.hd td { vertical-align: middle; }
.uni { font-size: 15pt; font-weight: bold; color: {$n}; }
.uni2 { font-size: 10pt; color: #3d4560; }
.fac { font-size: 9pt; color: {$g}; font-weight: bold; }
.meta { font-size: 8pt; color: #4a5168; border: 0.25mm solid #cfd4e2; background-color: #fafbfe; }
.meta td { padding: 1.5mm; }
.rule { border-top: 0.8mm solid {$n}; border-bottom: 0.25mm solid {$g}; height: 1.2mm; margin: 3mm 0 4mm 0; }
.title { background-color: {$n}; color: #ffffff; text-align: center; padding: 2.4mm 2mm; }
.title b { font-size: 16pt; }
.refs td { font-size: 8.5pt; color: #4a5168; padding: 1.2mm 0; border-bottom: 0.2mm solid #e4e7f0; }
.alert { border: 0.5mm solid #b42318; background-color: #fef3f2; color: #b42318; text-align: center; font-weight: bold; margin-bottom: 3mm; }
.alert td { padding: 2mm; text-align: center; }
.body { font-size: 10pt; line-height: 1.65; margin: 2.5mm 0 1mm 0; padding: 2.5mm 4mm; background-color: #fffdf6; border: 0.25mm solid #e7dfc6; border-top: 0.7mm solid {$g}; }
.body p { margin: 0 0 2mm 0; }
.kv { border: 0.25mm solid #cfd4e2; margin: 2mm 0 3mm 0; }
.kv td { padding: 1.1mm 3mm; border-bottom: 0.2mm solid #e4e7f0; font-size: 9.5pt; }
.kv .z td { background-color: #f5f6fb; }
.kl { color: #4a5168; font-weight: bold; background-color: #eef0f8; }
.kv2 { color: #111827; font-weight: bold; }
.sub { font-size: 8.5pt; color: #4a5168; font-weight: normal; }
.photo { border: 0.4mm solid {$n}; padding: 0.6mm; background-color: #ffffff; }
.th { background-color: #eef0f8; border-top: 0.4mm solid {$g}; padding: 1.2mm 3mm; font-weight: bold; color: {$n}; margin-top: 3mm; font-size: 9.5pt; }
.tr { border: 0.2mm solid #cfd4e2; font-size: 8.5pt; }
.tr th { background-color: {$n}; color: #ffffff; padding: 1.2mm 1.5mm; font-size: 8pt; }
.tr td { padding: 1mm 1.5mm; border-bottom: 0.15mm solid #e4e7f0; }
.tr .sum td { background-color: #f5f6fb; font-weight: bold; }
.total { margin-top: 3mm; border: 0.4mm solid {$n}; font-size: 10pt; }
.total td { padding: 2mm 3mm; background-color: #f5f6fb; }
.sig td { text-align: center; font-size: 8.5pt; color: #3d4560; vertical-align: bottom; }
.line { border-top: 0.2mm dotted #667; margin-top: 1mm; padding-top: 1mm; }
.qr td { vertical-align: middle; }
.verify { border: 0.3mm solid #cfd4e2; background-color: #fafbfe; font-size: 8.5pt; }
.verify td { padding: 2mm; }
.note { font-size: 7.5pt; color: #667085; text-align: center; margin-top: 2mm; }
.micro { font-size: 4.2pt; color: #8e95ad; letter-spacing: 0.5pt; text-align: center; }
.gh { background-color: {$n}; color: #ffffff; font-weight: bold; font-size: 9pt; padding: 1.3mm 3mm; border-bottom: 0.4mm solid {$g}; }
.title { border-bottom: 0.9mm solid {$g}; }
.photoempty { border: 0.35mm dashed #8a93ad; color: #8a93ad; font-size: 7pt; text-align: center; }
.wet td { vertical-align: middle; }
barcode { padding: 0; margin: 0; color: #000000; }
CSS;
    }

    private function t(string $lang, string $ar, string $en): string
    {
        return $lang === 'both' ? $ar . ' / ' . $en : ($lang === 'ar' ? $ar : $en);
    }

    private function header(array $snap, array $ctx, string $lang): string
    {
        $u = $snap['university'];
        $fac = $snap['student'];
        $img = fn (?array $i) => $i ? '<img src="' . $i['data'] . '" style="width:20mm;height:20mm">' : '';
        $uniLogo = $img($ctx['logo'] ?? null);
        $facLogo = $img($ctx['faculty_logo'] ?? null);
        [$left, $right] = $lang === 'en' ? [$uniLogo, $facLogo] : [$facLogo, $uniLogo];
        $o = '<table class="hd" width="100%" cellspacing="0" cellpadding="0"><tr>';
        $o .= '<td width="20%" align="center">' . $left . '</td>';
        $o .= '<td width="60%" align="center">'
            . '<div class="uni" dir="rtl">' . $this->esc($u['name_ar'] ?? $u['name_en']) . '</div>'
            . (!empty($u['name_en']) ? '<div class="uni2" dir="ltr">' . $this->esc($u['name_en']) . '</div>' : '')
            . (!empty($fac['faculty_ar']) || !empty($fac['faculty_en']) ? '<div class="fac">' . $this->esc(($fac['faculty_ar'] ?? '') ?: ($fac['faculty_en'] ?? '')) . (!empty($fac['faculty_en']) && !empty($fac['faculty_ar']) ? ' · ' . $this->esc($fac['faculty_en']) : '') . '</div>' : '')
            . '</td>';
        $o .= '<td width="20%" align="center">' . $right . '</td>';
        $micro = str_repeat('UIPE · ' . $ctx['doc_no'] . ' · ', 9);
        return $o . '</tr></table><div class="rule"></div><div class="micro">' . $this->esc($micro) . '</div>';
    }

    private function titleBar(string $type, string $lang): string
    {
        $ar = AdminRequestService::DEFAULTS[$type]['ar'] ?? $type;
        $en = AdminRequestService::DEFAULTS[$type]['en'] ?? $type;
        return '<div class="title">' . ($lang !== 'en' ? '<b dir="rtl">' . $this->esc($ar) . '</b>' : '<b dir="ltr">' . $this->esc($en) . '</b>')
            . ($lang === 'both' ? '<br><span dir="ltr" style="font-size:9.5pt;color:#e9d9a6">' . $this->esc($en) . '</span>' : '') . '</div>';
    }

    /** شريط مرجعي تحت العنوان: رقم المستند · تاريخ الإصدار · الصلاحية (· رقم النسخة). */
    private function refsBar(array $snap, array $ctx, string $lang): string
    {
        $until = !empty($ctx['valid_until']) ? $this->d((string) $ctx['valid_until']) : $this->t($lang, 'بدون انتهاء', 'No expiry');
        $dir = $lang === 'en' ? 'ltr' : 'rtl';
        $copy = ($ctx['copies'] ?? 1) > 1 ? ' · ' . $this->esc($this->t($lang, 'نسخة', 'Copy') . ' ' . ($ctx['copy_no'] ?? 1) . '/' . $ctx['copies']) : '';
        return '<table class="refs" width="100%" cellspacing="0" cellpadding="0" dir="' . $dir . '"><tr>'
            . '<td>' . $this->esc($this->t($lang, 'رقم المستند', 'Document no.')) . ': <b dir="ltr">' . $this->esc($ctx['doc_no']) . '</b>' . $copy . '</td>'
            . '<td align="center">' . $this->esc($this->t($lang, 'تاريخ الإصدار', 'Issued')) . ': <b>' . $this->esc($this->d($ctx['issued_at'])) . '</b></td>'
            . '<td align="' . ($dir === 'rtl' ? 'left' : 'right') . '">' . $this->esc($this->t($lang, 'صالح حتى', 'Valid until')) . ': <b dir="ltr">' . $this->esc($until) . '</b></td>'
            . '</tr></table>';
    }

    /** مسار خط TTF لرسم النصوص الدقيقة (من mPDF نفسه أو من النظام). null لو GD مفيهوش FreeType أو الخط مش موجود. */
    private function ttfPath(bool $bold = false): ?string
    {
        if (!function_exists('imagettftext')) {
            return null;
        }
        $name = $bold ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf';
        $c = [];
        try {
            if (class_exists(\Mpdf\Mpdf::class)) {
                $f = (new \ReflectionClass(\Mpdf\Mpdf::class))->getFileName();
                if ($f) {
                    $c[] = dirname($f, 2) . '/ttfonts/' . $name;
                }
            }
        } catch (\Throwable $e) {
        }
        $c[] = '/usr/share/fonts/truetype/dejavu/' . $name;
        foreach ($c as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        return null;
    }

    /** وردة guilloche: حلقات متموّجة متراكبة (موار) — شكل معقّد صعب التزوير بالتصوير أو الرسم اليدوي. */
    private function rosette($im, float $cx, float $cy, float $rho, float $amp, int $lobes, int $layers, float $step, array $rgb, float $phase): void
    {
        $col = imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
        for ($i = 0; $i < $layers; $i++) {
            $base = $rho + $i * $step;
            $px = null;
            $py = null;
            for ($t = 0.0; $t <= 6.3052; $t += 0.012) {
                $r = $base + $amp * sin($lobes * $t + $i * $phase);
                $x = $cx + $r * cos($t);
                $y = $cy + $r * sin($t);
                if ($px !== null) {
                    imageline($im, (int) $px, (int) $py, (int) $x, (int) $y, $col);
                }
                $px = $x;
                $py = $y;
            }
        }
    }

    /** حلقات الختم الافتراضي كصورة PNG شفافة (GD): حلقات + حلقة guilloche + اسم الجامعة (لاتيني) على محيط دائري. بيرجّع null لو GD مش متاح. */
    private function sealPng(array $snap = []): ?string
    {
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }
        $n = 600;
        $im = imagecreatetruecolor($n, $n);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefill($im, 0, 0, imagecolorallocatealpha($im, 255, 255, 255, 127));
        imagealphablending($im, true);
        $navy = imagecolorallocate($im, 22, 34, 79);
        $gold = imagecolorallocate($im, 168, 131, 42);
        $ring = function (int $r, int $w, $c) use ($im, $n) {
            imagesetthickness($im, $w);
            imageellipse($im, (int) ($n / 2), (int) ($n / 2), $r * 2, $r * 2, $c);
        };
        $ring(288, 12, $navy);
        $ring(268, 4, $navy);
        $ring(206, 4, $gold);
        $ring(190, 2, $navy);
        $this->rosette($im, $n / 2, $n / 2, 196, 3.0, 40, 3, 2.0, [168, 131, 42], 0.8);
        $ttf = $this->ttfPath(true);
        $name = strtoupper((string) (($snap['university']['name_en'] ?? '') ?: ''));
        $name = trim((string) preg_replace('/[^A-Z0-9 ]+/', '', $name));
        if ($ttf && $name !== '') {
            $text = $name . ' - OFFICIAL SEAL - ';
            while (strlen($text) < 34) {
                $text .= $text;
            }
            $len = strlen($text);
            $step = 2 * M_PI / $len;
            for ($i = 0; $i < $len; $i++) {
                $ch = $text[$i];
                if ($ch === ' ') {
                    continue;
                }
                $th = $i * $step;
                $bb = imagettfbbox(21, 0, $ttf, $ch);
                $cw = abs($bb[2] - $bb[0]);
                $x = $n / 2 + 226 * sin($th) - ($cw / 2) * cos($th);
                $y = $n / 2 - 226 * cos($th) - ($cw / 2) * sin($th);
                imagettftext($im, 21, -rad2deg($th), (int) round($x), (int) round($y), $navy, $ttf, $ch);
            }
        } else {
            imagesetthickness($im, 1);
            for ($i = 0; $i < 48; $i++) {
                $ang = deg2rad($i * 7.5);
                imagefilledellipse($im, (int) ($n / 2 + cos($ang) * 236), (int) ($n / 2 + sin($ang) * 236), 12, 12, $navy);
            }
        }
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        return 'data:image/png;base64,' . base64_encode($png);
    }

    /** ختم افتراضي (لو الجامعة مرفعتش ختم) — حلقات مزدوجة باسم الجامعة والتاريخ. */
    private function fallbackSeal(array $snap, string $lang, bool $plain = false): string
    {
        $u = $snap['university'];
        $one = $lang === 'en' ? 'en' : 'ar';
        $name = (string) ($this->pick($u, 'name', $one) ?? '');
        $bg = $plain ? null : $this->sealPng($snap);
        $style = 'width:30mm;height:30mm;padding:6mm 5mm;' . ($bg
            ? 'background-image:url(' . $bg . ');background-repeat:no-repeat;background-position:center;background-image-resize:6;'
            : 'border:0.7mm double ' . self::NAVY . ';');
        return '<table align="center" cellspacing="0" cellpadding="0" style="width:30mm;height:30mm"><tr><td align="center" valign="middle" dir="' . ($one === 'ar' ? 'rtl' : 'ltr') . '" style="' . $style . 'color:' . self::NAVY . ';font-weight:bold">'
            . '<span style="font-size:5pt">' . $this->esc($lang === 'both' ? 'OFFICIAL SEAL · الختم الرسمي' : ($one === 'ar' ? 'الختم الرسمي' : 'OFFICIAL SEAL')) . '</span><br>'
            . '<span style="font-size:7pt">' . $this->esc(mb_substr($name, 0, 48)) . '</span><br>'
            . '<span style="font-size:5pt;color:' . self::GOLD . '">' . $this->esc($this->d($snap['issued_on'] ?? null)) . '</span></td></tr></table>';
    }

    private function signatures(array $snap, array $ctx, string $lang): string
    {
        $u = $snap['university'];
        $fb = $snap['faculty_brand'] ?? [];
        $iss = $snap['issuer'] ?? [];
        $both = $lang === 'both';
        $one = $lang === 'en' ? 'en' : 'ar';
        // بيانات العميد: الكلية الأول، وإلا الجامعة.
        $val = function (string $base) use ($fb, $u, $both, $one): string {
            $g = fn (string $l) => (string) (($fb[$base . '_' . $l] ?? null) ?: ($u[$base . '_' . $l] ?? ''));
            if ($both) {
                return trim($g('ar') . ($g('en') !== '' ? ' / ' . $g('en') : ''), ' /');
            }
            return $g($one) !== '' ? $g($one) : $g($one === 'ar' ? 'en' : 'ar');
        };
        $deanName = $val('dean_name');
        $deanTitle = $val('dean_title');
        $issName = (string) ($this->pick($iss, 'name', $one) ?? '');
        $roleTxt = ($iss['role'] ?? '') === 'faculty' ? ($both ? 'مسؤول الكلية / Faculty office' : ($one === 'ar' ? 'اعتماد الكلية' : 'Faculty office'))
            : ($both ? 'اعتماد الجامعة / University registrar' : ($one === 'ar' ? 'اعتماد الجامعة' : 'University registrar'));
        $sig = fn (?array $img, int $h) => $img ? '<img src="' . $img['data'] . '" style="height:' . $h . 'mm">' : '<div style="height:' . $h . 'mm"></div>';

        return '<table class="sig" width="100%" cellspacing="0" cellpadding="0" style="margin-top:3mm"><tr>'
            . '<td width="34%">' . $sig($ctx['signature'] ?? null, 12) . '<div class="line"><b>' . $this->esc($issName ?: '—') . '</b><br>' . $this->esc($roleTxt) . '</div></td>'
            . '<td width="32%" align="center">' . (!empty($ctx['stamp']) ? '<img src="' . $ctx['stamp']['data'] . '" style="width:28mm;height:28mm">' : $this->fallbackSeal($snap, $lang, !empty($ctx['bare']))) . '</td>'
            . '<td width="34%">' . $sig($ctx['dean_signature'] ?? null, 12) . '<div class="line"><b>' . $this->esc($deanName ?: '—') . '</b><br>' . $this->esc($deanTitle ?: ($both ? 'رئيس الجامعة / University President' : ($one === 'ar' ? 'رئيس الجامعة' : 'University President'))) . '</div></td>'
            . '</tr></table>';
    }

    /** مكان الختم الفعلي (لو نوع المستند بيحتاجه): مربع متقطّع + ملاحظة. */
    private function wetStampBlock(array $ctx, string $lang): string
    {
        if (empty($ctx['wet_stamp'])) {
            return '';
        }
        $dir = $lang === 'en' ? 'ltr' : 'rtl';
        $box = '<td width="46mm" align="center" valign="middle" class="photoempty" style="height:22mm;font-size:8.5pt">'
            . $this->esc($this->t($lang === 'both' ? 'both' : $lang, 'مكان الختم الفعلي', 'Place for the official wet stamp')) . '</td>';
        $note = '<td valign="middle" dir="' . $dir . '" style="font-size:8.5pt;color:#4a5168;padding:0 4mm">'
            . $this->esc($this->t($lang, 'يُختم هذا المستند بالختم الفعلي للكلية / الجامعة عندما تشترط الجهة المستلمة ذلك.', 'This document is stamped with the official wet stamp of the faculty / university when the receiving party requires it.')) . '</td>';
        return '<table class="wet" width="100%" cellspacing="0" cellpadding="0" style="margin-top:2mm"><tr>' . ($lang === 'en' ? $box . $note : $note . $box) . '</tr></table>';
    }

    private function securityBlock(array $ctx, string $lang): string
    {
        $until = !empty($ctx['valid_until']) ? $this->d((string) $ctx['valid_until']) : $this->t($lang, 'بدون انتهاء', 'No expiry');
        return '<table class="qr" width="100%" cellspacing="0" cellpadding="0" style="margin-top:3mm"><tr>'
            . '<td width="24%" align="center">' . (empty($ctx['bare']) && empty($ctx['noqr']) ? '<barcode code="' . $this->esc($ctx['verify_url']) . '" type="QR" class="barcode" size="0.95" error="M" disableborder="1" />' : '') . '</td>'
            . '<td width="76%"><table class="verify" width="100%" cellspacing="0" cellpadding="0"><tr><td dir="' . ($lang === 'en' ? 'ltr' : 'rtl') . '">'
            . '<b>' . $this->esc($this->t($lang, 'للتحقق من صحة هذا المستند', 'Verify this document')) . '</b><br>'
            . $this->esc($this->t($lang, 'امسح رمز QR أو افتح الرابط وأدخل رقم المستند:', 'Scan the QR code or open the link and enter the document number:')) . '<br>'
            . '<span dir="ltr" style="font-size:8pt;color:' . self::NAVY . '">' . $this->esc($ctx['verify_url']) . '</span><br>'
            . $this->esc($this->t($lang, 'رقم المستند', 'Document no.')) . ': <b dir="ltr">' . $this->esc($ctx['doc_no']) . '</b> · '
            . $this->esc($this->t($lang, 'صالح حتى', 'Valid until')) . ': <b>' . $this->esc($until) . '</b>'
            . '</td></tr></table></td></tr></table>'
            . '<div class="note" dir="' . ($lang === 'en' ? 'ltr' : 'rtl') . '">' . $this->esc($this->t($lang,
                'صدر هذا المستند إلكترونيًا ويُعتدّ به عند التحقق من صحته عبر رمز QR أو رقم المستند، ولا يُعتدّ بأي نسخة مُعدَّلة.',
                'This document was issued electronically and is valid when verified through its QR code or document number. Altered copies are void.')) . '</div>'
            ;
    }

    /** صندوق صورة الطالب 4×6 (بيظهر جنب جدول البيانات) — لو مفيش صورة بيظهر مربع فاضي بدل ما يختفي. */
    private function photoCell(array $ctx): string
    {
        $inner = !empty($ctx['photo'])
            ? '<div class="photo"><img src="' . $ctx['photo']['data'] . '" style="width:27mm;height:36mm"></div>'
            : '<table class="photoempty" cellspacing="0" cellpadding="0" style="width:28mm;height:37mm"><tr><td align="center" valign="middle" style="width:28mm;height:37mm">صورة الطالب<br>Student photo' . (!empty($ctx['photo_diag']) ? '<br><span style="font-size:4.5pt;color:#b42318">' . $this->esc(mb_substr((string) $ctx['photo_diag'], 0, 60)) . '</span>' : '') . '</td></tr></table>';
        return '<td style="width:31mm" valign="top" align="center">' . $inner . '</td>';
    }

    private function body(array $snap, array $ctx, string $lang): string
    {
        $type = (string) ($snap['request']['type'] ?? '');
        $langs = $lang === 'both' ? ['ar', 'en'] : [$lang];
        $o = $this->titleBar($type, $lang);
        $o .= $this->refsBar($snap, $ctx, $lang);
        $photo = $this->photoCell($ctx);
        $data = $this->dataTable($type, $snap, $lang);
        $o .= $photo
            ? '<table width="100%" cellspacing="0" cellpadding="0"><tr>' . ($lang === 'en' ? $photo . '<td style="width:3mm"></td><td valign="top">' . $data . '</td>' : '<td valign="top">' . $data . '</td><td style="width:3mm"></td>' . $photo) . '</tr></table>'
            : $data;
        foreach ($langs as $i => $lg) {
            $text = $this->paragraph($type, $lg, $snap);
            $o .= '<div class="body" dir="' . ($lg === 'ar' ? 'rtl' : 'ltr') . '" style="text-align:' . ($lg === 'ar' ? 'right' : 'left') . '">';
            foreach (preg_split("/\n/", $text) as $line) {
                $o .= '<p>' . $this->esc($line) . '</p>';
            }
            $o .= '</div>';
            if ($type === 'transcript') {
                $o .= $this->transcriptTables($snap, $lg);
            }
            if ($i === 0 && count($langs) > 1) {
                $o .= '<div style="border-top:0.2mm dotted #aab;margin:2mm 0"></div>';
            }
        }
        return $o;
    }

    /** إطار مزدوج (كحل احتياطي في النسخة الآمنة فقط — النسخة الكاملة بترسمه جوه صورة الخلفية). بيتحط بـ WriteFixedPosHTML من (6mm,6mm). */
    private function frame(): string
    {
        return '<div style="width:193.6mm;height:281.6mm;border:0.7mm solid ' . self::NAVY . ';padding:1.3mm">'
            . '<div style="width:192mm;height:279.2mm;border:0.2mm solid ' . self::GOLD . '"></div></div>';
    }

    /** HSV → [r,g,b] (0-255) — لألوان لمعة الهولوجرام. */
    private function hsv(float $h, float $s, float $v): array
    {
        $h = ($h - floor($h)) * 6;
        $i = (int) floor($h);
        $f = $h - $i;
        $p = $v * (1 - $s);
        $q = $v * (1 - $s * $f);
        $t = $v * (1 - $s * (1 - $f));
        $m = [[$v, $t, $p], [$q, $v, $p], [$p, $v, $t], [$p, $q, $v], [$t, $p, $v], [$v, $p, $q]][$i % 6];
        return [(int) round($m[0] * 255), (int) round($m[1] * 255), (int) round($m[2] * 255)];
    }

    /** محتوى نسخة واحدة. */
    public function html(array $snap, string $lang, ?string $docState, array $ctx): string
    {
        $o = $this->header($snap, $ctx, $lang);
        if ($docState === 'revoked') {
            $o .= '<table class="alert" width="100%" cellspacing="0" cellpadding="0"><tr><td>هذا المستند مُبطل ولا يُعتدّ به · THIS DOCUMENT HAS BEEN REVOKED</td></tr></table>';
        } elseif ($docState === 'expired') {
            $o .= '<table class="alert" width="100%" cellspacing="0" cellpadding="0"><tr><td>انتهت صلاحية هذا المستند · THIS DOCUMENT HAS EXPIRED</td></tr></table>';
        }
        $o .= $this->body($snap, $ctx, $lang);
        $o .= $this->signatures($snap, $ctx, $lang);
        $o .= $this->wetStampBlock($ctx, $lang);
        $o .= $this->securityBlock($ctx, $lang);
        return $o;
    }

    // ================================================================ pdf

    /**
     * يبني ملف PDF ويرجّع مساره. بيجمّع الصور من الـ DB (الجامعة + الكلية: شعار / ختم / توقيعات) وبعدين render().
     * هوية الكلية ليها الأولوية على هوية الجامعة لو الكلية رفعتها.
     */
    public function pdf(object $r, array $snap, string $lang, ?string $docState, string $verifyUrl): string
    {
        $dir = storage_path('app/tmp');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $path = $dir . '/adminreq_' . (int) $r->id . '_' . date('Ymd_His') . '.pdf';
        $uni = DB::table('universities')->where('id', $r->university_id)->first(['logo_path', 'signature_path', 'stamp_path', 'dean_signature_path', 'official_name_en', 'official_name_ar']);

        $fid = (int) ($snap['student']['faculty_id'] ?? 0) ?: (int) DB::table('students')->where('id', $r->student_id)->value('faculty_id');
        $fac = $fid ? DB::table('faculties')->where('id', $fid)->first() : null;
        $fimg = fn (string $col) => $fac && !empty($fac->{$col}) ? $this->image((string) $fac->{$col}) : null;
        if ($fac) {
            $snap['faculty_brand'] = [
                'dean_name_ar' => $fac->dean_name_ar ?? null, 'dean_name_en' => $fac->dean_name_en ?? null,
                'dean_title_ar' => $fac->dean_title_ar ?? null, 'dean_title_en' => $fac->dean_title_en ?? null,
            ];
        }

        [$photo, $photoDiag] = $this->studentPhoto((int) ($snap['student']['user_id'] ?? 0) ?: (int) DB::table('students')->where('id', $r->student_id)->value('user_id'));

        $ctx = [
            'logo' => $this->image($uni->logo_path ?? null), 'faculty_logo' => $fimg('logo_path'),
            'signature' => $fimg('signature_path') ?: $this->image($uni->signature_path ?? null),
            'stamp' => $fimg('stamp_path') ?: $this->image($uni->stamp_path ?? null),
            'dean_signature' => $fimg('dean_signature_path') ?: $this->image($uni->dean_signature_path ?? null),
            'photo' => $photo, 'photo_diag' => $photoDiag,
            'wet_stamp' => $snap['request']['wet_stamp'] ?? $this->wetStampFor((int) $r->university_id, (string) $r->type),
            'doc_no' => (string) $r->document_no, 'issued_at' => (string) $r->issued_at, 'valid_until' => $r->valid_until, 'student_no' => $snap['student']['number'] ?? '',
            'copies' => max(1, min(10, (int) $r->copies)), 'verify_url' => $verifyUrl,
            'author' => (string) (($uni->official_name_en ?? '') ?: ($uni->official_name_ar ?? '')),
        ];

        if ($this->render($path, $snap, $lang, $docState, $ctx)) {
            return $path;
        }

        // احتياطي: PDF بسيط بنفس البيانات عشان التحميل ميتعطّلش.
        $ar = $lang !== 'en';
        $rows = [];
        foreach ($this->dataRows((string) $r->type, $snap) as $row) {
            $rows[] = [$this->lbl($row[0], $ar ? 'ar' : 'en'), $ar ? $row[1] : $row[2]];
        }
        $rows[] = [$ar ? 'رقم المستند' : 'Document no.', $r->document_no];
        $rows[] = [$ar ? 'رابط التحقق' : 'Verify at', $verifyUrl];
        if ($this->lastRenderError) {
            $rows[] = [$ar ? 'سبب النسخة المبسطة (تشخيص مؤقت)' : 'Simplified copy reason (temporary)', $this->lastRenderError];
        }
        PdfWriter::writeTable($path, AdminRequestService::DEFAULTS[$r->type][$ar ? 'ar' : 'en'] ?? (string) $r->type, [$ar ? 'البند' : 'Item', $ar ? 'القيمة' : 'Value'], $rows, $ar);
        return $path;
    }

    /** @var string[] */
    private array $tmpFiles = [];

    private function cleanTmp(): void
    {
        foreach ($this->tmpFiles as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        $this->tmpFiles = [];
    }

    /** نص دقيق (microprint) أفقي أو رأسي — خط أحرفه ~2pt: بيطلع خط متصل بالطباعة وبيتمسح لو اتصوّر أو اتنسخ. */
    private function microLine($im, string $unit, int $x, int $y, int $span, bool $vertical, array $rgb, ?string $ttf): void
    {
        $col = imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]);
        $size = 4.6;
        if ($ttf) {
            $bb = imagettfbbox($size, 0, $ttf, $unit);
            $tw = max(1, abs($bb[2] - $bb[0]));
        } else {
            $tw = max(1, strlen($unit) * 5);
        }
        $cnt = max(1, (int) floor($span / $tw));
        $str = str_repeat($unit, $cnt);
        $off = (int) floor(($span - $cnt * $tw) / 2);
        if ($ttf) {
            if ($vertical) {
                imagettftext($im, $size, 90, $x, $y + $span - $off, $col, $ttf, $str);
            } else {
                imagettftext($im, $size, 0, $x + $off, $y, $col, $ttf, $str);
            }
        } elseif ($vertical) {
            imagestringup($im, 1, $x - 8, $y + $span - $off, $str, $col);
        } else {
            imagestring($im, 1, $x + $off, $y - 8, $str, $col);
        }
    }

    /**
     * خلفية أمان فريدة لكل مستند (بتتولّد من رقم المستند + الرقم القومي + الرقم الجامعي، فمفيش مستندين خلفيتهم واحدة):
     *   - شريطين ألوان متدرّجة (iris) فوق وتحت.
     *   - وردة guilloche كبيرة في النص + 4 ورود في الأركان (موار حلقات متراكبة).
     *   - موجات رفيعة.
     *   - microprint حوالين الإطار: رقم المستند + اسم الطالب + الرقم القومي.
     *   - «صورة شبح» باهتة للطالب (لو عنده صورة) — نفس خاصية الوثائق الحكومية.
     * بتتخزّن كملف مؤقت وبتتمسح بعد الرسم. بيرجّع المسار أو null لو GD مش متاح.
     *
     * @param array<string,mixed> $ctx الصور الأصلية (data-URI) قبل تحويلها لمتغيّرات mPDF
     */
    private function securityBackground(string $dir, array $snap, array $ctx): ?string
    {
        if (!function_exists('imagecreatetruecolor')) {
            return null;
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (!is_dir($dir) || !is_writable($dir)) {
            return null;
        }
        $st = $snap['student'] ?? [];
        $docNo = (string) ($ctx['doc_no'] ?? '');
        $nid = (string) ($st['national_id'] ?? '');
        $stNo = (string) ($st['number'] ?? '');
        mt_srand(crc32($docNo . '|' . $nid . '|' . $stNo));
        $w = 1240;
        $h = 1754;
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
        imageantialias($im, true);

        // 1) شريط iris متدرّج فوق وتحت (ألوان فاتحة جدًا بتتبدّل أفقيًا وبتتلاشى رأسيًا)
        $pal = [[190, 204, 246], [246, 220, 150], [172, 232, 210], [220, 196, 244], [190, 204, 246]];
        $bands = [[0, 300, 1], [$h - 230, $h, -1]];
        foreach ($bands as [$y0, $y1, $dirn]) {
            $bh = $y1 - $y0;
            for ($y = $y0; $y < $y1; $y += 2) {
                $k = $dirn === 1 ? 1 - (($y - $y0) / $bh) : (($y - $y0) / $bh);
                $f = max(0.0, min(1.0, $k)) * 1.0;
                for ($x = 0; $x < $w; $x += 8) {
                    $u = ($x / $w) * (count($pal) - 1);
                    $i = (int) floor($u);
                    $t = $u - $i;
                    $a = $pal[$i];
                    $b2 = $pal[min($i + 1, count($pal) - 1)];
                    $rgb = [];
                    for ($c = 0; $c < 3; $c++) {
                        $base = $a[$c] + ($b2[$c] - $a[$c]) * $t;
                        $rgb[$c] = (int) round(255 - (255 - $base) * $f);
                    }
                    imagefilledrectangle($im, $x, $y, $x + 7, $y + 1, imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]));
                }
            }
        }

        // 2) موجات رفيعة (خفيفة)
        $wave = imagecolorallocate($im, 236, 240, 251);
        for ($k = 0; $k < 40; $k++) {
            $y0 = $k * ($h / 39);
            $amp = 10 + ($k % 5) * 5;
            $freq = 0.011 + ($k % 4) * 0.0018;
            $ph = $k * 0.7;
            $px = 0;
            $py = $y0 + sin($ph) * $amp;
            for ($x = 8; $x <= $w; $x += 8) {
                $y = $y0 + sin($x * $freq + $ph) * $amp + sin($x * $freq * 2.3 + $ph) * ($amp * 0.4);
                imageline($im, (int) $px, (int) $py, $x, (int) $y, $wave);
                $px = $x;
                $py = $y;
            }
        }

        // 2b) لمعة هولوجرام: خطوط قطرية بألوان قوس قزح شفافة على الصفحة كلها (زي رقائق الجوازات والشهادات)
        imagealphablending($im, true);
        imagesetthickness($im, 4);
        for ($k = -$h; $k < $w; $k += 7) {
            [$hr, $hg, $hb] = $this->hsv(($k + $h) / 420.0, 0.6, 0.97);
            imageline($im, $k, 0, $k + $h, $h, imagecolorallocatealpha($im, $hr, $hg, $hb, 113));
        }
        imagesetthickness($im, 1);

        // 2c) شريط قوس قزح لامع بين الإطارين (الخارجي الكحلي والداخلي الدهبي)
        for ($x = 39; $x < $w - 39; $x += 2) {
            foreach ([39, $h - 50] as $yy) {
                [$hr, $hg, $hb] = $this->hsv($x / 260.0, 0.55, 0.98);
                imagefilledrectangle($im, $x, $yy, $x + 1, $yy + 10, imagecolorallocate($im, $hr, $hg, $hb));
            }
        }
        for ($y = 39; $y < $h - 39; $y += 2) {
            foreach ([39, $w - 50] as $xx) {
                [$hr, $hg, $hb] = $this->hsv($y / 260.0, 0.55, 0.98);
                imagefilledrectangle($im, $xx, $y, $xx + 10, $y + 1, imagecolorallocate($im, $hr, $hg, $hb));
            }
        }

        // 3) ورود guilloche (الوسط + الأركان)
        $lobes = 11 + (mt_rand(0, 6));
        $this->rosette($im, $w / 2, 930, 120, 20, $lobes, 34, 7, [196, 208, 242], 0.21);
        $this->rosette($im, $w / 2, 930, 124, 14, $lobes + 5, 22, 10, [232, 210, 154], 0.33);
        foreach ([[120, 120], [$w - 120, 120], [120, $h - 120], [$w - 120, $h - 120]] as $ci => [$cx, $cy]) {
            $this->rosette($im, $cx, $cy, 22, 6, 9 + $ci, 12, 4, $ci % 2 ? [226, 232, 248] : [238, 228, 200], 0.4);
        }

        // 4) microprint حوالين الإطار
        $ttf = $this->ttfPath(false);
        $en = trim((string) (($st['name_en'] ?? '') ?: ($st['full_name'] ?? '')));
        $en = preg_match('/^[\x20-\x7E]+$/', $en) ? strtoupper($en) : '';
        $unit = 'UIPE ' . $docNo . ' ' . ($en !== '' ? $en . ' ' : '') . $nid . ' - ';
        $mc = [122, 133, 178];
        $this->microLine($im, $unit, 70, 47, $w - 140, false, $mc, $ttf);
        $this->microLine($im, $unit, 70, $h - 41, $w - 140, false, $mc, $ttf);
        $this->microLine($im, $unit, 47, 70, $h - 140, true, $mc, $ttf);
        $this->microLine($im, $unit, $w - 41, 70, $h - 140, true, $mc, $ttf);

        // 4b) الإطار المزدوج: كحلي خارجي سميك + دهبي رفيع جوّاه + معينات دهبي في الأركان (مرسوم في الخلفية عشان يظهر في كل صفحة)
        $navyC = imagecolorallocate($im, 22, 34, 79);
        $goldC = imagecolorallocate($im, 168, 131, 42);
        for ($i = 0; $i < 4; $i++) {
            imagerectangle($im, 35 + $i, 35 + $i, $w - 36 - $i, $h - 36 - $i, $navyC);
        }
        for ($i = 0; $i < 2; $i++) {
            imagerectangle($im, 50 + $i, 50 + $i, $w - 51 - $i, $h - 51 - $i, $goldC);
        }
        foreach ([[50, 50], [$w - 51, 50], [50, $h - 51], [$w - 51, $h - 51]] as [$ox, $oy]) {
            imagefilledpolygon($im, [$ox, $oy - 12, $ox + 12, $oy, $ox, $oy + 12, $ox - 12, $oy], $goldC);
            imagefilledellipse($im, $ox, $oy, 8, 8, imagecolorallocate($im, 255, 255, 255));
        }

        // 5) صورة شبح للطالب
        if (!empty($ctx['photo']['data']) && preg_match('~^data:image/[a-z+]+;base64,(.*)$~s', (string) $ctx['photo']['data'], $m)) {
            $bin = base64_decode($m[1], true);
            $ph = $bin ? @imagecreatefromstring($bin) : false;
            if ($ph) {
                $gw = 210;
                $gh = 315;
                $g = imagecreatetruecolor($gw, $gh);
                imagecopyresampled($g, $ph, 0, 0, 0, 0, $gw, $gh, imagesx($ph), imagesy($ph));
                imagefilter($g, IMG_FILTER_GRAYSCALE);
                imagecopymerge($im, $g, 120, 1130, 0, 0, $gw, $gh, 13);
            }
        }

        $file = rtrim($dir, '/') . '/bg_' . bin2hex(random_bytes(6)) . '.png';
        $ok = @imagepng($im, $file, 6);
        mt_srand();
        if (!$ok) {
            return null;
        }
        $this->tmpFiles[] = $file;
        return $file;
    }

    /**
     * الرسم الفعلي بـ mPDF (من غير DB). بيجرّب النسخة الكاملة (خلفية أمان + علامة مائية بالشعار + حماية)،
     * ولو فشلت لأي سبب بيعيد المحاولة بنسخة آمنة (من غير الإضافات) قبل ما يرجّع false — فالمستند الرسمي مايتحوّلش للنسخة البسيطة.
     *
     * @param array<string,mixed> $ctx logo/faculty_logo/signature/stamp/dean_signature/photo (array|null) + wet_stamp, doc_no, issued_at, valid_until, student_no, copies, verify_url, author, tmp_dir?
     */
    public function render(string $path, array $snap, string $lang, ?string $docState, array $ctx): bool
    {
        if (!class_exists(\Mpdf\Mpdf::class)) {
            $this->lastRenderError = 'mPDF library is not installed (class Mpdf\\Mpdf not found)';
            return false;
        }
        $this->lastRenderError = null;
        $errs = [];
        // 4 محاولات من الأكمل للأبسط: كاملة ← من غير حماية/خلفية/علامة بالشعار ← من غير صور ← من غير إطار وQR. المستند الرسمي مايتحوّلش للجدول البسيط إلا لو الأربعة فشلوا.
        foreach (['full', 'noqr', 'safe', 'noimg', 'bare'] as $mode) {
            try {
                // أسباب فشل المحاولات السابقة (بتتكتب بخط صغير أحمر في ذيل الصفحة لو المستند نزل بنسخة مخفّفة — تشخيص مؤقت).
                $ctx['diag'] = $mode === 'full' ? '' : mb_substr((string) preg_replace('~(?:[A-Za-z]:)?[/\\\\][^\s:]*[/\\\\]~', '', implode(' | ', $errs)), 0, 360);
                $this->renderOnce($path, $snap, $lang, $docState, $ctx, $mode);
                $this->cleanTmp();
                return true;
            } catch (\Throwable $e) {
                $this->cleanTmp();
                $msg = $mode . ': ' . get_class($e) . ' — ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
                $errs[] = $msg;
                $line = '[AdminRequestDoc] mPDF failed (' . $msg . ')';
                @error_log($line);
                if (class_exists(\Illuminate\Support\Facades\Log::class)) {
                    try {
                        \Illuminate\Support\Facades\Log::error($line);
                    } catch (\Throwable $e2) {
                    }
                }
            }
        }
        $clean = preg_replace('~(?:[A-Za-z]:)?[/\\\\][^\s:]*[/\\\\]~', '', implode(' | ', $errs)) ?? '';
        $this->lastRenderError = mb_substr($clean, 0, 420);
        return false;
    }

    /** @throws \Throwable */
    private function renderOnce(string $path, array $snap, string $lang, ?string $docState, array $ctx, string $mode): void
    {
        $safe = !in_array($mode, ['full', 'noqr'], true);
        $origCtx = $ctx;
        // mPDF بيفشل (backtrack limit / ذاكرة) مع HTML فيه صور كبيرة، فبنوسّع الحدود.
        @ini_set('pcre.backtrack_limit', '10000000');
        @ini_set('pcre.recursion_limit', '1000000');
        $lim = trim((string) ini_get('memory_limit'));
        $bytes = (int) $lim * (['g' => 1073741824, 'm' => 1048576, 'k' => 1024][strtolower(substr($lim, -1))] ?? 1);
        if ($lim !== '-1' && $bytes < 402653184) {
            @ini_set('memory_limit', '512M');
        }
        @set_time_limit(120);
        $tmp = $ctx['tmp_dir'] ?? (function_exists('storage_path') ? storage_path('app/mpdf') : sys_get_temp_dir() . '/mpdf');
        if (!is_dir($tmp)) {
            @mkdir($tmp, 0775, true);
        }
        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 16, 'margin_right' => 16, 'margin_top' => 11, 'margin_bottom' => 17, 'margin_footer' => 8,
            'default_font' => 'dejavusans', 'default_font_size' => 10, 'autoScriptToLang' => true, 'autoLangToFont' => true,
            'tempDir' => is_dir($tmp) ? $tmp : sys_get_temp_dir(),
        ]);
        // الصور بتتسجّل كمتغيّرات (var:) بدل data-URI جوه الـ HTML، عشان الـ HTML يفضل صغير ومايفشلش الـ regex بتاع mPDF.
        foreach (['logo', 'faculty_logo', 'signature', 'stamp', 'dean_signature', 'photo'] as $k) {
            if ($mode === 'noimg' || $mode === 'bare') {
                $ctx[$k] = null;
                continue;
            }
            if (!empty($ctx[$k]['data']) && preg_match('~^data:image/[a-z+]+;base64,(.*)$~s', (string) $ctx[$k]['data'], $m)) {
                $bin = base64_decode($m[1], true);
                if ($bin !== false && $bin !== '') {
                    $mpdf->imageVars['uipe_' . $k] = $bin;
                    $ctx[$k]['data'] = 'var:uipe_' . $k;
                }
            }
        }
        $ctx['bare'] = $mode === 'bare';
        $ctx['noqr'] = in_array($mode, ['noqr', 'bare'], true);
        $type = (string) ($snap['request']['type'] ?? '');
        $mpdf->SetTitle((string) $ctx['doc_no']);
        $mpdf->SetAuthor((string) ($ctx['author'] ?? ''));
        $mpdf->SetSubject(AdminRequestService::DEFAULTS[$type]['en'] ?? $type);
        $mpdf->SetCreator('Unified Integrated Platform Ecosystem');

        if (!$safe) {
            try {
                $mpdf->SetProtection(['print', 'print-highres', 'copy'], '', bin2hex(random_bytes(8)));   // يتطبع ويتنسخ منه بس ما يتعدّلش
            } catch (\Throwable $e) {
            }
            $bg = $this->securityBackground(rtrim($tmp, '/') . '/bg', $snap, $origCtx);
            if ($bg) {
                $mpdf->SetDefaultBodyCSS('background', "url('" . $bg . "')");
                $mpdf->SetDefaultBodyCSS('background-image-resize', 6);
            }
        }

        // علامة مائية: نص برقم المستند دايمًا + شعار الجامعة (في النسخة الكاملة).
        if ($docState === 'revoked') {
            $mpdf->SetWatermarkText('REVOKED', 0.12);
        } elseif ($docState === 'expired') {
            $mpdf->SetWatermarkText('EXPIRED', 0.1);
        } else {
            $mpdf->SetWatermarkText('UIPE · ' . $ctx['doc_no'], 0.08);
        }
        $mpdf->showWatermarkText = true;
        if (!$safe && !$docState && !empty($ctx['logo']['file']) && preg_match('/\.(png|jpe?g)$/i', (string) $ctx['logo']['file'])) {
            $mpdf->SetWatermarkImage($ctx['logo']['file'], 0.07, [105, 105], 'P');
            $mpdf->showWatermarkImage = true;
        }

        $mpdf->SetHTMLFooter((!empty($ctx['diag']) ? '<div dir="ltr" style="font-size:4.5pt;color:#b42318">[render:' . $this->esc($mode) . '] ' . $this->esc((string) $ctx['diag']) . '</div>' : '') . '<table width="100%" style="font-size:7pt;color:#667"><tr><td dir="ltr">' . $this->esc($ctx['doc_no']) . '</td><td align="center">UIPE · ' . $this->esc($this->t($lang === 'both' ? 'ar' : $lang, 'مستند إلكتروني رسمي', 'Official electronic document')) . '</td><td align="right" dir="ltr">{PAGENO} / {nbpg}</td></tr></table>');
        $mpdf->WriteHTML('<style>' . $this->css() . '</style>', \Mpdf\HTMLParserMode::HEADER_CSS);
        $copies = max(1, (int) ($ctx['copies'] ?? 1));
        for ($i = 1; $i <= $copies; $i++) {
            $mpdf->AddPage();
            if ($safe && $mode !== 'bare') {
                try {
                    $mpdf->WriteFixedPosHTML($this->frame(), 6, 6, 198, 285, 'visible');
                } catch (\Throwable $e) {
                }
            }
            $mpdf->WriteHTML($this->html($snap, $lang, $docState, ['copy_no' => $i] + $ctx), \Mpdf\HTMLParserMode::HTML_BODY);
        }
        $mpdf->Output($path, \Mpdf\Output\Destination::FILE);
    }
}
