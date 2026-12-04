<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ملف عضو هيئة التدريس (دكتور / معيد): البيانات الشخصية والوظيفية والعلمية.
 * نفس فكرة student_personal_data: جدول منفصل لبيانات حسّاسة بتتقرا وتتعدّل من الإدارة بس وبتتسجّل في الـ audit log.
 *  - الهوية: الرقم القومي (14 رقم، فريد داخل الجامعة)، جواز السفر، الجنسية، الديانة، النوع، الميلاد، المحافظة (من الرقم القومي).
 *  - القانوني: الحالة الاجتماعية، الموقف من التجنيد.
 *  - التواصل والإقامة: تليفون إضافي، بريد شخصي، العنوان، المدينة، محافظة الإقامة، جهة اتصال الطوارئ.
 *  - المؤهل: أعلى درجة علمية، التخصص الدقيق، الجامعة المانحة، الدولة، سنة الحصول عليها.
 *  - الوظيفة: المسمى الوظيفي، تاريخ التعيين، نهاية العقد، رقم قرار التعيين.
 *  - العلمي: اهتمامات بحثية، ORCID، Google Scholar، LinkedIn، موقع شخصي.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('academic_staff_personal_data')) {
            return;
        }
        Schema::create('academic_staff_personal_data', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('staff_id')->unique();
            // الهوية
            $t->string('national_id', 14)->nullable()->index();
            $t->string('passport_number', 30)->nullable();
            $t->string('nationality', 60)->nullable();
            $t->string('religion', 30)->nullable();
            $t->string('gender', 10)->nullable();             // male | female
            $t->date('birth_date')->nullable();
            $t->string('birth_place', 120)->nullable();
            $t->string('governorate_code', 2)->nullable();
            $t->string('governorate', 80)->nullable();         // محافظة الميلاد (بالعربي)
            // قانوني
            $t->string('marital_status', 20)->nullable();      // single | married | divorced | widowed
            $t->string('military_status', 30)->nullable();     // completed | exempted | postponed | not_required
            // التواصل والإقامة
            $t->string('alt_phone', 30)->nullable();
            $t->string('personal_email', 190)->nullable();
            $t->string('address', 300)->nullable();
            $t->string('city', 100)->nullable();
            $t->string('residence_governorate', 80)->nullable();
            $t->string('emergency_name', 150)->nullable();
            $t->string('emergency_relation', 60)->nullable();
            $t->string('emergency_phone', 30)->nullable();
            // المؤهل العلمي
            $t->string('highest_degree', 30)->nullable();      // bachelor | diploma | master | phd | other
            $t->string('degree_major', 150)->nullable();
            $t->string('degree_university', 150)->nullable();
            $t->string('degree_country', 80)->nullable();
            $t->unsignedSmallInteger('degree_year')->nullable();
            // الوظيفة
            $t->string('job_title', 150)->nullable();
            $t->date('hire_date')->nullable();
            $t->date('contract_end_date')->nullable();
            $t->string('appointment_decision_no', 60)->nullable();
            // العلمي
            $t->text('research_interests')->nullable();
            $t->string('orcid', 30)->nullable();
            $t->string('google_scholar_url', 255)->nullable();
            $t->string('linkedin_url', 255)->nullable();
            $t->string('website_url', 255)->nullable();
            $t->text('notes')->nullable();
            $t->unsignedBigInteger('updated_by_user_id')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academic_staff_personal_data');
    }
};
