<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الرقم الجامعي / رقم عضو هيئة التدريس التلقائي + بيانات إضافية للدكاترة والمعيدين.
 *
 *  - faculties.code / departments.code : كود قصير بيدخل في الرقم (مثال: 03 أو CS).
 *  - universities.student_id_pattern / staff_id_pattern / id_auto_generate : نمط الرقم + تشغيل/إيقاف التوليد.
 *  - id_counters : عدّاد لكل (جامعة، نوع، نطاق) — بيتحدّث داخل transaction عشان ما يتكررش رقم.
 *  - academic_staff : تخصص، مكتب، ساعات مكتبية، نوع التعيين.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('faculties') && !Schema::hasColumn('faculties', 'code')) {
            Schema::table('faculties', function (Blueprint $table) {
                $table->string('code', 12)->nullable();
            });
        }
        if (Schema::hasTable('departments') && !Schema::hasColumn('departments', 'code')) {
            Schema::table('departments', function (Blueprint $table) {
                $table->string('code', 12)->nullable();
            });
        }

        if (Schema::hasTable('universities')) {
            Schema::table('universities', function (Blueprint $table) {
                if (!Schema::hasColumn('universities', 'student_id_pattern')) {
                    $table->string('student_id_pattern', 80)->default('{YY}{FAC}{SEQ:4}');
                }
                if (!Schema::hasColumn('universities', 'staff_id_pattern')) {
                    $table->string('staff_id_pattern', 80)->default('T{YY}{SEQ:4}');
                }
                if (!Schema::hasColumn('universities', 'id_auto_generate')) {
                    $table->boolean('id_auto_generate')->default(1);
                }
            });
        }

        if (!Schema::hasTable('id_counters')) {
            Schema::create('id_counters', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id');
                $table->string('kind', 16);            // student | staff
                $table->string('scope_key', 120);      // الجزء الثابت من النمط بعد التعويض (السنة + الكلية ...)
                $table->unsignedBigInteger('last_value')->default(0);
                $table->timestamps();
                $table->unique(['university_id', 'kind', 'scope_key'], 'uq_id_counters_scope');
            });
        }

        if (Schema::hasTable('academic_staff')) {
            Schema::table('academic_staff', function (Blueprint $table) {
                if (!Schema::hasColumn('academic_staff', 'specialization')) {
                    $table->string('specialization', 200)->nullable();
                }
                if (!Schema::hasColumn('academic_staff', 'office_location')) {
                    $table->string('office_location', 160)->nullable();
                }
                if (!Schema::hasColumn('academic_staff', 'office_hours')) {
                    $table->string('office_hours', 255)->nullable();
                }
                if (!Schema::hasColumn('academic_staff', 'employment_type')) {
                    $table->string('employment_type', 20)->nullable(); // full_time | part_time | visiting
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('academic_staff')) {
            Schema::table('academic_staff', function (Blueprint $table) {
                foreach (['specialization', 'office_location', 'office_hours', 'employment_type'] as $c) {
                    if (Schema::hasColumn('academic_staff', $c)) {
                        $table->dropColumn($c);
                    }
                }
            });
        }
        Schema::dropIfExists('id_counters');
        if (Schema::hasTable('universities')) {
            Schema::table('universities', function (Blueprint $table) {
                foreach (['student_id_pattern', 'staff_id_pattern', 'id_auto_generate'] as $c) {
                    if (Schema::hasColumn('universities', $c)) {
                        $table->dropColumn($c);
                    }
                }
            });
        }
        foreach (['departments', 'faculties'] as $t) {
            if (Schema::hasTable($t) && Schema::hasColumn($t, 'code')) {
                Schema::table($t, function (Blueprint $table) {
                    $table->dropColumn('code');
                });
            }
        }
    }
};
