<?php

namespace App\Services;

use App\Support\Forms\EgyptianNationalId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * بيانات "الدور" الكاملة لأي مستخدم من صفحة Admin > Users (نافذة التعديل).
 *
 * قبل كده نافذة التعديل كانت بتعدّل الاسم/الإيميل/التليفون/الحالة/الدور بس. دلوقتي الأدمن بيشوف ويعدّل
 * كل بيانات الدور من نفس النافذة:
 *   - طالب: بيانات أكاديمية + الهوية + الأسرة + الإقامة + القبول (students + student_personal_data)
 *   - عضو هيئة تدريس (دكتور/معيد): الوظيفة + المؤهل + الهوية + التواصل + البحث (academic_staff + academic_staff_personal_data)
 *   - مشرف: المسمى/القسم/الحالة (supervisors)
 *   - جامعة: البلد/المدينة/الموقع/الظهور العام (universities)
 *   - باقي الأدوار: نبذة/مكتب/مواعيد (staff_profiles) لو الجدول موجود
 *
 * الـ schema هنا هو المصدر الوحيد للحقول: الـ GET بيرجّعه للفرونت (الفورم بيتبني منه)، والـ save بيتحقق منه.
 * الحقول الحساسة (الرقم القومي/الباسبور) بتتسجل في الـ audit مقنّعة.
 */
class AdminUserProfileService
{
    private const MASKED = ['national_id', 'father_national_id', 'passport_number'];

    /** @var array<string,bool> */
    private static array $colCache = [];

    public function __construct(private AccountLifecycleService $lifecycle, private AuditLogService $audit)
    {
    }

    // ───────────────────────────── schema ─────────────────────────────

    private static function f(string $k, string $ar, string $en, string $type = 'text', int $max = 150, array $opts = [], bool $wide = false): array
    {
        return ['key' => $k, 'label_ar' => $ar, 'label_en' => $en, 'type' => $type, 'max' => $max, 'options' => $opts, 'wide' => $wide];
    }

    private static function sec(string $key, string $ar, string $en, string $table, array $fields): array
    {
        return ['key' => $key, 'title_ar' => $ar, 'title_en' => $en, 'table' => $table, 'fields' => $fields];
    }

    private static function opts(array $pairs): array
    {
        $o = [];
        foreach ($pairs as $v => [$ar, $en]) {
            $o[] = ['value' => (string) $v, 'label_ar' => $ar, 'label_en' => $en];
        }
        return $o;
    }

    private static function genderOpts(): array
    {
        return self::opts(['male' => ['ذكر', 'Male'], 'female' => ['أنثى', 'Female']]);
    }

    private static function religionOpts(): array
    {
        return self::opts(['muslim' => ['مسلم', 'Muslim'], 'christian' => ['مسيحي', 'Christian'], 'other' => ['أخرى', 'Other']]);
    }

    private static function maritalOpts(): array
    {
        return self::opts(['single' => ['أعزب', 'Single'], 'married' => ['متزوج', 'Married'], 'divorced' => ['مطلق', 'Divorced'], 'widowed' => ['أرمل', 'Widowed']]);
    }

    private static function militaryOpts(): array
    {
        return self::opts(['completed' => ['أدّى الخدمة', 'Completed'], 'exempted' => ['معفى', 'Exempted'], 'postponed' => ['مؤجل', 'Postponed'], 'not_required' => ['غير مطلوب', 'Not required']]);
    }

