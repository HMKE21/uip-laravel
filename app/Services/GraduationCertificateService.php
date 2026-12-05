<?php

namespace App\Services;

use App\Models\GraduationRecord;
use App\Models\University;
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

        return [
            'student'         => $this->studentBlock($student, $studentId),
            'graduation'      => $graduation->toArray(),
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
