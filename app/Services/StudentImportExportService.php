<?php

namespace App\Services;

use App\Repositories\DepartmentRepository;
use App\Repositories\FacultyRepository;
use App\Repositories\StudentGroupRepository;
use App\Repositories\StudentRepository;
use App\Support\BilingualName;
use App\Support\DisposableEmail;
use App\Support\Forms\EgyptianNationalId;
use App\Support\Forms\EgyptianPhone;
use Illuminate\Support\Facades\DB;

/**
 * استيراد/تصدير الطلاب بالجملة (لوحة الجامعة + الكلية) — مصدر واحد لكل أعمدة الطالب:
 *
 *  - analyze()  : معاينة (dry-run) — بتفحص كل صف (إيميل/أسماء/رقم جامعي/كلية/قسم/مجموعة/الرقم القومي/تليفونات/تواريخ/قيم الاختيارات)
 *                 وبتكتشف التكرار جوه الملف ومع الداتا الموجودة، من غير ما تكتب أي حاجة في قاعدة البيانات.
 *  - import()   : التنفيذ — نفس الفحص بالظبط (على الداتا الحالية وقت التنفيذ) وبعدين invite() + حفظ البيانات الشخصية صف صف،
 *                 وكل صف نتيجته مستقلة (فشل صف أو فشل حفظ البيانات الشخصية بعد إنشاء الحساب بيتبلّغ عنه، مش بيوقّف الباقي).
 *                 strict=true: لو فيه أي صف غلط مفيش ولا صف بيتنفّذ.
 *  - exportData(): تصدير الطلاب الموجودين (بنفس فلاتر القائمة أو المختارين بس) بالأعمدة المطلوبة.
 *  - template*(): قالب الاستيراد (كل الأعمدة + شيت إرشادات).
 *
 * الهيدر بيتقبل اسم العمود بالإنجليزي (name_ar) أو بالعربي (الاسم بالعربي) أو أي اسم بديل — فالملف المصدَّر يتعاد استيراده زي ما هو.
 * $scope = ['role'=>'university'|'faculty','universityId'=>int,'facultyId'=>?int,'userId'=>int]
 */
class StudentImportExportService
{
    public const MAX_IMPORT_ROWS = 1000;
    public const MAX_EXPORT_ROWS = 50000;

    /** الحد الأقصى لأطوال النصوص (نفس StudentFileService::TEXT). */
    private const TEXT_MAX = [
        'passport_number' => 30, 'nationality' => 60, 'birth_place' => 120, 'governorate' => 80,
        'father_name' => 150, 'father_job' => 120, 'mother_name' => 150,
        'guardian_name' => 150, 'guardian_relation' => 60, 'emergency_name' => 150,
        'address' => 300, 'city' => 100, 'residence_governorate' => 80,
        'admission_type' => 40, 'secondary_certificate' => 80, 'secondary_school' => 150, 'notes' => 3000,
    ];
    private const PHONE_KEYS = ['father_phone', 'mother_phone', 'guardian_phone', 'emergency_phone', 'alt_phone'];

    /** القيم المسموحة للحقول الاختيارية: key => [قيمة => [عربي, إنجليزي, أسماء بديلة...]] */
    private const ENUMS = [
        'gender' => ['male' => ['ذكر', 'Male', 'm', 'ولد', 'رجل'], 'female' => ['أنثى', 'Female', 'f', 'بنت', 'سيدة']],
        'religion' => ['muslim' => ['مسلم', 'Muslim', 'الإسلام', 'اسلام', 'مسلمة'], 'christian' => ['مسيحي', 'Christian', 'قبطي', 'مسيحية'], 'other' => ['أخرى', 'Other', 'آخر']],
        'military_status' => [
            'completed' => ['أدّى الخدمة', 'Completed', 'اتم الخدمة', 'أنهى الخدمة'],
            'exempted' => ['معفى', 'Exempted', 'اعفاء'],
            'postponed' => ['مؤجّل', 'Postponed', 'تأجيل'],
            'not_required' => ['غير مطلوب', 'Not required', 'not_required', 'لا ينطبق'],
        ],
        'marital_status' => [
            'single' => ['أعزب', 'Single', 'عزباء'], 'married' => ['متزوج', 'Married', 'متزوجة'],
            'divorced' => ['مطلّق', 'Divorced', 'مطلقة'], 'widowed' => ['أرمل', 'Widowed', 'أرملة'],
        ],
    ];