    /** @return array<int,array<string,mixed>> */
    public function schemaFor(string $kind): array
    {
        switch ($kind) {
            case 'student':
                return [
                    self::sec('academic', 'البيانات الأكاديمية', 'Academic', 'students', [
                        self::f('student_number', 'رقم الطالب', 'Student number', 'text', 50),
                        self::f('academic_year', 'الفرقة / السنة الدراسية', 'Academic year', 'number', 2),
                        self::f('current_semester', 'الترم الحالي', 'Current semester', 'number', 2),
                        self::f('gpa', 'المعدل التراكمي', 'GPA', 'decimal', 4),
                        self::f('study_start_date', 'تاريخ بداية الدراسة', 'Study start date', 'date'),
                        self::f('expected_graduation_date', 'تاريخ التخرج المتوقع', 'Expected graduation', 'date'),
                        self::f('bio', 'نبذة', 'Bio', 'textarea', 1000, [], true),
                    ]),
                    self::sec('identity', 'الهوية', 'Identity', 'student_personal_data', [
                        self::f('national_id', 'الرقم القومي', 'National ID', 'nid', 14),
                        self::f('passport_number', 'رقم جواز السفر', 'Passport number', 'text', 30),
                        self::f('nationality', 'الجنسية', 'Nationality', 'text', 60),
                        self::f('religion', 'الديانة', 'Religion', 'select', 30, self::religionOpts()),
                        self::f('gender', 'النوع', 'Gender', 'select', 10, self::genderOpts()),
                        self::f('birth_date', 'تاريخ الميلاد', 'Birth date', 'date'),
                        self::f('birth_place', 'محل الميلاد', 'Birth place', 'text', 120),
                        self::f('governorate', 'محافظة الميلاد', 'Birth governorate', 'text', 80),
                        self::f('marital_status', 'الحالة الاجتماعية', 'Marital status', 'select', 20, self::maritalOpts()),
                        self::f('military_status', 'الموقف من التجنيد', 'Military status', 'select', 30, self::militaryOpts()),
                    ]),
                    self::sec('family', 'الأسرة وولي الأمر', 'Family & guardian', 'student_personal_data', [
                        self::f('father_name', 'اسم الأب', 'Father name', 'text', 150),
                        self::f('father_job', 'وظيفة الأب', 'Father job', 'text', 120),
                        self::f('father_phone', 'هاتف الأب', 'Father phone', 'phone', 30),
                        self::f('father_national_id', 'الرقم القومي للأب', 'Father national ID', 'nid_plain', 14),
                        self::f('mother_name', 'اسم الأم', 'Mother name', 'text', 150),
                        self::f('mother_phone', 'هاتف الأم', 'Mother phone', 'phone', 30),
                        self::f('guardian_name', 'اسم ولي الأمر', 'Guardian name', 'text', 150),
                        self::f('guardian_relation', 'صلة القرابة', 'Guardian relation', 'text', 60),
                        self::f('guardian_phone', 'هاتف ولي الأمر', 'Guardian phone', 'phone', 30),
                        self::f('emergency_name', 'اسم جهة الطوارئ', 'Emergency contact', 'text', 150),
                        self::f('emergency_phone', 'هاتف الطوارئ', 'Emergency phone', 'phone', 30),
                    ]),
                    self::sec('contact', 'الإقامة والتواصل', 'Residence & contact', 'student_personal_data', [
                        self::f('address', 'العنوان', 'Address', 'text', 300, [], true),
                        self::f('city', 'المدينة', 'City', 'text', 100),
                        self::f('residence_governorate', 'محافظة الإقامة', 'Residence governorate', 'text', 80),
                        self::f('alt_phone', 'هاتف بديل', 'Alternative phone', 'phone', 30),
                    ]),
                    self::sec('admission', 'القبول', 'Admission', 'student_personal_data', [
                        self::f('admission_type', 'نوع القبول', 'Admission type', 'text', 40),
                        self::f('secondary_certificate', 'الشهادة الثانوية', 'Secondary certificate', 'text', 80),
                        self::f('secondary_year', 'سنة الثانوية', 'Secondary year', 'number', 4),
                        self::f('secondary_score', 'مجموع الثانوية', 'Secondary score', 'decimal', 8),
                        self::f('secondary_percentage', 'النسبة المئوية', 'Secondary percentage', 'decimal', 6),
                        self::f('secondary_school', 'المدرسة', 'Secondary school', 'text', 150),
                        self::f('notes', 'ملاحظات', 'Notes', 'textarea', 3000, [], true),
                    ]),
                ];

            case 'academic_staff':
                return [
                    self::sec('job', 'الوظيفة', 'Job', 'academic_staff', [
                        self::f('staff_number', 'الرقم الوظيفي', 'Staff number', 'text', 50),
                        self::f('status', 'الحالة الوظيفية', 'Employment status', 'select', 10, self::opts(['active' => ['نشط', 'Active'], 'inactive' => ['غير نشط', 'Inactive']])),
                        self::f('employment_type', 'نوع التعاقد', 'Employment type', 'select', 20, self::opts(['full_time' => ['دوام كامل', 'Full time'], 'part_time' => ['دوام جزئي', 'Part time'], 'visiting' => ['زائر', 'Visiting']])),
                        self::f('specialization', 'التخصص', 'Specialization', 'text', 200),
                        self::f('office_location', 'مكان المكتب', 'Office location', 'text', 160),
                        self::f('office_hours', 'الساعات المكتبية', 'Office hours', 'text', 255),
                        self::f('bio', 'نبذة', 'Bio', 'textarea', 2000, [], true),
                    ]),
                    self::sec('employment', 'التعيين', 'Appointment', 'academic_staff_personal_data', [
                        self::f('job_title', 'المسمى الوظيفي', 'Job title', 'text', 150),
                        self::f('hire_date', 'تاريخ التعيين', 'Hire date', 'date'),
                        self::f('contract_end_date', 'نهاية التعاقد', 'Contract end', 'date'),
                        self::f('appointment_decision_no', 'رقم قرار التعيين', 'Appointment decision no.', 'text', 60),
                    ]),
                    self::sec('degree', 'المؤهل العلمي', 'Qualification', 'academic_staff_personal_data', [
                        self::f('highest_degree', 'أعلى مؤهل', 'Highest degree', 'select', 30, self::opts(['diploma' => ['دبلوم', 'Diploma'], 'bachelor' => ['بكالوريوس', 'Bachelor'], 'master' => ['ماجستير', 'Master'], 'phd' => ['دكتوراه', 'PhD'], 'other' => ['أخرى', 'Other']])),
                        self::f('degree_major', 'التخصص الدقيق', 'Major', 'text', 150),
                        self::f('degree_university', 'جهة المنح', 'Awarding university', 'text', 150),
                        self::f('degree_country', 'دولة المنح', 'Country', 'text', 80),
                        self::f('degree_year', 'سنة الحصول', 'Year', 'number', 4),
                    ]),
                    self::sec('identity', 'الهوية', 'Identity', 'academic_staff_personal_data', [
                        self::f('national_id', 'الرقم القومي', 'National ID', 'nid', 14),
                        self::f('passport_number', 'رقم جواز السفر', 'Passport number', 'text', 30),
                        self::f('nationality', 'الجنسية', 'Nationality', 'text', 60),
                        self::f('religion', 'الديانة', 'Religion', 'select', 30, self::religionOpts()),
                        self::f('gender', 'النوع', 'Gender', 'select', 10, self::genderOpts()),
                        self::f('birth_date', 'تاريخ الميلاد', 'Birth date', 'date'),
                        self::f('birth_place', 'محل الميلاد', 'Birth place', 'text', 120),
                        self::f('governorate', 'محافظة الميلاد', 'Birth governorate', 'text', 80),
                        self::f('marital_status', 'الحالة الاجتماعية', 'Marital status', 'select', 20, self::maritalOpts()),
                        self::f('military_status', 'الموقف من التجنيد', 'Military status', 'select', 30, self::militaryOpts()),
                    ]),
                    self::sec('contact', 'التواصل والإقامة', 'Contact & residence', 'academic_staff_personal_data', [
                        self::f('alt_phone', 'هاتف بديل', 'Alternative phone', 'phone', 30),
                        self::f('personal_email', 'بريد إلكتروني شخصي', 'Personal email', 'email', 190),
                        self::f('address', 'العنوان', 'Address', 'text', 300, [], true),
                        self::f('city', 'المدينة', 'City', 'text', 100),
                        self::f('residence_governorate', 'محافظة الإقامة', 'Residence governorate', 'text', 80),
                        self::f('emergency_name', 'اسم جهة الطوارئ', 'Emergency contact', 'text', 150),
                        self::f('emergency_relation', 'صلة القرابة', 'Relation', 'text', 60),
                        self::f('emergency_phone', 'هاتف الطوارئ', 'Emergency phone', 'phone', 30),
                    ]),
                    self::sec('research', 'البحث العلمي', 'Research', 'academic_staff_personal_data', [
                        self::f('research_interests', 'الاهتمامات البحثية', 'Research interests', 'textarea', 3000, [], true),
                        self::f('orcid', 'ORCID', 'ORCID', 'text', 30),
                        self::f('google_scholar_url', 'Google Scholar', 'Google Scholar', 'url', 255),
                        self::f('linkedin_url', 'LinkedIn', 'LinkedIn', 'url', 255),
                        self::f('website_url', 'الموقع الشخصي', 'Website', 'url', 255),
                        self::f('notes', 'ملاحظات', 'Notes', 'textarea', 3000, [], true),
                    ]),
                ];

            case 'supervisor':
                return [
                    self::sec('job', 'بيانات المشرف', 'Supervisor', 'supervisors', [
                        self::f('title', 'اللقب / المسمى', 'Title', 'text', 100),
                        self::f('department', 'القسم', 'Department', 'text', 150),
                        self::f('status', 'حالة المشرف', 'Supervisor status', 'select', 10, self::opts(['active' => ['نشط', 'Active'], 'inactive' => ['غير نشط', 'Inactive']])),
                    ]),
                ];

            case 'university':
                return [
                    self::sec('uni', 'بيانات الجامعة', 'University', 'universities', [
                        self::f('country', 'الدولة', 'Country', 'text', 100),
                        self::f('city', 'المدينة', 'City', 'text', 100),
                        self::f('website', 'الموقع الإلكتروني', 'Website', 'url', 255, [], true),
                        self::f('is_public', 'ظاهرة للعامة', 'Publicly listed', 'select', 1, self::opts(['1' => ['نعم', 'Yes'], '0' => ['لا', 'No']])),
                    ]),
                ];
        }

        if (Schema::hasTable('staff_profiles')) {
            return [
                self::sec('staff', 'بيانات الحساب', 'Account details', 'staff_profiles', [
                    self::f('bio', 'نبذة', 'Bio', 'textarea', 500, [], true),
                    self::f('office', 'المكتب / القسم', 'Office', 'text', 120),
                    self::f('office_hours', 'مواعيد التواجد', 'Office hours', 'text', 160),
                ]),
            ];
        }
        return [];
    }

