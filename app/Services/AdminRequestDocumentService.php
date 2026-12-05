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
    ];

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
            ->first(['s.user_id', 's.student_number', 's.academic_year', 's.current_semester', 's.study_start_date', 's.expected_graduation_date', 's.gpa',
                'u.full_name', 'u.name_ar', 'u.name_en', 'p.national_id', 'p.gender', 'p.birth_date', 'p.birth_place', 'p.nationality',
                'f.name_ar as fac_ar', 'f.name_en as fac_en', 'd.name_ar as dep_ar', 'd.name_en as dep_en', 'pr.name_ar as prog_ar', 'pr.name_en as prog_en']);
        $uni = DB::table('universities')->where('id', $r->university_id)->first();

        $snap = [
            'version' => 2,
            'issued_on' => date('Y-m-d'),
            'academic_year' => $this->academicYear(),
            'student' => [
                'user_id' => isset($st->user_id) ? (int) $st->user_id : null,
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
            'request' => ['ref_no' => $r->ref_no, 'type' => $r->type, 'purpose' => $r->purpose, 'copies' => (int) $r->copies, 'created_at' => (string) $r->created_at],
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

    /** عدد المستحقات غير المسدّدة (من غير رسوم الطلبات الإدارية نفسها). */
    public function outstanding(int $studentId): int
    {
        return (int) DB::table('student_fees')->where('student_id', $studentId)->whereIn('status', ['unpaid', 'partial'])
            ->whereNotIn('fee_item_id', DB::table('fee_items')->where('source', 'admin_req')->select('id'))->count();
    }

    // ================================================================ images

    /** @return array{data:string,file:string}|null */
    private function image(?string $path): ?array
    {
        $rel = $path ? SafePath::clean((string) $path) : null;
        if (!$rel) {
            return null;
        }
        $full = FileUploadService::diskDir(dirname($rel)) . '/' . basename($rel);
        $ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
        if (!is_file($full) || filesize($full) > 2 * 1024 * 1024 || !in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true)) {
            return null;
        }
        return ['data' => 'data:image/' . ($ext === 'jpg' ? 'jpeg' : $ext) . ';base64,' . base64_encode((string) file_get_contents($full)), 'file' => $full];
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

    /** صفوف جدول البيانات: [labelKey, ar value, en value]. */
    private function dataRows(string $type, array $snap): array
    {
        $s = $snap['student'];
        $row = fn (string $k, $ar, $en = null) => ($ar === null || $ar === '') && ($en === null || $en === '') ? null : [$k, (string) ($ar ?? $en), (string) ($en ?? $ar)];
        $rows = [
            $row('name', $s['name_ar'] ?: $s['full_name'], $s['name_en'] ?: $s['full_name']),
            $row('number', $s['number'], $s['number']),
        ];
        if ($type !== 'transcript') {
            $rows[] = $row('nid', $s['national_id'], $s['national_id']);
        }
        $rows[] = $row('faculty', $s['faculty_ar'], $s['faculty_en']);
        $rows[] = $row('department', $s['department_ar'], $s['department_en']);
        $rows[] = $row('program', $s['program_ar'], $s['program_en']);
        $rows[] = $row('year', $this->yearLabel($s['year'] ?? null, 'ar'), $this->yearLabel($s['year'] ?? null, 'en'));
        if (in_array($type, ['enrollment_certificate', 'statement', 'military_deferment'], true)) {
            $rows[] = $row('semester', $s['semester'] ? (string) $s['semester'] : null, $s['semester'] ? (string) $s['semester'] : null);
        }
        $rows[] = $row('ay', $snap['academic_year'], $snap['academic_year']);
        if (in_array($type, ['military_deferment', 'enrollment_certificate', 'statement'], true) && !empty($s['study_start'])) {
            $rows[] = $row('start', $this->d($s['study_start']), $this->d($s['study_start']));
        }
        if (in_array($type, ['military_deferment', 'enrollment_certificate'], true) && !empty($s['expected_graduation'])) {
            $rows[] = $row('grad', $this->d($s['expected_graduation']), $this->d($s['expected_graduation']));
        }
        if (in_array($type, ['enrollment_certificate', 'military_deferment', 'good_conduct'], true)) {
            $rows[] = $row('gender', $this->gender($s['gender'] ?? null, 'ar'), $this->gender($s['gender'] ?? null, 'en'));
            $rows[] = $row('dob', !empty($s['birth_date']) ? $this->d($s['birth_date']) : null, !empty($s['birth_date']) ? $this->d($s['birth_date']) : null);
            $rows[] = $row('pob', $s['birth_place'] ?? null, $s['birth_place'] ?? null);
            $rows[] = $row('nat', $s['nationality'] ?? null, $s['nationality'] ?? null);
        }
        if ($type === 'transcript') {
            $rows[] = $row('gpa', $s['gpa'] !== null ? (string) $s['gpa'] : null, $s['gpa'] !== null ? (string) $s['gpa'] : null);
            $rows[] = $row('hours', isset($s['earned_hours']) ? (string) $s['earned_hours'] : null, isset($s['earned_hours']) ? (string) $s['earned_hours'] : null);
        } else {
            $rows[] = $row('status', self::L['enrolled'][0], self::L['enrolled'][1]);
        }
        if (!empty($snap['request']['purpose']) && $type !== 'statement') {
            $rows[] = $row('purpose', $snap['request']['purpose'], $snap['request']['purpose']);
        }
        return array_values(array_filter($rows));
    }

    private function dataTable(string $type, array $snap, string $lang): string
    {
        $rows = $this->dataRows($type, $snap);
        $both = $lang === 'both';
        $o = '<table class="kv" width="100%" cellspacing="0" cellpadding="0">';
        $i = 0;
        foreach ($rows as [$k, $ar, $en]) {
            $z = ($i++ % 2) ? ' class="z"' : '';
            if ($both) {
                $o .= "<tr{$z}><td class=\"kl\" dir=\"rtl\" width=\"24%\">" . $this->esc($this->lbl($k, 'ar')) . '</td><td class="kv2" width="52%" align="center">'
                    . '<span dir="rtl">' . $this->esc($ar) . '</span>' . ($ar !== $en ? '<br><span dir="ltr" class="sub">' . $this->esc($en) . '</span>' : '')
                    . '</td><td class="kl" dir="ltr" width="24%" align="left">' . $this->esc($this->lbl($k, 'en')) . '</td></tr>';
            } else {
                $dir = $lang === 'ar' ? 'rtl' : 'ltr';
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
.body { font-size: 10.5pt; line-height: 1.7; margin: 3mm 0 2mm 0; }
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
        $copyTxt = ($ctx['copies'] ?? 1) > 1 ? '<br>' . $this->esc($this->t($lang, 'نسخة', 'Copy') . ' ' . ($ctx['copy_no'] ?? 1) . '/' . $ctx['copies']) : '';
        $o = '<table class="hd" width="100%" cellspacing="0" cellpadding="0"><tr>';
        $o .= '<td width="22%" align="center">' . (!empty($ctx['logo']) ? '<img src="' . $ctx['logo']['data'] . '" style="width:24mm;height:24mm">' : '') . '</td>';
        $o .= '<td width="56%" align="center">'
            . '<div class="uni" dir="rtl">' . $this->esc($u['name_ar'] ?? $u['name_en']) . '</div>'
            . (!empty($u['name_en']) ? '<div class="uni2" dir="ltr">' . $this->esc($u['name_en']) . '</div>' : '')
            . (!empty($fac['faculty_ar']) || !empty($fac['faculty_en']) ? '<div class="fac">' . $this->esc(($fac['faculty_ar'] ?? '') ?: ($fac['faculty_en'] ?? '')) . (!empty($fac['faculty_en']) && !empty($fac['faculty_ar']) ? ' · ' . $this->esc($fac['faculty_en']) : '') . '</div>' : '')
            . '</td>';
        $o .= '<td width="22%" align="center"><table class="meta" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center"><b dir="ltr">' . $this->esc($ctx['doc_no']) . '</b><br>' . $this->esc($this->d($ctx['issued_at'])) . '<br><span dir="ltr">' . $this->esc($snap['request']['ref_no'] ?? '') . '</span>' . $copyTxt . '</td></tr></table></td>';
        return $o . '</tr></table><div class="rule"></div>';
    }

    private function titleBar(string $type, string $lang): string
    {
        $ar = AdminRequestService::DEFAULTS[$type]['ar'] ?? $type;
        $en = AdminRequestService::DEFAULTS[$type]['en'] ?? $type;
        return '<div class="title">' . ($lang !== 'en' ? '<b dir="rtl">' . $this->esc($ar) . '</b>' : '<b dir="ltr">' . $this->esc($en) . '</b>')
            . ($lang === 'both' ? '<br><span dir="ltr" style="font-size:9.5pt;color:#e9d9a6">' . $this->esc($en) . '</span>' : '') . '</div>';
    }

    /** شريط مرجعي تحت العنوان: رقم المستند · تاريخ الإصدار · الصلاحية · رقم الطلب. */
    private function refsBar(array $snap, array $ctx, string $lang): string
    {
        $until = !empty($ctx['valid_until']) ? $this->d((string) $ctx['valid_until']) : $this->t($lang, 'بدون انتهاء', 'No expiry');
        $dir = $lang === 'en' ? 'ltr' : 'rtl';
        return '<table class="refs" width="100%" cellspacing="0" cellpadding="0" dir="' . $dir . '"><tr>'
            . '<td>' . $this->esc($this->t($lang, 'رقم المستند', 'Document no.')) . ': <b dir="ltr">' . $this->esc($ctx['doc_no']) . '</b></td>'
            . '<td align="center">' . $this->esc($this->t($lang, 'تاريخ الإصدار', 'Issued')) . ': <b>' . $this->esc($this->d($ctx['issued_at'])) . '</b></td>'
            . '<td align="' . ($dir === 'rtl' ? 'left' : 'right') . '">' . $this->esc($this->t($lang, 'صالح حتى', 'Valid until')) . ': <b dir="ltr">' . $this->esc($until) . '</b></td>'
            . '</tr></table>';
    }

    /** حلقات الختم الافتراضي كصورة PNG شفافة (GD). بيرجّع null لو GD مش متاح. */
    private function sealPng(): ?string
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
            imageellipse($im, $n / 2, $n / 2, $r * 2, $r * 2, $c);
        };
        $ring(288, 14, $navy);
        $ring(266, 5, $navy);
        $ring(208, 5, $gold);
        for ($i = 0; $i < 48; $i++) {
            $ang = deg2rad($i * 7.5);
            imagefilledellipse($im, (int) ($n / 2 + cos($ang) * 246), (int) ($n / 2 + sin($ang) * 246), 14, 14, $navy);
        }
        ob_start();
        imagepng($im);
        $png = (string) ob_get_clean();
        return 'data:image/png;base64,' . base64_encode($png);
    }

    /** ختم افتراضي (لو الجامعة مرفعتش ختم) — حلقات مزدوجة باسم الجامعة والتاريخ. */
    private function fallbackSeal(array $snap, string $lang): string
    {
        $u = $snap['university'];
        $one = $lang === 'en' ? 'en' : 'ar';
        $name = (string) ($this->pick($u, 'name', $one) ?? '');
        $bg = $this->sealPng();
        $style = 'width:34mm;height:34mm;padding:7.5mm 6.5mm;' . ($bg
            ? 'background-image:url(' . $bg . ');background-repeat:no-repeat;background-position:center;background-image-resize:6;'
            : 'border:0.7mm double ' . self::NAVY . ';');
        return '<table align="center" cellspacing="0" cellpadding="0" style="width:34mm;height:34mm"><tr><td align="center" valign="middle" dir="' . ($one === 'ar' ? 'rtl' : 'ltr') . '" style="' . $style . 'color:' . self::NAVY . ';font-weight:bold">'
            . '<span style="font-size:5pt">' . $this->esc($lang === 'both' ? 'OFFICIAL SEAL · الختم الرسمي' : ($one === 'ar' ? 'الختم الرسمي' : 'OFFICIAL SEAL')) . '</span><br>'
            . '<span style="font-size:7pt">' . $this->esc(mb_substr($name, 0, 48)) . '</span><br>'
            . '<span style="font-size:5pt;color:' . self::GOLD . '">' . $this->esc($this->d($snap['issued_on'] ?? null)) . '</span></td></tr></table>';
    }

    private function signatures(array $snap, array $ctx, string $lang): string
    {
        $u = $snap['university'];
        $iss = $snap['issuer'] ?? [];
        $both = $lang === 'both';
        $one = $lang === 'en' ? 'en' : 'ar';
        $deanName = $both ? trim(($u['dean_name_ar'] ?? '') . (!empty($u['dean_name_en']) ? ' / ' . $u['dean_name_en'] : '')) : (string) ($this->pick($u, 'dean_name', $one) ?? '');
        $deanTitle = $both ? trim(($u['dean_title_ar'] ?? '') . (!empty($u['dean_title_en']) ? ' / ' . $u['dean_title_en'] : '')) : (string) ($this->pick($u, 'dean_title', $one) ?? '');
        $issName = (string) ($this->pick($iss, 'name', $one) ?? '');
        $roleTxt = ($iss['role'] ?? '') === 'faculty' ? ($both ? 'مسؤول الكلية / Faculty office' : ($one === 'ar' ? 'اعتماد الكلية' : 'Faculty office'))
            : ($both ? 'اعتماد الجامعة / University registrar' : ($one === 'ar' ? 'اعتماد الجامعة' : 'University registrar'));
        $sig = fn (?array $img, int $h) => $img ? '<img src="' . $img['data'] . '" style="height:' . $h . 'mm">' : '<div style="height:' . $h . 'mm"></div>';

        return '<table class="sig" width="100%" cellspacing="0" cellpadding="0" style="margin-top:6mm"><tr>'
            . '<td width="34%">' . $sig($ctx['signature'] ?? null, 15) . '<div class="line"><b>' . $this->esc($issName ?: '—') . '</b><br>' . $this->esc($roleTxt) . '</div></td>'
            . '<td width="32%" align="center">' . (!empty($ctx['stamp']) ? '<img src="' . $ctx['stamp']['data'] . '" style="width:34mm;height:34mm">' : $this->fallbackSeal($snap, $lang)) . '</td>'
            . '<td width="34%">' . $sig($ctx['dean_signature'] ?? null, 15) . '<div class="line"><b>' . $this->esc($deanName ?: '—') . '</b><br>' . $this->esc($deanTitle ?: ($both ? 'رئيس الجامعة / University President' : ($one === 'ar' ? 'رئيس الجامعة' : 'University President'))) . '</div></td>'
            . '</tr></table>';
    }

    private function securityBlock(array $ctx, string $lang): string
    {
        $until = !empty($ctx['valid_until']) ? $this->d((string) $ctx['valid_until']) : $this->t($lang, 'بدون انتهاء', 'No expiry');
        $micro = str_repeat('UIPE · ' . $ctx['doc_no'] . ' · ' . ($ctx['student_no'] ?? '') . ' · ', 4);
        return '<table class="qr" width="100%" cellspacing="0" cellpadding="0" style="margin-top:5mm"><tr>'
            . '<td width="24%" align="center"><barcode code="' . $this->esc($ctx['verify_url']) . '" type="QR" class="barcode" size="0.95" error="M" disableborder="1" /></td>'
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
            . '<div class="micro" style="margin-top:2mm">' . $this->esc($micro) . '</div>';
    }

    /** صندوق صورة الطالب 4×6 (بيظهر جنب جدول البيانات). */
    private function photoCell(array $ctx): string
    {
        if (empty($ctx['photo'])) {
            return '';
        }
        return '<td style="width:31mm" valign="top" align="center"><div class="photo"><img src="' . $ctx['photo']['data'] . '" style="width:27mm;height:36mm"></div></td>';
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

    /** إطار مزدوج بيتكرر في كل صفحة (بيتحط في الـ header عشان يظهر حتى لو المستند أكتر من صفحة). */
    private function frame(): string
    {
        return '<div style="position:absolute;left:6mm;top:6mm;width:198mm;height:285mm;border:0.7mm solid ' . self::NAVY . '"></div>'
            . '<div style="position:absolute;left:8.5mm;top:8.5mm;width:193mm;height:280mm;border:0.2mm solid ' . self::GOLD . '"></div>';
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
        $o .= $this->securityBlock($ctx, $lang);
        return $o;
    }

    // ================================================================ pdf

    /**
     * يبني ملف PDF ويرجّع مساره. بيجمّع الصور من الـ DB وبعدين render().
     */
    public function pdf(object $r, array $snap, string $lang, ?string $docState, string $verifyUrl): string
    {
        $dir = storage_path('app/tmp');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $path = $dir . '/adminreq_' . (int) $r->id . '_' . date('Ymd_His') . '.pdf';
        $uni = DB::table('universities')->where('id', $r->university_id)->first(['logo_path', 'signature_path', 'stamp_path', 'dean_signature_path', 'official_name_en', 'official_name_ar']);

        $photo = null;
        try {
            $uid = (int) ($snap['student']['user_id'] ?? 0);
            if ($uid) {
                $photo = $this->image(app(ProfilePhotoService::class)->idPhotoFor($uid));
            }
        } catch (\Throwable $e) {
            $photo = null;
        }

        $ctx = [
            'logo' => $this->image($uni->logo_path ?? null), 'signature' => $this->image($uni->signature_path ?? null),
            'stamp' => $this->image($uni->stamp_path ?? null), 'dean_signature' => $this->image($uni->dean_signature_path ?? null), 'photo' => $photo,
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
        foreach ($this->dataRows((string) $r->type, $snap) as [$k, $a, $e]) {
            $rows[] = [$this->lbl($k, $ar ? 'ar' : 'en'), $ar ? $a : $e];
        }
        $rows[] = [$ar ? 'رقم المستند' : 'Document no.', $r->document_no];
        $rows[] = [$ar ? 'رابط التحقق' : 'Verify at', $verifyUrl];
        PdfWriter::writeTable($path, AdminRequestService::DEFAULTS[$r->type][$ar ? 'ar' : 'en'] ?? (string) $r->type, [$ar ? 'البند' : 'Item', $ar ? 'القيمة' : 'Value'], $rows, $ar);
        return $path;
    }

    /**
     * الرسم الفعلي بـ mPDF (من غير DB). بيرجّع false لو mPDF مش موجود أو فشل.
     *
     * @param array<string,mixed> $ctx logo/signature/stamp/dean_signature/photo (array|null) + doc_no, issued_at, valid_until, student_no, copies, verify_url, author, tmp_dir?
     */
    public function render(string $path, array $snap, string $lang, ?string $docState, array $ctx): bool
    {
        if (!class_exists(\Mpdf\Mpdf::class)) {
            return false;
        }
        try {
            $tmp = $ctx['tmp_dir'] ?? (function_exists('storage_path') ? storage_path('app/mpdf') : sys_get_temp_dir() . '/mpdf');
            if (!is_dir($tmp)) {
                @mkdir($tmp, 0775, true);
            }
            $mpdf = new \Mpdf\Mpdf([
                'mode' => 'utf-8', 'format' => 'A4', 'margin_left' => 16, 'margin_right' => 16, 'margin_top' => 13, 'margin_bottom' => 20, 'margin_footer' => 9,
                'default_font' => 'dejavusans', 'default_font_size' => 10, 'autoScriptToLang' => true, 'autoLangToFont' => true,
                'tempDir' => is_dir($tmp) ? $tmp : sys_get_temp_dir(),
            ]);
            $type = (string) ($snap['request']['type'] ?? '');
            $mpdf->SetTitle((string) $ctx['doc_no']);
            $mpdf->SetAuthor((string) ($ctx['author'] ?? ''));
            $mpdf->SetSubject(AdminRequestService::DEFAULTS[$type]['en'] ?? $type);
            $mpdf->SetCreator('Unified Integrated Platform Ecosystem');
            try {
                $mpdf->SetProtection(['print', 'print-highres', 'copy'], '', bin2hex(random_bytes(8)));   // يتطبع ويتنسخ منه بس ما يتعدّلش
            } catch (\Throwable $e) {
            }
            try {
                if ($docState === 'revoked') {
                    $mpdf->SetWatermarkText('REVOKED', 0.12);
                    $mpdf->showWatermarkText = true;
                } elseif ($docState === 'expired') {
                    $mpdf->SetWatermarkText('EXPIRED', 0.1);
                    $mpdf->showWatermarkText = true;
                } elseif (!empty($ctx['logo'])) {
                    $mpdf->SetWatermarkImage($ctx['logo']['data'], 0.07, [105, 105], 'P');
                    $mpdf->showWatermarkImage = true;
                } else {
                    $mpdf->SetWatermarkText('UIPE', 0.06);
                    $mpdf->showWatermarkText = true;
                }
            } catch (\Throwable $e) {
                @error_log('[AdminRequestDoc] watermark skipped: ' . $e->getMessage());
            }
                        $mpdf->SetHTMLFooter($this->frame() . '<table width="100%" style="font-size:7pt;color:#667"><tr><td dir="ltr">' . $this->esc($ctx['doc_no']) . '</td><td align="center">UIPE · ' . $this->esc($this->t($lang === 'both' ? 'ar' : $lang, 'مستند إلكتروني رسمي', 'Official electronic document')) . '</td><td align="right" dir="ltr">{PAGENO} / {nbpg}</td></tr></table>');
            $mpdf->WriteHTML('<style>' . $this->css() . '</style>', \Mpdf\HTMLParserMode::HEADER_CSS);
            $copies = max(1, (int) ($ctx['copies'] ?? 1));
            for ($i = 1; $i <= $copies; $i++) {
                $mpdf->AddPage();
                $mpdf->WriteHTML($this->html($snap, $lang, $docState, ['copy_no' => $i] + $ctx), \Mpdf\HTMLParserMode::HTML_BODY);
            }
            $mpdf->Output($path, \Mpdf\Output\Destination::FILE);
            return true;
        } catch (\Throwable $e) {
            @error_log('[AdminRequestDoc] mPDF failed: ' . $e->getMessage());
            return false;
        }
    }
}