    /**
     * تعريف الأعمدة. g = المجموعة، ar/en = الاسم، req = مطلوب، ex = مثال، na/ne = ملاحظة عربي/إنجليزي، al = أسماء بديلة للهيدر.
     */
    private const COLS = [
        'name_ar' => ['g' => 'account', 'ar' => 'الاسم بالعربي', 'en' => 'Arabic name', 'req' => true, 'ex' => 'أحمد محمد علي حسن', 'na' => 'مطلوب — اسم عربي كامل', 'ne' => 'Required — full Arabic name', 'al' => ['arabic_name', 'الاسم_عربي', 'اسم الطالب بالعربي']],
        'name_en' => ['g' => 'account', 'ar' => 'الاسم بالإنجليزي', 'en' => 'English name', 'req' => true, 'ex' => 'Ahmed Mohamed Ali Hassan', 'na' => 'مطلوب — اسم إنجليزي كامل', 'ne' => 'Required — full English name', 'al' => ['english_name', 'الاسم_انجليزي', 'اسم الطالب بالإنجليزي']],
        'email' => ['g' => 'account', 'ar' => 'البريد الإلكتروني', 'en' => 'Email', 'req' => true, 'ex' => 'ahmed.hassan@example.com', 'na' => 'مطلوب — يجب أن يكون جديدًا على المنصة', 'ne' => 'Required — must be new on the platform', 'al' => ['e-mail', 'الايميل', 'الإيميل', 'بريد']],
        'phone' => ['g' => 'account', 'ar' => 'موبايل الطالب', 'en' => 'Student mobile', 'req' => false, 'ex' => '01012345678', 'na' => 'موبايل مصري صحيح (010/011/012/015)', 'ne' => 'Valid Egyptian mobile (010/011/012/015)', 'al' => ['mobile', 'تليفون الطالب', 'رقم الموبايل', 'الموبايل', 'تليفون']],
        'password' => ['g' => 'account', 'ar' => 'كلمة السر', 'en' => 'Password', 'req' => false, 'ex' => '', 'na' => 'اختياري (8 أحرف على الأقل) — إذا تُرك فارغًا تُولَّد كلمة سر', 'ne' => 'Optional (min 8 chars) — generated when empty', 'al' => ['pass', 'الباسورد', 'كلمة المرور']],
        'student_number' => ['g' => 'account', 'ar' => 'الرقم الجامعي', 'en' => 'Student number', 'req' => false, 'ex' => '26100014', 'na' => 'اختياري — ما يتكررش في الجامعة', 'ne' => 'Optional — unique within the university', 'al' => ['student_id', 'رقم الطالب', 'كود الطالب', 'الكود']],

        'faculty' => ['g' => 'academic', 'ar' => 'الكلية', 'en' => 'Faculty', 'req' => false, 'ex' => 'علوم الحاسب', 'na' => 'اسم الكلية (عربي/إنجليزي) أو رقمها — حساب الكلية بيتجاهله', 'ne' => 'Faculty name (Arabic/English) or id — ignored for faculty accounts', 'al' => ['faculty_id']],
        'department' => ['g' => 'academic', 'ar' => 'القسم', 'en' => 'Department', 'req' => false, 'ex' => 'نظم المعلومات', 'na' => 'يجب أن يكون قسمًا موجودًا في الكلية', 'ne' => 'Must be an existing department of the faculty', 'al' => ['department_id', 'dept']],
        'academic_year' => ['g' => 'academic', 'ar' => 'الفرقة / السنة الدراسية', 'en' => 'Academic year', 'req' => false, 'ex' => '1', 'na' => 'رقم من 1 لـ 12', 'ne' => 'A number from 1 to 12', 'al' => ['year', 'الفرقة', 'السنة_الدراسية', 'السنة']],
        'current_semester' => ['g' => 'academic', 'ar' => 'الفصل الدراسي', 'en' => 'Semester', 'req' => false, 'ex' => '1', 'na' => 'رقم من 1 لـ 20', 'ne' => 'A number from 1 to 20', 'al' => ['semester', 'الترم', 'الفصل']],
        'group' => ['g' => 'academic', 'ar' => 'المجموعة', 'en' => 'Group', 'req' => false, 'ex' => '', 'na' => 'اسم مجموعة موجودة (أو رقمها)', 'ne' => 'An existing group name (or id)', 'al' => ['group_id', 'مجموعة', 'الفريق']],
        'study_start_date' => ['g' => 'academic', 'ar' => 'تاريخ بدء الدراسة', 'en' => 'Study start date', 'req' => false, 'ex' => '2026-09-20', 'na' => 'YYYY-MM-DD أو DD/MM/YYYY', 'ne' => 'YYYY-MM-DD or DD/MM/YYYY', 'al' => ['start_date']],

        'national_id' => ['g' => 'identity', 'ar' => 'الرقم القومي', 'en' => 'National ID', 'req' => false, 'ex' => '30601011234567', 'na' => '14 رقم — منه بيتحدد تاريخ الميلاد والنوع والمحافظة', 'ne' => '14 digits — derives birth date, gender and governorate', 'al' => ['nid', 'national_no', 'الرقم_القومي']],
        'gender' => ['g' => 'identity', 'ar' => 'النوع', 'en' => 'Gender', 'req' => false, 'ex' => 'ذكر', 'na' => 'ذكر / أنثى — يُتجاهل إذا كان الرقم القومي موجودًا', 'ne' => 'Male / Female — ignored when a national ID is given', 'al' => ['sex', 'الجنس']],
        'birth_date' => ['g' => 'identity', 'ar' => 'تاريخ الميلاد', 'en' => 'Birth date', 'req' => false, 'ex' => '', 'na' => 'يُتجاهل إذا كان الرقم القومي موجودًا', 'ne' => 'Ignored when a national ID is given', 'al' => ['dob', 'date_of_birth', 'birthdate']],
        'governorate' => ['g' => 'identity', 'ar' => 'محافظة الميلاد', 'en' => 'Birth governorate', 'req' => false, 'ex' => '', 'na' => 'يُتجاهل إذا كان الرقم القومي موجودًا', 'ne' => 'Ignored when a national ID is given', 'al' => ['birth_governorate', 'المحافظة']],
        'birth_place' => ['g' => 'identity', 'ar' => 'محل الميلاد', 'en' => 'Place of birth', 'req' => false, 'ex' => 'بني سويف', 'na' => '', 'ne' => '', 'al' => ['place_of_birth']],
        'nationality' => ['g' => 'identity', 'ar' => 'الجنسية', 'en' => 'Nationality', 'req' => false, 'ex' => 'مصري', 'na' => '', 'ne' => '', 'al' => []],
        'religion' => ['g' => 'identity', 'ar' => 'الديانة', 'en' => 'Religion', 'req' => false, 'ex' => 'مسلم', 'na' => 'مسلم / مسيحي / أخرى', 'ne' => 'Muslim / Christian / Other', 'al' => []],
        'passport_number' => ['g' => 'identity', 'ar' => 'رقم جواز السفر', 'en' => 'Passport no.', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => ['passport']],

        'father_name' => ['g' => 'family', 'ar' => 'اسم الأب', 'en' => "Father's name", 'req' => false, 'ex' => 'محمد علي حسن', 'na' => '', 'ne' => '', 'al' => ['father']],
        'father_job' => ['g' => 'family', 'ar' => 'وظيفة الأب', 'en' => "Father's job", 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => []],
        'father_phone' => ['g' => 'family', 'ar' => 'تليفون الأب', 'en' => "Father's phone", 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => []],
        'father_national_id' => ['g' => 'family', 'ar' => 'الرقم القومي للأب', 'en' => "Father's national ID", 'req' => false, 'ex' => '', 'na' => '14 رقم', 'ne' => '14 digits', 'al' => []],
        'mother_name' => ['g' => 'family', 'ar' => 'اسم الأم', 'en' => "Mother's name", 'req' => false, 'ex' => 'فاطمة أحمد', 'na' => '', 'ne' => '', 'al' => ['mother']],
        'mother_phone' => ['g' => 'family', 'ar' => 'تليفون الأم', 'en' => "Mother's phone", 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => []],
        'guardian_name' => ['g' => 'family', 'ar' => 'اسم ولي الأمر', 'en' => 'Guardian name', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => ['guardian']],
        'guardian_relation' => ['g' => 'family', 'ar' => 'صلة القرابة', 'en' => 'Relation', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => ['relation']],
        'guardian_phone' => ['g' => 'family', 'ar' => 'تليفون ولي الأمر', 'en' => 'Guardian phone', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => []],
        'emergency_name' => ['g' => 'family', 'ar' => 'جهة اتصال الطوارئ', 'en' => 'Emergency contact', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => []],
        'emergency_phone' => ['g' => 'family', 'ar' => 'تليفون الطوارئ', 'en' => 'Emergency phone', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => []],

        'address' => ['g' => 'contact', 'ar' => 'العنوان', 'en' => 'Address', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => []],
        'city' => ['g' => 'contact', 'ar' => 'المدينة', 'en' => 'City', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => []],
        'residence_governorate' => ['g' => 'contact', 'ar' => 'محافظة الإقامة', 'en' => 'Residence governorate', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => []],
        'alt_phone' => ['g' => 'contact', 'ar' => 'تليفون آخر', 'en' => 'Alternative phone', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => ['تليفون بديل']],

        'military_status' => ['g' => 'legal', 'ar' => 'الموقف من التجنيد', 'en' => 'Military status', 'req' => false, 'ex' => '', 'na' => 'أدّى الخدمة / معفى / مؤجّل / غير مطلوب', 'ne' => 'Completed / Exempted / Postponed / Not required', 'al' => ['military']],
        'marital_status' => ['g' => 'legal', 'ar' => 'الحالة الاجتماعية', 'en' => 'Marital status', 'req' => false, 'ex' => 'أعزب', 'na' => 'أعزب / متزوج / مطلّق / أرمل', 'ne' => 'Single / Married / Divorced / Widowed', 'al' => ['marital']],

        'admission_type' => ['g' => 'admission', 'ar' => 'نوع القبول', 'en' => 'Admission type', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => []],
        'secondary_certificate' => ['g' => 'admission', 'ar' => 'الشهادة الثانوية', 'en' => 'Secondary certificate', 'req' => false, 'ex' => 'ثانوية عامة', 'na' => '', 'ne' => '', 'al' => []],
        'secondary_year' => ['g' => 'admission', 'ar' => 'سنة الثانوية', 'en' => 'Secondary year', 'req' => false, 'ex' => '2026', 'na' => 'من 1980 للسنة الجاية', 'ne' => 'From 1980 to next year', 'al' => []],
        'secondary_score' => ['g' => 'admission', 'ar' => 'مجموع الثانوية', 'en' => 'Secondary score', 'req' => false, 'ex' => '', 'na' => 'من 0 لـ 1000', 'ne' => '0 to 1000', 'al' => []],
        'secondary_percentage' => ['g' => 'admission', 'ar' => 'النسبة المئوية', 'en' => 'Secondary %', 'req' => false, 'ex' => '', 'na' => 'من 0 لـ 100', 'ne' => '0 to 100', 'al' => ['percentage']],
        'secondary_school' => ['g' => 'admission', 'ar' => 'مدرسة الثانوية', 'en' => 'Secondary school', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => []],
        'notes' => ['g' => 'admission', 'ar' => 'ملاحظات', 'en' => 'Notes', 'req' => false, 'ex' => '', 'na' => '', 'ne' => '', 'al' => []],
    ];