    // ───────────────────────────── قراءة ─────────────────────────────

    /** @return array<string,mixed> */
    public function get(int $userId): array
    {
        $kind = $this->lifecycle->kindOf($userId);
        $schema = $this->schemaFor($kind);
        $rows = $this->loadRows($kind, $userId);

        $sections = [];
        foreach ($schema as $s) {
            $row = $rows[$s['table']] ?? null;
            $fields = [];
            foreach ($s['fields'] as $fd) {
                $fd['value'] = $this->present($fd, $row->{$fd['key']} ?? null);
                $fields[] = $fd;
            }
            $sections[] = ['key' => $s['key'], 'title_ar' => $s['title_ar'], 'title_en' => $s['title_en'], 'fields' => $fields];
        }

        return ['kind' => $kind, 'sections' => $sections];
    }

    /** @return array<string,object|null> table => row */
    private function loadRows(string $kind, int $userId): array
    {
        $out = [];
        if ($kind === 'student') {
            $s = DB::table('students')->where('user_id', $userId)->first();
            $out['students'] = $s;
            $out['student_personal_data'] = $s ? DB::table('student_personal_data')->where('student_id', $s->id)->first() : null;
        } elseif ($kind === 'academic_staff') {
            $s = DB::table('academic_staff')->where('user_id', $userId)->first();
            $out['academic_staff'] = $s;
            $out['academic_staff_personal_data'] = $s ? DB::table('academic_staff_personal_data')->where('staff_id', $s->id)->first() : null;
        } elseif ($kind === 'supervisor') {
            $out['supervisors'] = DB::table('supervisors')->where('user_id', $userId)->first();
        } elseif ($kind === 'university') {
            $out['universities'] = DB::table('universities')->where('user_id', $userId)->first();
        } elseif (Schema::hasTable('staff_profiles')) {
            $out['staff_profiles'] = DB::table('staff_profiles')->where('user_id', $userId)->first();
        }
        return $out;
    }

