<?php

namespace App\Services;

use App\Models\GraduationRecord;
use App\Models\University;
use App\Support\CertificateIntegrity;
use App\Support\GraduationDegreeTemplates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * بيجمّع كل اللي شهادة التخرج محتاجاه في رد واحد (GET /api/v1/graduation/{id}/certificate):
 *   - الطالب: الاسم، الكود، الرقم القومي، الصورة، تاريخ ومحل الميلاد، الجنسية.
 *   - الجامعة والكلية كل واحدة بشعارها (مفيش لوجو للمنصة على الشهادة).
 *   - توقيع وختم عميد الكلية (من إعدادات الكلية) وتوقيع وختم الجامعة، مع رجوع للجامعة لو الكلية ما رفعتش.
 *   - القالب الجاهز لاسم الدرجة العلمية حسب نوع الكلية.
 *
 * كل ده أوتوماتيك من ملف الطالب والكلية والجامعة، ومفيش حاجة بتتكتب بإيد على الشهادة.
 */
class GraduationCertificateService
{
    public function __construct(private ProfilePhotoService $photos)
    {
    }

    /**
     * @param array<string,mixed> $student  ناتج StudentRepository::withProfileDetails()
     * @return array<string,mixed>
     */
    public function payload(array $student, GraduationRecord $graduation, ?University $university): array
    {
        $studentId = (int) ($student['id'] ?? 0);
        $facultyId = (int) ($student['faculty_id'] ?? 0);
        $studentBlock = $this->studentBlock($student, $studentId);

        $graduationBlock = $graduation->toArray();
        // بصمة سلامة البيانات (HMAC) بتتطبع على الشهادة وفي الـ QR، وصفحة التحقق بتقارنها بالمحسوبة من قاعدة البيانات.
        $graduationBlock['integrity_code'] = CertificateIntegrity::code([
            'certificate_number' => $graduation->certificate_number,
            'student_number'     => $studentBlock['student_number'] ?? '',
            'national_id'        => $studentBlock['national_id'] ?? '',
            'name'               => $studentBlock['full_name'] ?? '',
            'graduation_date'    => $graduation->graduation_date ? $graduation->graduation_date->format('Y-m-d') : '',
            'final_gpa'          => $graduation->final_gpa,
            'degree_title_en'    => $graduation->degree_title_en,
            'degree_title_ar'    => $graduation->degree_title_ar,
        ]);

        return [
            'student'         => $studentBlock,
            'graduation'      => $graduationBlock,
            'university'      => $university ? array_merge($university->toArray(), $university->brandingUrls(), [
                'logo_url' => $this->url($university->logo_path),
            ]) : null,
            'faculty'         => $this->facultyBlock($facultyId),
            'project'         => $this->projectBlock((int) ($student['user_id'] ?? 0)),
            'degree_template' => GraduationDegreeTemplates::resolve(
                $graduation->faculty_name_ar ?: ($student['faculty_name_ar'] ?? null),
                $graduation->faculty_name_en ?: ($student['faculty_name_en'] ?? null),
                $graduation->department_name_ar ?: ($student['department_name_ar'] ?? null),
                $graduation->department_name_en ?: ($student['department_name_en'] ?? null)
            ),
        ];
    }

    /**
     * معاينة الشهادة قبل الاعتماد: نفس شكل payload() بالظبط لكن من غير ما يتحفظ أي حاجة.
     * الحقول الفاضية بترجع للقيم التلقائية من ملف الطالب (نفس قاعدة GraduationService::approve()).
     * رقم الشهادة ومعاينته "PREVIEW" ومفيش بصمة سلامة، والواجهة بتحط علامة "معاينة" على الورقة.
     *
     * @param array<string,mixed> $student ناتج StudentRepository::withProfileDetails()
     * @param array<string,mixed> $fields  نفس حقول نموذج الاعتماد
     * @return array<string,mixed>
     */
    public function previewPayload(array $student, array $fields, ?University $university): array
    {
        $pick = static function (string $key, $default) use ($fields) {
            $v = trim((string) ($fields[$key] ?? ''));
            return $v === '' ? $default : $v;
        };

        $facAr = $pick('faculty_name_ar', $student['faculty_name_ar'] ?? $student['faculty'] ?? null);
        $facEn = $pick('faculty_name_en', $student['faculty_name_en'] ?? $student['faculty'] ?? null);
        $depAr = $pick('department_name_ar', $student['department_name_ar'] ?? $student['department'] ?? null);
        $depEn = $pick('department_name_en', $student['department_name_en'] ?? $student['department'] ?? null);
        $tpl = GraduationDegreeTemplates::resolve($facAr, $facEn, $depAr, $depEn);

        $date = trim((string) ($fields['graduation_date'] ?? ''));
        if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) {
            $date = now()->toDateString();
        }
        $gpaIn = $fields['final_gpa'] ?? null;
        $gpa = ($gpaIn !== null && trim((string) $gpaIn) !== '' && is_numeric($gpaIn) && (float) $gpaIn >= 0 && (float) $gpaIn <= 4)
            ? (float) $gpaIn
            : (isset($student['gpa']) && $student['gpa'] !== '' ? (float) $student['gpa'] : null);