    /** أعمدة للتصدير بس (مش بتتستورد). */
    private const EXTRA_COLS = [
        'status' => ['ar' => 'حالة الحساب', 'en' => 'Account status'],
        'invitation' => ['ar' => 'حالة الدعوة', 'en' => 'Invitation'],
        'gpa' => ['ar' => 'المعدل التراكمي', 'en' => 'GPA'],
        'expected_graduation_date' => ['ar' => 'تاريخ التخرج المتوقع', 'en' => 'Expected graduation'],
        'last_login_at' => ['ar' => 'آخر دخول', 'en' => 'Last login'],
        'created_at' => ['ar' => 'تاريخ الإضافة', 'en' => 'Created at'],
    ];

    private const EXPORT_BASIC = ['student_number', 'name_ar', 'name_en', 'email', 'phone', 'status', 'faculty', 'department', 'academic_year', 'current_semester', 'group'];
    private const STATUS_LABELS = ['active' => ['نشط', 'Active'], 'inactive' => ['غير نشط', 'Inactive'], 'suspended' => ['موقوف', 'Suspended']];
    private const INVITE_LABELS = ['n/a' => ['—', '—'], 'pending' => ['دعوة معلّقة', 'Pending'], 'expired' => ['دعوة منتهية', 'Expired'], 'accepted' => ['مقبولة', 'Accepted']];

    /** @var array<string,string>|null */
    private static ?array $aliasMap = null;

    public function __construct(
        private StudentManagementService $management,
        private StudentFileService $files,
        private StudentRepository $students,
        private FacultyRepository $faculties,
        private DepartmentRepository $departments,
        private StudentGroupRepository $groups,
        private AuditLogService $audit
    ) {
    }

    // ================================================================= helpers

    private function t(string $l, string $ar, string $en): string
    {
        return $l === 'ar' ? $ar : $en;
    }

    private static function normText(string $s): string
    {
        $s = str_replace("\xEF\xBB\xBF", '', $s);
        $s = mb_strtolower(trim($s));
        $s = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $s) ?? $s; // تشكيل + تطويل
        return strtr($s, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي']);
    }

    private static function normKey(string $s): string
    {
        $s = self::normText($s);
        $s = preg_replace('/[\s\-\.\/\(\)\*:]+/u', '_', $s) ?? $s;
        return trim($s, '_');
    }