    private function present(array $fd, $v)
    {
        if ($v === null) {
            return '';
        }
        if ($fd['type'] === 'date') {
            return substr((string) $v, 0, 10);
        }
        if ($fd['key'] === 'is_public') {
            return $v ? '1' : '0';
        }
        return is_scalar($v) ? (string) $v : '';
    }

    // ───────────────────────────── حفظ ─────────────────────────────

    /**
     * @param array<string,mixed> $input القيم المسطّحة { field_key: value } — الحقول اللي مش مبعوتة مبتتغيّرش.
     * @return array{ok:bool,message?:string,errors?:array<string,string>}
     */
    public function save(int $userId, array $input, int $actorId, string $locale = 'ar'): array
    {
        $ar = $locale === 'ar';
        $kind = $this->lifecycle->kindOf($userId);
        $schema = $this->schemaFor($kind);
        if (!$schema) {
            return ['ok' => true];
        }
        $rows = $this->loadRows($kind, $userId);
        $errors = [];
        $updates = []; // table => [col => value]

        foreach ($schema as $s) {
            foreach ($s['fields'] as $fd) {
                $k = $fd['key'];
                if (!array_key_exists($k, $input)) {
                    continue;
                }
                if (!$this->hasColumn($s['table'], $k)) {
                    continue;
                }
                [$ok, $val, $err] = $this->clean($fd, $input[$k], $ar);
                if (!$ok) {
                    $errors[$k] = $err;
                    continue;
                }
                $updates[$s['table']][$k] = $val;
            }
        }

        // الرقم القومي بيحدد تاريخ الميلاد/النوع/المحافظة (نفس منطق ملف الطالب).
        foreach (['student_personal_data', 'academic_staff_personal_data'] as $pt) {
            if (isset($updates[$pt]['national_id']) && $updates[$pt]['national_id'] !== null) {
                $p = EgyptianNationalId::parse($updates[$pt]['national_id']);
                if (!$p) {
                    $errors['national_id'] = $ar ? 'الرقم القومي غير صحيح.' : 'Invalid national ID.';
                } else {
                    $updates[$pt]['birth_date'] = $p['birth_date'];
                    $updates[$pt]['gender'] = $p['gender'];
                    $updates[$pt]['governorate_code'] = $p['governorate_code'] ?? null;
                    $updates[$pt]['governorate'] = $p['governorate_ar'] ?? ($updates[$pt]['governorate'] ?? null);
                }
            }
        }

        // تكرار رقم الطالب / الرقم القومي داخل نفس الجامعة.
        if ($kind === 'student' && $rows['students']) {
            $st = $rows['students'];
            if (!empty($updates['students']['student_number']) && $st->university_id) {
                $dup = DB::table('students')->where('university_id', $st->university_id)
                    ->where('student_number', $updates['students']['student_number'])->where('id', '!=', $st->id)->exists();
                if ($dup) {
                    $errors['student_number'] = $ar ? 'رقم الطالب هذا مستخدم لطالب آخر في الجامعة نفسها.' : 'This student number is already used in the same university.';
                }
            }
            if (!empty($updates['student_personal_data']['national_id']) && $st->university_id) {
                $dup = DB::table('student_personal_data as p')->join('students as s2', 's2.id', '=', 'p.student_id')
                    ->where('p.national_id', $updates['student_personal_data']['national_id'])
                    ->where('s2.university_id', $st->university_id)->where('p.student_id', '!=', $st->id)->exists();
                if ($dup) {
                    $errors['national_id'] = $ar ? 'الرقم القومي هذا مسجّل لطالب آخر في الجامعة نفسها.' : 'This national ID already belongs to another student in this university.';
                }
            }
        }
        if ($kind === 'academic_staff' && $rows['academic_staff']) {
            $as = $rows['academic_staff'];
            if (!empty($updates['academic_staff_personal_data']['national_id'])) {
                $dup = DB::table('academic_staff_personal_data as p')->join('academic_staff as a2', 'a2.id', '=', 'p.staff_id')
                    ->where('p.national_id', $updates['academic_staff_personal_data']['national_id'])
                    ->where('a2.university_id', $as->university_id)->where('p.staff_id', '!=', $as->id)->exists();
                if ($dup) {
                    $errors['national_id'] = $ar ? 'الرقم القومي هذا مسجّل لعضو هيئة آخر في الجامعة نفسها.' : 'This national ID already belongs to another staff member in this university.';
                }
            }
        }

        if ($errors) {
            return ['ok' => false, 'errors' => $errors, 'message' => $ar ? 'في حقول محتاجة تتصلّح.' : 'Some fields need fixing.'];
        }

        $old = [];
        $new = [];
        DB::transaction(function () use ($kind, $userId, $rows, $updates, $actorId, &$old, &$new) {
            foreach ($updates as $table => $vals) {
                if (!$vals) {
                    continue;
                }
                $before = (array) ($rows[$table] ?? []);
                $changed = [];
                foreach ($vals as $c => $v) {
                    if ((string) ($before[$c] ?? '') !== (string) ($v ?? '')) {
                        $changed[$c] = $v;
                    }
                }
                if (!$changed) {
                    continue;
                }
                $this->write($kind, $table, $userId, $rows, $changed, $actorId);
                foreach ($changed as $c => $v) {
                    $old[$c] = $this->mask($c, $before[$c] ?? null);
                    $new[$c] = $this->mask($c, $v);
                }
            }
        });

        if ($old || $new) {
            try {
                $this->audit->record($actorId, 'user.profile_update', 'User', $userId, $old, $new);
            } catch (\Throwable $e) {
            }
        }

        return ['ok' => true, 'changed' => array_keys($new)];
    }