        $record = new GraduationRecord([
            'student_id'         => (int) ($student['id'] ?? 0),
            'university_id'      => $university ? (int) $university->id : 0,
            'status'             => 'graduated',
            'graduation_date'    => $date,
            'final_gpa'          => $gpa,
            'degree_title_ar'    => $pick('degree_title_ar', $tpl['ar'] ?? null),
            'degree_title_en'    => $pick('degree_title_en', $tpl['en'] ?? null),
            'faculty_name_ar'    => $facAr,
            'faculty_name_en'    => $facEn,
            'department_name_ar' => $depAr,
            'department_name_en' => $depEn,
            'certificate_number' => 'PREVIEW',
            'approved_at'        => now(),
        ]);

        $out = $this->payload($student, $record, $university);
        $out['graduation']['integrity_code'] = null;
        $out['preview'] = true;

        return $out;
    }

    /** بيانات الطالب الكاملة المطبوعة على الشهادة. */
    private function studentBlock(array $student, int $studentId): array
    {
        $personal = [];
        if ($studentId && Schema::hasTable('student_personal_data')) {
            $row = DB::table('student_personal_data')->where('student_id', $studentId)->first();
            $personal = $row ? (array) $row : [];
        }

        $photoPath = null;
        try {
            $photoPath = $this->photos->idPhotoFor((int) ($student['user_id'] ?? 0));
        } catch (\Throwable $e) {
            $photoPath = $student['avatar_path'] ?? null;
        }

        // الحقول الحساسة اللي مالهاش لازمة على الشهادة (إيميل، تليفون، حالة الحساب...) ما بتتبعتش.
        return [
            'id'             => $studentId,
            'full_name'      => $student['full_name'] ?? null,
            'name_ar'        => $student['name_ar'] ?? null,
            'name_en'        => $student['name_en'] ?? null,
            'student_number' => $student['student_number'] ?? null,
            'national_id'    => $personal['national_id'] ?? null,
            'passport_number' => $personal['passport_number'] ?? null,
            'nationality'    => $personal['nationality'] ?? null,
            'gender'         => $personal['gender'] ?? null,
            'birth_date'     => $personal['birth_date'] ?? null,
            'birth_place'    => $personal['birth_place'] ?? ($personal['governorate'] ?? null),
            'photo_url'      => $this->url($photoPath),
            'faculty_name_ar'    => $student['faculty_name_ar'] ?? null,
            'faculty_name_en'    => $student['faculty_name_en'] ?? null,
            'department_name_ar' => $student['department_name_ar'] ?? null,
            'department_name_en' => $student['department_name_en'] ?? null,
            'gpa'            => $student['gpa'] ?? null,
            'study_start_date' => $student['study_start_date'] ?? null,
        ] + $this->programBlock((int) ($student['program_id'] ?? 0));
    }

    /** البرنامج الدراسي ومدته. @return array<string,mixed> */
    private function programBlock(int $programId): array
    {
        $p = $programId && Schema::hasTable('programs') ? DB::table('programs')->where('id', $programId)->first() : null;

        return [
            'program_name_ar' => $p->name_ar ?? null,
            'program_name_en' => $p->name_en ?? null,
            'duration_years'  => isset($p->duration_years) ? (float) $p->duration_years : null,
        ];
    }

    /** أحدث مشروع تخرج بدرجة معتمدة (لو موجود) — العنوان والتقدير بس. */
    private function projectBlock(int $userId): ?array
    {
        if (!$userId) {
            return null;
        }
        try {
            $g = app(\App\Repositories\ProjectGradeRepository::class)->finalGradesForUser($userId)[0] ?? null;
        } catch (\Throwable $e) {
            report($e);
            return null;
        }

        return $g ? ['title_ar' => $g['title_ar'] ?? null, 'title_en' => $g['title_en'] ?? null, 'letter_grade' => $g['letter_grade'] ?? null] : null;
    }

    /** هوية الكلية على الشهادة: الشعار + الختم + توقيع العميد واسمه ولقبه. */
    private function facultyBlock(int $facultyId): ?array
    {
        if (!$facultyId) {
            return null;
        }
        $f = DB::table('faculties')->where('id', $facultyId)->first();
        if (!$f) {
            return null;
        }
        // الأعمدة دي بتيجي من migration مستندات الطلبات الإدارية، فنقراها بحذر لو لسه ما اتعملتش.
        $get = fn (string $col) => property_exists($f, $col) ? $f->{$col} : null;

        return [
            'id'                  => (int) $f->id,
            'name_ar'             => $f->name_ar,
            'name_en'             => $f->name_en,
            'logo_url'            => $this->url($f->logo_path ?? null),
            'stamp_url'           => $this->url($get('stamp_path')),
            'signature_url'       => $this->url($get('signature_path')),
            'dean_signature_url'  => $this->url($get('dean_signature_path')),
            'seal_url'            => $this->url($get('seal_path')),
            'dean_name_ar'        => $get('dean_name_ar'),
            'dean_name_en'        => $get('dean_name_en'),
            'dean_title_ar'       => $get('dean_title_ar'),
            'dean_title_en'       => $get('dean_title_en'),
        ];
    }

    /** مسار نسبي جوه public/ → رابط كامل (نفس اتفاقية University::brandingUrls). */
    private function url(?string $path): ?string
    {
        $path = trim((string) $path);
        if ($path === '') {
            return null;
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        return asset(ltrim($path, '/'));
    }
}
