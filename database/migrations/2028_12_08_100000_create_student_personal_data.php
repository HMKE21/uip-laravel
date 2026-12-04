<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * البيانات الشخصية والقانونية للطالب (ملف الطالب في لوحة الجامعة/الكلية).
 * جدول منفصل بدل ما نكبّر students: بيانات حسّاسة بتتقرا وتتعدّل من الإدارة بس، وبتتسجّل في الـ audit log.
 *  - الهوية: الرقم القومي (14 رقم، فريد داخل الجامعة)، جواز السفر، الجنسية، الديانة، النوع، تاريخ ومحل الميلاد، المحافظة (من الرقم القومي).
 *  - الأسرة: اسم الأب/الأم (وظيفة ورقم تليفون)، ولي الأمر، جهة اتصال الطوارئ.
 *  - الإقامة: العنوان، المدينة، محافظة الإقامة، تليفون إضافي.
 *  - القانوني: الموقف من التجنيد، الحالة الاجتماعية.
 *  - القبول: الشهادة الثانوية (النوع/السنة/المجموع/النسبة/المدرسة) + نوع القبول.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_personal_data')) {
            return;
        }
        Schema::create('student_personal_data', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('student_id')->unique();
            // الهوية
            $t->string('national_id', 14)->nullable()->index();
            $t->string('passport_number', 30)->nullable();
            $t->string('nationality', 60)->nullable();
            $t->string('religion', 30)->nullable();
            $t->string('gender', 10)->nullable();            // male | female
            $t->date('birth_date')->nullable();
            $t->string('birth_place', 120)->nullable();
            $t->string('governorate_code', 2)->nullable();
            $t->string('governorate', 80)->nullable();        // محافظة الميلاد (بالعربي)
            // الأسرة
            $t->string('father_name', 150)->nullable();
            $t->string('father_job', 120)->nullable();
            $t->string('father_phone', 30)->nullable();
            $t->string('father_national_id', 14)->nullable();
            $t->string('mother_name', 150)->nullable();
            $t->string('mother_phone', 30)->nullable();
            $t->string('guardian_name', 150)->nullable();
            $t->string('guardian_relation', 60)->nullable();
            $t->string('guardian_phone', 30)->nullable();
            $t->string('emergency_name', 150)->nullable();
            $t->string('emergency_phone', 30)->nullable();
            // الإقامة والتواصل
            $t->string('address', 300)->nullable();
            $t->string('city', 100)->nullable();
            $t->string('residence_governorate', 80)->nullable();
            $t->string('alt_phone', 30)->nullable();
            // قانوني
            $t->string('military_status', 30)->nullable();    // completed | exempted | postponed | not_required
            $t->string('marital_status', 20)->nullable();     // single | married | divorced | widowed
            // القبول
            $t->string('admission_type', 40)->nullable();
            $t->string('secondary_certificate', 80)->nullable();
            $t->unsignedSmallInteger('secondary_year')->nullable();
            $t->decimal('secondary_score', 7, 2)->nullable();
            $t->decimal('secondary_percentage', 5, 2)->nullable();
            $t->string('secondary_school', 150)->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('updated_by_user_id')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_personal_data');
    }
};
