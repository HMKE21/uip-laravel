<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1) صورة الكارت 4×6:
 *    user_profile_photos.id_photo_path : نسخة 400×600 (نسبة 2:3 = 4×6) بتتولّد تلقائيًا من الصورة الشخصية وقت الرفع، وهي اللي بتتطبع على الكارت
 *                                        وبتظهر في صفحة التحقق.
 *    user_profile_photos.id_photo_src  : مسار الصورة المصغّرة (users.avatar_path) اللي اتولّدت منها — لو الصورة اتغيّرت من مكان تاني بنرجع
 *                                        لـ avatar_path بدل ما نعرض نسخة قديمة.
 * 2) كروت هوية هيئة التدريس والعاملين (دكتور / معيد / عميد / موظف):
 *    staff_id_cards : نفس فكرة student_id_cards بس من غير رسوم (الحالة ready → printed | void)،
 *                     وبتشارك إعدادات الشكل/الصلاحية في id_card_settings (جامعة/كلية).
 * كل حاجة nullable أو ليها default، ومفيش حاجة قديمة بتتأثر.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_profile_photos')) {
            Schema::table('user_profile_photos', function (Blueprint $table) {
                if (!Schema::hasColumn('user_profile_photos', 'id_photo_path')) {
                    $table->string('id_photo_path', 255)->nullable();
                }
                if (!Schema::hasColumn('user_profile_photos', 'id_photo_src')) {
                    $table->string('id_photo_src', 255)->nullable();
                }
            });
        }

        if (!Schema::hasTable('staff_id_cards')) {
            Schema::create('staff_id_cards', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->unsignedBigInteger('faculty_id')->nullable()->index();
                $table->unsignedBigInteger('staff_id')->index();                  // academic_staff.id
                $table->string('serial', 24)->unique();                           // IDF-2026-000123
                $table->string('qr_token', 40)->unique();                         // اللي بيتحط في الـ QR للتحقق
                $table->string('reason', 14)->default('initial');                 // initial | new_year | lost | damaged | stolen | data_change
                $table->string('status', 16)->default('ready')->index();          // ready | printed | void
                $table->string('kind', 12)->default('doctor');                    // doctor | ta | dean | employee (وقت الإصدار)
                $table->string('study_year_label', 12)->nullable();               // 2026/2027
                $table->date('valid_until')->nullable();
                $table->unsignedBigInteger('requested_by_user_id')->nullable();
                $table->string('requested_by_role', 20)->nullable();
                $table->unsignedBigInteger('printed_by_user_id')->nullable();
                $table->timestamp('printed_at')->nullable();
                $table->unsignedSmallInteger('print_count')->default(0);
                $table->timestamp('voided_at')->nullable();
                $table->string('void_reason', 300)->nullable();
                $table->string('note', 500)->nullable();
                $table->json('snapshot')->nullable();
                $table->timestamps();
                $table->index(['staff_id', 'status'], 'idx_staff_id_cards_staff_status');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_id_cards');
        if (Schema::hasTable('user_profile_photos')) {
            Schema::table('user_profile_photos', function (Blueprint $table) {
                foreach (['id_photo_path', 'id_photo_src'] as $col) {
                    if (Schema::hasColumn('user_profile_photos', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
