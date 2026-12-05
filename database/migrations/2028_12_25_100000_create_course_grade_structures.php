<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * هيكل درجة المقرر (من 100): ميد تيرم (افتراضي 25) + فاينل (افتراضي 50) + أعمال فصلية (افتراضي 25: عملي / كويزات / تكليفات / حضور …).
 *  - course_grade_structures        : السقف الأقصى لكل فئة + الحد الأدنى لنجاح الفاينل (اختياري) لكل مقرر.
 *  - course_grade_components.category : فئة المكوّن (midterm | final | coursework) — الامتحانات بتتصنّف من exam_type.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('course_grade_structures')) {
            Schema::create('course_grade_structures', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('course_id')->unique();
                $table->decimal('midterm_max', 6, 2)->default(25);
                $table->decimal('final_max', 6, 2)->default(50);
                $table->decimal('coursework_max', 6, 2)->default(25);
                $table->decimal('final_min_pct', 5, 2)->nullable();   // الطالب لازم ياخد على الأقل النسبة دي من درجة الفاينل وإلا راسب
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
            });
        }
        if (Schema::hasTable('course_grade_components') && !Schema::hasColumn('course_grade_components', 'category')) {
            Schema::table('course_grade_components', function (Blueprint $table) {
                $table->string('category', 12)->default('coursework')->after('kind');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('course_grade_structures');
        if (Schema::hasColumn('course_grade_components', 'category')) {
            Schema::table('course_grade_components', fn (Blueprint $t) => $t->dropColumn('category'));
        }
    }
};