    private function write(string $kind, string $table, int $userId, array $rows, array $changed, int $actorId): void
    {
        $now = now();
        if ($table === 'student_personal_data' || $table === 'academic_staff_personal_data') {
            $fk = $table === 'student_personal_data' ? 'student_id' : 'staff_id';
            $parent = $table === 'student_personal_data' ? $rows['students'] : $rows['academic_staff'];
            $changed['updated_by_user_id'] = $actorId;
            $changed['updated_at'] = $now;
            if (DB::table($table)->where($fk, $parent->id)->exists()) {
                DB::table($table)->where($fk, $parent->id)->update($changed);
            } else {
                DB::table($table)->insert($changed + [$fk => $parent->id, 'created_at' => $now]);
            }
            return;
        }
        if ($table === 'staff_profiles') {
            if (DB::table($table)->where('user_id', $userId)->exists()) {
                DB::table($table)->where('user_id', $userId)->update($changed);
            } else {
                DB::table($table)->insert($changed + ['user_id' => $userId]);
            }
            return;
        }
        if ($this->hasColumn($table, 'updated_at')) {
            $changed['updated_at'] = $now;
        }
        DB::table($table)->where('user_id', $userId)->update($changed);
    }

    // ───────────────────────────── تنظيف / تحقق ─────────────────────────────