    /** أرقام عربية/فارسية → لاتينية. */
    private static function latin(string $s): string
    {
        return strtr($s, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', '٬' => '',
        ]);
    }

    /** خلية رقمية جاية من إكسل: 2.9E+13 / 2024.0 / أرقام عربي → نص أرقام نضيف. */
    private static function numStr(string $s): string
    {
        $s = self::latin(trim($s));
        if (preg_match('/^\d+(\.\d+)?[eE]\+?\d+$/', $s)) {
            return sprintf('%.0f', (float) $s);
        }
        if (preg_match('/^\d+\.0+$/', $s)) {
            return (string) preg_replace('/\.0+$/', '', $s);
        }
        return $s;
    }

    /** تاريخ من نص أو رقم تسلسلي إكسل → Y-m-d أو null لو مش صالح. */
    private static function parseDate(string $raw): ?string
    {
        $s = self::latin(trim($raw));
        if ($s === '') {
            return null;
        }
        if (preg_match('/^\d{5}(\.\d+)?$/', $s) && (float) $s > 10000 && (float) $s < 80000) {
            $s = gmdate('Y-m-d', (int) round(((float) $s - 25569) * 86400));
        }
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})/', $s, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $s, $m)) {
            [$d, $mo, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }
        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    private static function aliasMap(): array
    {
        if (self::$aliasMap !== null) {
            return self::$aliasMap;
        }
        $m = [];
        foreach (self::COLS as $k => $c) {
            foreach (array_merge([$k, $c['ar'], $c['en']], $c['al'] ?? []) as $a) {
                $m[self::normKey((string) $a)] = $k;
            }
        }
        foreach (['name' => 'full_name', 'full_name' => 'full_name', 'الاسم' => 'full_name'] as $a => $k) {
            $m[self::normKey($a)] ??= $k;
        }
        return self::$aliasMap = $m;
    }

    /** @return array{0:array<string,string>,1:string[]} [صف بمفاتيح قياسية, هيدرات مش معروفة] */
    private function canon(array $raw): array
    {
        $map = self::aliasMap();
        $row = [];
        $unknown = [];
        foreach ($raw as $h => $v) {
            $k = $map[self::normKey((string) $h)] ?? null;
            if ($k === null) {
                $unknown[] = (string) $h;
                continue;
            }
            if (!array_key_exists($k, $row) || $row[$k] === '') {
                $row[$k] = trim((string) $v);
            }
        }
        return [$row, $unknown];
    }

    private function enumLookup(string $field, string $raw): ?string
    {
        $needle = self::normText($raw);
        $needle = str_replace(['_', '-'], ' ', $needle);
        foreach (self::ENUMS[$field] as $key => $labels) {
            foreach (array_merge([$key], $labels) as $lab) {
                if (str_replace(['_', '-'], ' ', self::normText((string) $lab)) === $needle) {
                    return $key;
                }
            }
        }
        return null;
    }

    private function enumLabel(string $field, ?string $key, string $l): string
    {
        if ($key === null || $key === '') {
            return '';
        }
        $labels = self::ENUMS[$field][$key] ?? null;
        return $labels ? ($l === 'ar' ? $labels[0] : $labels[1]) : $key;
    }

    /** مطابقة خلية (رقم أو اسم) على قائمة عناصر: id | null (فاضية) | false (مش موجودة). */
    private function matchItem($cell, array $items, callable $names)
    {
        $cell = trim((string) $cell);
        if ($cell === '') {
            return null;
        }
        $cellN = self::normText(self::numStr($cell));
        foreach ($items as $it) {
            $id = is_array($it) ? ($it['id'] ?? null) : $it->id;
            if (ctype_digit($cellN) && (int) $cellN === (int) $id) {
                return (int) $id;
            }
            foreach ($names($it) as $n) {
                if ($n !== null && $n !== '' && self::normText((string) $n) === $cellN) {
                    return (int) $id;
                }
            }
        }
        return false;
    }

    // ================================================================= context (preloaded DB lookups)

    private function buildContext(array $canon, array $scope, string $l): array
    {
        $uid = (int) $scope['universityId'];

        $emails = [];
        $numbers = [];
        $nids = [];
        foreach ($canon as $r) {
            if (($e = mb_strtolower(trim((string) ($r['email'] ?? '')))) !== '') {
                $emails[$e] = true;
            }
            if (($sn = trim((string) ($r['student_number'] ?? ''))) !== '') {
                $numbers[mb_strtolower($sn)] = $sn;
            }
            if (($nid = EgyptianNationalId::normalize(self::numStr((string) ($r['national_id'] ?? ''))))) {
                $nids[$nid] = true;
            }
        }

        $dbEmails = [];
        foreach (array_chunk(array_keys($emails), 500) as $chunk) {
            foreach (DB::table('users')->whereIn('email', $chunk)->pluck('email') as $e) {
                $dbEmails[mb_strtolower((string) $e)] = true; // الصفوف المحذوفة (soft delete) لسه ماسكة الإيميل
            }
        }
        $dbNumbers = [];
        foreach (array_chunk(array_values($numbers), 500) as $chunk) {
            foreach (DB::table('students')->where('university_id', $uid)->whereIn('student_number', $chunk)->pluck('student_number') as $sn) {
                $dbNumbers[mb_strtolower((string) $sn)] = true;
            }
        }
        $dbNids = [];
        foreach (array_chunk(array_keys($nids), 500) as $chunk) {
            $found = DB::table('student_personal_data as p')
                ->join('students as s', 's.id', '=', 'p.student_id')
                ->join('users as u', 'u.id', '=', 's.user_id')
                ->where('s.university_id', $uid)->whereIn('p.national_id', $chunk)
                ->get(['p.national_id', 's.student_number', 'u.full_name']);
            foreach ($found as $f) {
                $dbNids[(string) $f->national_id] = trim($f->full_name . ($f->student_number ? " ({$f->student_number})" : ''));
            }
        }

        return [
            'universityId' => $uid,
            'forcedFacultyId' => $scope['facultyId'] !== null ? (int) $scope['facultyId'] : null,
            'faculties' => $this->faculties->forUniversity($uid),
            'groups' => $this->groups->forUniversityWithCounts($uid),
            'depts' => [],
            'dbEmails' => $dbEmails,
            'dbNumbers' => $dbNumbers,
            'dbNids' => $dbNids,
            'seenEmail' => [], 'seenNumber' => [], 'seenNid' => [],
            'domainProblem' => [],
        ];
    }

    private function emailProblem(string $email, string $l, array &$ctx): ?string
    {
        if ($why = DisposableEmail::problem($email, $l, false)) {
            return $why;
        }
        // فحص الـ DNS مرة واحدة لكل دومين (مش لكل صف) — نفس الفحص اللي invite() بيعمله وقت الحفظ.
        $domain = substr(strrchr($email, '@') ?: '', 1);
        if (!array_key_exists($domain, $ctx['domainProblem'])) {
            try {
                $ctx['domainProblem'][$domain] = DisposableEmail::problem('check@' . $domain, $l, true);
            } catch (\Throwable $e) {
                $ctx['domainProblem'][$domain] = null;
            }
        }
        return $ctx['domainProblem'][$domain];
    }

    // ================================================================= row validation

    /**
     * @return array{row:int,status:string,errors:array,warnings:array,values:array,summary:array,invite:?array,personal:array}
     */
    private function resolveRow(array $row, int $n, array &$ctx, string $l): array
    {
        $errors = [];
        $warnings = [];
        $err = function (string $field, string $msg) use (&$errors) {
            $errors[] = ['field' => $field, 'message' => $msg];
        };
        $warn = function (string $field, string $msg) use (&$warnings) {
            $warnings[] = ['field' => $field, 'message' => $msg];
        };
        $v = fn (string $k): string => trim((string) ($row[$k] ?? ''));
        $values = [];
        $personal = [];

        // ---------------- الحساب
        $email = mb_strtolower($v('email'));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err('email', $this->t($l, 'البريد الإلكتروني ناقص أو غير صالح.', 'Missing or invalid email.'));
        } elseif ($why = $this->emailProblem($email, $l, $ctx)) {
            $err('email', $why);
        } elseif (isset($ctx['seenEmail'][$email])) {
            $err('email', $this->t($l, "البريد مكرر في الملف (أول ظهور في الصف {$ctx['seenEmail'][$email]}).", "Duplicate email in the file (first seen in row {$ctx['seenEmail'][$email]})."));
        } elseif (isset($ctx['dbEmails'][$email])) {
            $err('email', $this->t($l, 'هذا البريد الإلكتروني مسجل بالفعل على المنصة بحساب آخر.', 'This email already has an account on the platform.'));
        }
        if ($email !== '') {
            $ctx['seenEmail'][$email] ??= $n;
        }
        $values['email'] = $email;

        $names = BilingualName::resolve($v('name_ar'), $v('name_en'), $l);
        if (!$names['ok']) {
            $err('name_ar', $this->t($l, 'الاسم بالعربي والإنجليزي مطلوبين (name_ar و name_en): ', 'Arabic and English names are required (name_ar and name_en): ') . implode(' ', $names['errors']));
        }
        $values['name_ar'] = $names['name_ar'] ?? $v('name_ar');
        $values['name_en'] = $names['name_en'] ?? $v('name_en');

        $phone = null;
        if ($v('phone') !== '') {
            $phone = EgyptianPhone::normalize(self::numStr($v('phone')));
            if (!$phone) {
                $err('phone', $this->t($l, 'رقم موبايل الطالب غير صحيح.', 'Invalid student mobile number.'));
            } else {
                $values['phone'] = $phone;
                $personal['phone'] = $phone;
            }
        }

        $password = $v('password');
        if ($password !== '' && mb_strlen($password) < 8) {
            $err('password', $this->t($l, 'كلمة السر يجب ألا تقل عن 8 أحرف.', 'The password must be at least 8 characters.'));
        }
        if ($password !== '') {
            $values['password'] = '••••••••';
        }

        $studentNumber = self::numStr($v('student_number'));
        if ($studentNumber !== '') {
            $key = mb_strtolower($studentNumber);
            if (isset($ctx['seenNumber'][$key])) {
                $err('student_number', $this->t($l, "الرقم الجامعي مكرر في الملف (الصف {$ctx['seenNumber'][$key]}).", "Duplicate student number in the file (row {$ctx['seenNumber'][$key]})."));
            } elseif (isset($ctx['dbNumbers'][$key])) {
                $err('student_number', $this->t($l, 'الرقم الجامعي مستخدم بالفعل لطالب آخر في جامعتك.', 'This student ID is already in use at your university.'));
            }
            $ctx['seenNumber'][$key] ??= $n;
            $values['student_number'] = $studentNumber;
        }

        // ---------------- الأكاديمي
        $facultyId = $ctx['forcedFacultyId'];
        $facNames = fn ($x) => [$x->name_en, $x->name_ar];
        if ($facultyId === null) {
            $f = $this->matchItem($v('faculty'), $ctx['faculties'], $facNames);
            if ($f === false) {
                $err('faculty', $this->t($l, 'الكلية غير موجودة.', 'Faculty not found.'));
            } else {
                $facultyId = $f;
            }
        } elseif ($v('faculty') !== '') {
            $f = $this->matchItem($v('faculty'), $ctx['faculties'], $facNames);
            if ($f !== $facultyId) {
                $warn('faculty', $this->t($l, 'تم تجاهل عمود الكلية: حساب الكلية يستورد لكليته فقط.', 'Faculty column ignored: a faculty account imports into its own faculty only.'));
            }
        }
        if ($facultyId) {
            foreach ($ctx['faculties'] as $fx) {
                if ((int) $fx->id === (int) $facultyId) {
                    $values['faculty'] = $l === 'ar' ? ($fx->name_ar ?: $fx->name_en) : ($fx->name_en ?: $fx->name_ar);
                }
            }
        } elseif ($ctx['forcedFacultyId'] === null && $v('faculty') === '') {
            $warn('faculty', $this->t($l, 'لا توجد كلية — سيُسجَّل الطالب بدون كلية.', 'No faculty — the student will be created without one.'));
        }

        $departmentId = null;
        if ($v('department') !== '') {
            if (!$facultyId) {
                $err('department', $this->t($l, 'حدد الكلية قبل القسم.', 'A faculty is required before a department.'));
            } else {
                $ctx['depts'][$facultyId] ??= $this->departments->forFaculty($facultyId);
                $d = $this->matchItem($v('department'), $ctx['depts'][$facultyId], $facNames);
                if ($d === false || $d === null) {
                    $err('department', $this->t($l, 'القسم غير موجود في هذه الكلية.', 'Department not found in that faculty.'));
                } else {
                    $departmentId = $d;
                    foreach ($ctx['depts'][$facultyId] as $dx) {
                        if ((int) $dx->id === $d) {
                            $values['department'] = $l === 'ar' ? ($dx->name_ar ?: $dx->name_en) : ($dx->name_en ?: $dx->name_ar);
                        }
                    }
                }
            }
        }

        $groupId = null;
        if ($v('group') !== '') {
            $g = $this->matchItem($v('group'), $ctx['groups'], fn ($x) => [$x['name'] ?? null]);
            if ($g === false || $g === null) {
                $err('group', $this->t($l, 'المجموعة غير موجودة.', 'Group not found.'));
            } else {
                $groupId = $g;
                foreach ($ctx['groups'] as $gx) {
                    if ((int) $gx['id'] === $g) {
                        $values['group'] = $gx['name'];
                    }
                }
            }
        }

        $academicYear = null;
        if ($v('academic_year') !== '') {
            $y = self::numStr($v('academic_year'));
            if (!ctype_digit($y) || (int) $y < 1 || (int) $y > 12) {
                $err('academic_year', $this->t($l, 'يجب أن تكون الفرقة رقمًا من 1 إلى 12.', 'Academic year must be a number from 1 to 12.'));
            } else {
                $academicYear = (int) $y;
                $values['academic_year'] = $academicYear;
            }
        }
        $semester = null;
        if ($v('current_semester') !== '') {
            $s = self::numStr($v('current_semester'));
            if (!ctype_digit($s) || (int) $s < 1 || (int) $s > 20) {
                $err('current_semester', $this->t($l, 'يجب أن يكون الفصل الدراسي رقمًا من 1 إلى 20.', 'Semester must be a number from 1 to 20.'));
            } else {
                $semester = (int) $s;
                $values['current_semester'] = $semester;
            }
        }
        $studyStart = null;
        if ($v('study_start_date') !== '') {
            $studyStart = self::parseDate($v('study_start_date'));
            if (!$studyStart) {
                $err('study_start_date', $this->t($l, 'تاريخ بدء الدراسة غير صحيح (YYYY-MM-DD).', 'Invalid study start date (YYYY-MM-DD).'));
            } else {
                $values['study_start_date'] = $studyStart;
            }
        }

        // ---------------- الرقم القومي والهوية
        $nidParsed = null;
        if ($v('national_id') !== '') {
            $nid = EgyptianNationalId::normalize(self::numStr($v('national_id')));
            if (!$nid) {
                $err('national_id', $this->t($l, 'الرقم القومي غير صحيح — يجب أن يتكون من 14 رقمًا صحيحًا (تاريخ ميلاد ورمز محافظة صالحَين).', 'Invalid national ID — it must be a valid 14-digit Egyptian ID.'));
            } elseif (isset($ctx['seenNid'][$nid])) {
                $err('national_id', $this->t($l, "الرقم القومي مكرر في الملف (الصف {$ctx['seenNid'][$nid]}).", "Duplicate national ID in the file (row {$ctx['seenNid'][$nid]})."));
            } elseif (isset($ctx['dbNids'][$nid])) {
                $err('national_id', $this->t($l, "هذا الرقم القومي مسجّل لطالب آخر: {$ctx['dbNids'][$nid]}.", "This national ID already belongs to another student: {$ctx['dbNids'][$nid]}."));
            }
            if ($nid) {
                $ctx['seenNid'][$nid] ??= $n;
                $nidParsed = EgyptianNationalId::parse($nid);
                $personal['national_id'] = $nid;
                $values['national_id'] = $nid;
                if ($nidParsed) {
                    $values['birth_date'] = $nidParsed['birth_date'];
                    $values['gender'] = $this->enumLabel('gender', $nidParsed['gender'], $l);
                    $values['governorate'] = $nidParsed['governorate_ar'];
                }
            }
        }

        if ($v('gender') !== '') {
            $g = $this->enumLookup('gender', $v('gender'));
            if (!$g) {
                $err('gender', $this->t($l, 'يجب أن يكون النوع ذكرًا أو أنثى.', 'Gender must be Male or Female.'));
            } elseif ($nidParsed) {
                if ($g !== $nidParsed['gender']) {
                    $warn('gender', $this->t($l, 'النوع في الملف بيخالف الرقم القومي — هيتاخد من الرقم القومي.', 'Gender differs from the national ID — the ID value is used.'));
                }
            } else {
                $personal['gender'] = $g;
                $values['gender'] = $this->enumLabel('gender', $g, $l);
            }
        }

        if ($v('birth_date') !== '') {
            $bd = self::parseDate($v('birth_date'));
            if (!$bd || $bd > date('Y-m-d') || $bd < '1930-01-01') {
                $err('birth_date', $this->t($l, 'تاريخ الميلاد غير صحيح.', 'Invalid birth date.'));
            } elseif ($nidParsed) {
                if ($bd !== $nidParsed['birth_date']) {
                    $warn('birth_date', $this->t($l, 'تاريخ الميلاد بيخالف الرقم القومي — هيتاخد من الرقم القومي.', 'Birth date differs from the national ID — the ID value is used.'));
                }
            } else {
                $personal['birth_date'] = $bd;
                $values['birth_date'] = $bd;
            }
        }

        foreach (self::TEXT_MAX as $k => $max) {
            if ($v($k) === '') {
                continue;
            }
            if ($k === 'governorate' && $nidParsed) {
                continue; // بيتحدد من الرقم القومي
            }
            $val = $v($k);
            if (mb_strlen($val) > $max) {
                $warn($k, $this->t($l, "النص أطول من {$max} حرف — هيتقصّ.", "Text is longer than {$max} characters — it will be truncated."));
                $val = mb_substr($val, 0, $max);
            }
            $personal[$k] = $val;
            $values[$k] = $val;
        }

        foreach (['religion', 'military_status', 'marital_status'] as $k) {
            if ($v($k) === '') {
                continue;
            }
            $e = $this->enumLookup($k, $v($k));
            if (!$e) {
                $allowed = implode(' / ', array_map(fn ($x) => $l === 'ar' ? $x[0] : $x[1], self::ENUMS[$k]));
                $err($k, $this->t($l, "قيمة غير صالحة — المسموح: {$allowed}.", "Invalid value — allowed: {$allowed}."));
            } else {
                $personal[$k] = $e;
                $values[$k] = $this->enumLabel($k, $e, $l);
            }
        }

        if ($v('father_national_id') !== '') {
            $fn = EgyptianNationalId::normalize(self::numStr($v('father_national_id')));
            if (!$fn) {
                $err('father_national_id', $this->t($l, 'الرقم القومي للأب غير صحيح.', "Invalid father's national ID."));
            } else {
                $personal['father_national_id'] = $fn;
                $values['father_national_id'] = $fn;
            }
        }

        foreach (self::PHONE_KEYS as $k) {
            if ($v($k) === '') {
                continue;
            }
            $raw = self::numStr($v($k));
            $norm = EgyptianPhone::normalize($raw);
            if ($norm) {
                $personal[$k] = $values[$k] = $norm;
            } elseif (preg_match('/^\+?[0-9\s\-]{7,20}$/', $raw)) {
                $personal[$k] = $values[$k] = mb_substr($raw, 0, 30);
            } else {
                $err($k, $this->t($l, 'رقم التليفون غير صحيح.', 'Invalid phone number.'));
            }
        }

        if ($v('secondary_year') !== '') {
            $y = self::numStr($v('secondary_year'));
            if (!ctype_digit($y) || (int) $y < 1980 || (int) $y > (int) date('Y') + 1) {
                $err('secondary_year', $this->t($l, 'سنة الثانوية غير صحيحة.', 'Invalid secondary-school year.'));
            } else {
                $personal['secondary_year'] = (int) $y;
                $values['secondary_year'] = (int) $y;
            }
        }
        foreach (['secondary_score' => 1000, 'secondary_percentage' => 100] as $k => $max) {
            if ($v($k) === '') {
                continue;
            }
            $num = str_replace([',', '%', ' '], ['.', '', ''], self::latin($v($k)));
            if (!is_numeric($num) || (float) $num < 0 || (float) $num > $max) {
                $err($k, $this->t($l, "يجب أن تكون القيمة رقمًا بين 0 و {$max}.", "The value must be a number between 0 and {$max}."));
            } else {
                $personal[$k] = round((float) $num, 2);
                $values[$k] = $personal[$k];
            }
        }

        $status = $errors ? 'error' : ($warnings ? 'warning' : 'ok');

        return [
            'row' => $n,
            'status' => $status,
            'errors' => $errors,
            'warnings' => $warnings,
            'values' => $values,
            'summary' => [
                'email' => $email,
                'name_ar' => $values['name_ar'] ?? '',
                'name_en' => $values['name_en'] ?? '',
                'student_number' => $studentNumber,
            ],
            'invite' => $errors ? null : [
                'fullName' => $v('full_name'),
                'email' => $email,
                'studentNumber' => $studentNumber !== '' ? $studentNumber : null,
                'facultyId' => $facultyId ?: null,
                'departmentId' => $departmentId,
                'academicYear' => $academicYear,
                'groupId' => $groupId,
                'currentSemester' => $semester,
                'studyStartDate' => $studyStart,
                'password' => $password !== '' ? $password : null,
                'nameAr' => $names['name_ar'] ?? null,
                'nameEn' => $names['name_en'] ?? null,
            ],
            'personal' => $personal,
        ];
    }

    /**
     * @return array{plans:array,columns:array,unknown:array,detected:array}
     */
    private function plan(array $rows, array $scope, string $l): array
    {
        $rows = array_values($rows);
        $canon = [];
        $unknown = [];
        $detected = [];
        foreach ($rows as $i => $raw) {
            [$row, $unk] = $this->canon($raw);
            $canon[] = $row;
            if ($i === 0) {
                $unknown = $unk;
                $detected = array_keys($row);
            }
        }
        $ctx = $this->buildContext($canon, $scope, $l);
        $plans = [];
        foreach ($canon as $i => $row) {
            $plans[] = $this->resolveRow($row, $i + 2, $ctx, $l);
        }

        return ['plans' => $plans, 'unknown' => $unknown, 'detected' => $detected];
    }

    // ================================================================= preview

    public function analyze(array $rows, array $scope, string $l): array
    {
        $p = $this->plan($rows, $scope, $l);
        $ok = $warn = $bad = 0;
        $out = [];
        foreach ($p['plans'] as $r) {
            match ($r['status']) {
                'ok' => $ok++,
                'warning' => $warn++,
                default => $bad++,
            };
            $out[] = [
                'row' => $r['row'], 'status' => $r['status'], 'summary' => $r['summary'],
                'errors' => $r['errors'], 'warnings' => $r['warnings'], 'values' => $r['values'],
            ];
        }
        $missingRequired = array_values(array_filter(
            array_keys(array_filter(self::COLS, fn ($c) => $c['req'])),
            fn ($k) => !in_array($k, $p['detected'], true)
        ));

        return [
            'summary' => [
                'total' => count($out), 'valid' => $ok + $warn, 'ok' => $ok, 'warnings' => $warn, 'errors' => $bad,
                'will_import' => $ok + $warn, 'will_skip' => $bad,
            ],
            'columns' => [
                'detected' => $p['detected'],
                'unknown' => $p['unknown'],
                'missing_required' => $missingRequired,
            ],
            'rows' => $out,
        ];
    }

    // ================================================================= import

    /**
     * @param array{strict?:bool,send_email?:bool,only_rows?:int[]} $opts
     * @return array{imported:int,skipped:int,partial:int,errors:string[],results:array,aborted:bool}
     */
    public function import(array $rows, array $scope, string $l, array $opts = []): array
    {
        $p = $this->plan($rows, $scope, $l);
        $plans = $p['plans'];
        $strict = !empty($opts['strict']);
        $sendEmail = !empty($opts['send_email']);
        $only = isset($opts['only_rows']) && is_array($opts['only_rows']) && $opts['only_rows']
            ? array_flip(array_map('intval', $opts['only_rows'])) : null;

        $results = [];
        $errors = [];

        if ($strict) {
            $bad = array_values(array_filter($plans, fn ($r) => $r['status'] === 'error' && ($only === null || isset($only[$r['row']]))));
            if ($bad) {
                foreach ($bad as $r) {
                    $msg = implode(' • ', array_map(fn ($e) => $e['message'], $r['errors']));
                    $results[] = ['row' => $r['row'], 'email' => $r['summary']['email'], 'success' => false, 'message' => $msg, 'password' => null];
                    $errors[] = "Row {$r['row']} ({$r['summary']['email']}): {$msg}";
                }
                return ['imported' => 0, 'skipped' => count($plans), 'partial' => 0, 'errors' => $errors, 'results' => $results, 'aborted' => true];
            }
        }

        $imported = 0;
        $partial = 0;
        $fileScope = ['role' => 'university', 'userId' => (int) $scope['userId'], 'universityId' => (int) $scope['universityId'], 'facultyId' => null];

        foreach ($plans as $r) {
            $email = $r['summary']['email'];
            if ($only !== null && !isset($only[$r['row']])) {
                $results[] = ['row' => $r['row'], 'email' => $email, 'success' => false, 'skipped' => true, 'message' => $this->t($l, 'تم تخطيه (غير محدد للاستيراد).', 'Skipped (not selected).'), 'password' => null];
                continue;
            }
            if ($r['status'] === 'error' || !$r['invite']) {
                $msg = implode(' • ', array_map(fn ($e) => $e['message'], $r['errors']));
                $results[] = ['row' => $r['row'], 'email' => $email, 'success' => false, 'message' => $msg, 'password' => null];
                $errors[] = "Row {$r['row']} ({$email}): {$msg}";
                continue;
            }

            $in = $r['invite'];
            try {
                $res = $this->management->invite(
                    universityId: $scope['universityId'],
                    actingUserId: $scope['userId'],
                    fullName: (string) $in['fullName'],
                    email: $in['email'],
                    studentNumber: $in['studentNumber'],
                    facultyId: $in['facultyId'],
                    departmentId: $in['departmentId'],
                    academicYear: $in['academicYear'],
                    groupId: $in['groupId'],
                    locale: $l,
                    currentSemester: $in['currentSemester'],
                    studyStartDate: $in['studyStartDate'],
                    password: $in['password'],
                    sendEmail: $sendEmail,
                    nameAr: $in['nameAr'],
                    nameEn: $in['nameEn']
                );
            } catch (\Throwable $e) {
                report($e);
                $res = ['success' => false, 'message' => $this->t($l, 'تعذر إنشاء الحساب بسبب خطأ غير متوقع.', 'The account could not be created because of an unexpected error.')];
            }

            if (empty($res['success'])) {
                $results[] = ['row' => $r['row'], 'email' => $email, 'success' => false, 'message' => $res['message'] ?? '', 'password' => null];
                $errors[] = "Row {$r['row']} ({$email}): " . ($res['message'] ?? '');
                continue;
            }

            $imported++;
            $message = $res['message'];
            $isPartial = false;
            $studentId = (int) ($res['student_id'] ?? 0);

            if ($r['personal'] && $studentId) {
                try {
                    $pr = $this->files->savePersonal($fileScope, $studentId, $r['personal'], $l, true);
                    if (empty($pr['success'])) {
                        $isPartial = true;
                        $message = $this->t($l, 'تم إنشاء الحساب لكن لم تُحفظ البيانات الشخصية: ', 'Account created but the personal data was not saved: ') . ($pr['message'] ?? '');
                    }
                } catch (\Throwable $e) {
                    report($e);
                    $isPartial = true;
                    $message = $this->t($l, 'تم إنشاء الحساب لكن تعذر حفظ البيانات الشخصية.', 'Account created but the personal data could not be saved.');
                }
            }
            if ($isPartial) {
                $partial++;
                $errors[] = "Row {$r['row']} ({$email}): {$message}";
            }

            $results[] = [
                'row' => $r['row'], 'email' => $email, 'success' => true, 'partial' => $isPartial, 'message' => $message,
                'password' => $res['password'] ?? null, 'student_id' => $studentId,
                'warnings' => array_map(fn ($w) => $w['message'], $r['warnings']),
            ];
        }

        try {
            $this->audit->record($scope['userId'], 'university.students_import', 'Student', 0, null, [
                'rows' => count($plans), 'imported' => $imported, 'partial' => $partial, 'strict' => $strict,
            ]);
        } catch (\Throwable $e) {
        }

        return ['imported' => $imported, 'skipped' => count($plans) - $imported, 'partial' => $partial, 'errors' => $errors, 'results' => $results, 'aborted' => false];
    }

    // ================================================================= template

    private function importKeys(string $set): array
    {
        if ($set === 'basic') {
            return ['name_ar', 'name_en', 'email', 'student_number', 'phone', 'faculty', 'department', 'academic_year', 'current_semester', 'group', 'password'];
        }
        return array_keys(self::COLS);
    }

    /** @return array{header:string[],rows:array,guide:array{header:string[],rows:array}} */
    public function templateData(string $set, string $l): array
    {
        $keys = $this->importKeys($set);
        $example = [];
        $guide = [];
        foreach ($keys as $k) {
            $c = self::COLS[$k];
            $example[] = $c['ex'];
            $guide[] = [$k, $l === 'ar' ? $c['ar'] : $c['en'], $c['req'] ? $this->t($l, 'مطلوب', 'Required') : $this->t($l, 'اختياري', 'Optional'), $l === 'ar' ? $c['na'] : $c['ne']];
        }
        $guide[] = ['', '', '', ''];
        $guide[] = [$this->t($l, 'ملاحظات', 'Notes'), $this->t($l, 'يُقبل اسم العمود بالإنجليزية أو بالعربية. يجب أن يكون الصف الأول صف العناوين. الحد الأقصى ' . self::MAX_IMPORT_ROWS . ' صف في المرة.', 'Column names are accepted in English or Arabic. The first row must be the header. Max ' . self::MAX_IMPORT_ROWS . ' rows per import.'), '', ''];

        return [
            'header' => $keys,
            'rows' => [$example],
            'guide' => [
                'header' => [$this->t($l, 'العمود', 'Column'), $this->t($l, 'الاسم', 'Label'), $this->t($l, 'الحالة', 'Status'), $this->t($l, 'ملاحظة / القيم المسموحة', 'Note / allowed values')],
                'rows' => $guide,
            ],
        ];
    }

    /** وصف الأعمدة للفرونت (اختيار أعمدة التصدير + عرض القالب). */
    public function columnCatalog(string $l): array
    {
        $out = [];
        foreach (self::COLS as $k => $c) {
            $out[] = ['key' => $k, 'group' => $c['g'], 'label' => $l === 'ar' ? $c['ar'] : $c['en'], 'required' => $c['req'], 'note' => $l === 'ar' ? $c['na'] : $c['ne'], 'importable' => true];
        }
        foreach (self::EXTRA_COLS as $k => $c) {
            $out[] = ['key' => $k, 'group' => 'extra', 'label' => $l === 'ar' ? $c['ar'] : $c['en'], 'required' => false, 'note' => '', 'importable' => false];
        }
        return $out;
    }

    // ================================================================= export

    /** @return string[] */
    public function exportKeys(?array $requested, string $preset): array
    {
        $all = array_values(array_filter(array_merge(array_keys(self::COLS), array_keys(self::EXTRA_COLS)), fn ($k) => $k !== 'password'));
        if ($requested) {
            $picked = array_values(array_filter($requested, fn ($k) => in_array($k, $all, true)));
            if ($picked) {
                return array_values(array_unique($picked));
            }
        }
        return $preset === 'full' ? $all : self::EXPORT_BASIC;
    }

    private static function safeCell($v)
    {
        if (is_string($v) && $v !== '' && preg_match('/^[=@\t\r]/', $v)) {
            return "'" . $v; // منع حقن الفورمولات في Excel/CSV
        }
        if (is_string($v) && preg_match('/^[+\-]/', $v) && !preg_match('/^[+\-]?[\d\s().,\-]+$/', $v)) {
            return "'" . $v;
        }
        return $v;
    }

    /**
     * @param array<string,mixed> $filters search/faculty/faculty_id/group_id/department/status
     * @param int[]|null $ids students.id المختارين (null = كل نتيجة الفلاتر)
     * @param string[] $keys
     * @return array{0:string[],1:array<int,array<int,mixed>>,2:int}
     */
    public function exportData(array $scope, array $filters, ?array $ids, array $keys, string $l): array
    {
        $isFaculty = $scope['facultyId'] !== null;
        $q = $this->students->exportBase(
            $isFaculty ? 'faculty' : 'university',
            $isFaculty ? (int) $scope['facultyId'] : (int) $scope['universityId'],
            $filters,
            $ids
        );

        $pcols = array_values(array_filter(array_keys(self::COLS), fn ($k) => in_array(self::COLS[$k]['g'], ['identity', 'family', 'contact', 'legal', 'admission'], true) && $k !== 'phone'));
        $select = [
            's.id as sid', 's.student_number', 's.academic_year', 's.current_semester', 's.gpa', 's.study_start_date', 's.expected_graduation_date',
            's.invitation_status', 's.expires_at', 's.created_at',
            'u.name_ar', 'u.name_en', 'u.full_name', 'u.email', 'u.phone', 'u.status as account_status', 'u.last_login_at',
            'fc.name_ar as fac_ar', 'fc.name_en as fac_en', 'dp.name_ar as dep_ar', 'dp.name_en as dep_en', 'g.name as group_name',
        ];
        foreach ($pcols as $k) {
            $select[] = "p.{$k} as p_{$k}";
        }

        $total = (int) (clone $q)->count();
        if ($total > self::MAX_EXPORT_ROWS) {
            throw new \RuntimeException($this->t($l, 'عدد الطلاب أكبر من الحد المسموح للتصدير (' . self::MAX_EXPORT_ROWS . ') — ضيّق الفلاتر.', 'Too many students to export (' . self::MAX_EXPORT_ROWS . ' max) — narrow the filters.'));
        }

        $labels = [];
        foreach ($keys as $k) {
            $c = self::COLS[$k] ?? self::EXTRA_COLS[$k];
            $labels[] = $l === 'ar' ? $c['ar'] : $c['en'];
        }

        $rows = [];
        foreach ($q->select($select)->orderBy('u.full_name')->orderBy('s.id')->cursor() as $r) {
            $line = [];
            foreach ($keys as $k) {
                $line[] = self::safeCell($this->exportValue($k, $r, $l));
            }
            $rows[] = $line;
        }

        try {
            $this->audit->record($scope['userId'], 'university.students_export', 'Student', 0, null, [
                'count' => count($rows), 'columns' => $keys, 'selected_only' => $ids !== null,
            ]);
        } catch (\Throwable $e) {
        }

        return [$labels, $rows, count($rows)];
    }

    private function exportValue(string $k, object $r, string $l)
    {
        $ar = $l === 'ar';
        switch ($k) {
            case 'name_ar':
                return $r->name_ar ?: $r->full_name;
            case 'name_en':
                return $r->name_en ?: '';
            case 'email':
                return $r->email;
            case 'phone':
                return $r->phone;
            case 'student_number':
                return $r->student_number;
            case 'status':
                $lab = self::STATUS_LABELS[$r->account_status] ?? null;
                return $lab ? $lab[$ar ? 0 : 1] : $r->account_status;
            case 'invitation':
                $st = StudentManagementService::effectiveInvitationStatus(['invitation_status' => $r->invitation_status, 'expires_at' => $r->expires_at]);
                $lab = self::INVITE_LABELS[$st] ?? null;
                return $lab ? $lab[$ar ? 0 : 1] : $st;
            case 'faculty':
                return $ar ? ($r->fac_ar ?: $r->fac_en) : ($r->fac_en ?: $r->fac_ar);
            case 'department':
                return $ar ? ($r->dep_ar ?: $r->dep_en) : ($r->dep_en ?: $r->dep_ar);
            case 'group':
                return $r->group_name;
            case 'academic_year':
            case 'current_semester':
            case 'study_start_date':
            case 'expected_graduation_date':
            case 'created_at':
            case 'last_login_at':
            case 'gpa':
                return $r->{$k};
        }
        $val = $r->{'p_' . $k} ?? null;
        if (isset(self::ENUMS[$k])) {
            return $this->enumLabel($k, $val, $l);
        }
        return $val;
    }
}