    /** @return array{0:bool,1:mixed,2:?string} */
    private function clean(array $fd, $raw, bool $ar): array
    {
        $v = is_scalar($raw) ? trim((string) $raw) : '';
        $label = $ar ? $fd['label_ar'] : $fd['label_en'];
        if ($v === '') {
            // الحقول اللي مش nullable في الجدول (الدولة في الجامعة مثلًا) بتتحوّل لنص فاضي.
            return [true, in_array($fd['key'], ['country'], true) ? '' : null, null];
        }
        $len = function (string $s): int {
            return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s);
        };

        switch ($fd['type']) {
            case 'select':
                $allowed = array_column($fd['options'], 'value');
                if (!in_array($v, $allowed, true)) {
                    return [false, null, ($ar ? 'قيمة غير مسموحة في: ' : 'Invalid value for: ') . $label];
                }
                return [true, $fd['key'] === 'is_public' ? (int) $v : $v, null];
            case 'date':
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
                    return [false, null, ($ar ? 'تاريخ غير صحيح: ' : 'Invalid date: ') . $label];
                }
                if ($fd['key'] === 'birth_date' && ($v > date('Y-m-d') || $v < '1930-01-01')) {
                    return [false, null, $ar ? 'تاريخ الميلاد غير منطقي.' : 'Birth date is out of range.'];
                }
                return [true, $v, null];
            case 'number':
                if (!preg_match('/^\d{1,4}$/', $v)) {
                    return [false, null, ($ar ? 'يجب إدخال رقم صحيح: ' : 'Whole number required: ') . $label];
                }
                $n = (int) $v;
                if (in_array($fd['key'], ['academic_year', 'current_semester'], true) && ($n < 1 || $n > 20)) {
                    return [false, null, ($ar ? 'قيمة غير منطقية: ' : 'Out of range: ') . $label];
                }
                if (in_array($fd['key'], ['secondary_year', 'degree_year'], true) && ($n < 1950 || $n > (int) date('Y') + 1)) {
                    return [false, null, ($ar ? 'سنة غير منطقية: ' : 'Implausible year: ') . $label];
                }
                return [true, $n, null];
            case 'decimal':
                $v = str_replace(',', '.', $v);
                if (!is_numeric($v) || (float) $v < 0) {
                    return [false, null, ($ar ? 'يجب إدخال رقم: ' : 'Number required: ') . $label];
                }
                $x = (float) $v;
                if ($fd['key'] === 'gpa' && $x > 9.99) {
                    return [false, null, $ar ? 'المعدل التراكمي بين 0 و 9.99.' : 'GPA must be between 0 and 9.99.'];
                }
                if ($fd['key'] === 'secondary_percentage' && $x > 100) {
                    return [false, null, $ar ? 'يجب ألا تتجاوز النسبة المئوية 100.' : 'Percentage must be 100 or less.'];
                }
                if ($fd['key'] === 'secondary_score' && $x > 99999.99) {
                    return [false, null, ($ar ? 'قيمة كبيرة: ' : 'Too large: ') . $label];
                }
                return [true, round($x, 2), null];
            case 'nid':
                $n = EgyptianNationalId::normalize($v);
                if ($n === null || !preg_match('/^\d{14}$/', $n)) {
                    return [false, null, $ar ? 'الرقم القومي غير صحيح (14 رقم بصيغة مصرية صحيحة).' : 'Invalid national ID (14 digits, valid Egyptian format).'];
                }
                return [true, $n, null];
            case 'nid_plain':
                $n = preg_replace('/\D+/', '', $v);
                if (strlen($n) !== 14) {
                    return [false, null, ($ar ? 'يجب إدخال 14 رقمًا: ' : '14 digits required: ') . $label];
                }
                return [true, $n, null];
            case 'phone':
                if (!preg_match('/^\+?[\d\s\-]{7,20}$/', $v)) {
                    return [false, null, ($ar ? 'رقم هاتف غير صحيح: ' : 'Invalid phone: ') . $label];
                }
                return [true, preg_replace('/[\s\-]+/', '', $v), null];
            case 'email':
                if (!filter_var($v, FILTER_VALIDATE_EMAIL) || $len($v) > $fd['max']) {
                    return [false, null, ($ar ? 'بريد إلكتروني غير صحيح: ' : 'Invalid email: ') . $label];
                }
                return [true, $v, null];
            case 'url':
                if (!preg_match('#^https?://#i', $v) || !filter_var($v, FILTER_VALIDATE_URL) || $len($v) > $fd['max']) {
                    return [false, null, ($ar ? 'رابط غير صحيح (يجب أن يبدأ بـ http أو https): ' : 'Invalid URL (must start with http/https): ') . $label];
                }
                return [true, $v, null];
        }

        // text / textarea
        if ($len($v) > $fd['max']) {
            return [false, null, ($ar ? 'أطول من المسموح: ' : 'Too long: ') . $label];
        }
        return [true, strip_tags($v), null];
    }

    private function mask(string $col, $v)
    {
        return $v !== null && in_array($col, self::MASKED, true) ? '***' . substr((string) $v, -4) : $v;
    }

    private function hasColumn(string $table, string $col): bool
    {
        $k = $table . '.' . $col;
        if (!isset(self::$colCache[$k])) {
            self::$colCache[$k] = Schema::hasTable($table) && Schema::hasColumn($table, $col);
        }
        return self::$colCache[$k];
    }
}
