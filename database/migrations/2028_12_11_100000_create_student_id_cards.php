<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * كروت الهوية الجامعية (ID cards).
 *
 *  id_card_settings : إعدادات الطباعة والرسوم لكل جامعة (وممكن override لكل كلية):
 *                     رسوم بدل الفاقد / التالف / المسروق / أول إصدار، مدة الصلاحية، اللون، نص ظهر الكارت، وهل الدفع شرط للطباعة.
 *  student_id_cards : سجل كل كارت اتطلب/اتطبع للطالب (الأول، تجديد بداية السنة، بدل فاقد/تالف/مسروق، تعديل بيانات)
 *                     بحالته (awaiting_payment → ready → printed | void) ورابطه بمستحق المصاريف (student_fees) لو عليه رسوم.
 *  fee_items.source : علامة بتفرّق بنود المصاريف اللي بتتولّد تلقائيًا من الكروت ('id_card') عن البنود العادية،
 *                     عشان متزحمش شاشة «البنود» — لكنها بتظهر عادي في «سجل المستحقات» وعند الطالب في صفحة المصاريف.
 * كل الأعمدة الجديدة nullable أو ليها default، فمفيش حاجة قديمة بتتأثر.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('id_card_settings')) {
            Schema::create('id_card_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->unsignedBigInteger('faculty_id')->nullable()->index();   // null = إعداد الجامعة العام
                $table->decimal('first_issue_fee', 10, 2)->default(0);            // أول كارت / تجديد بداية السنة (غالبًا 0)
                $table->decimal('lost_fee', 10, 2)->default(0);                   // بدل فاقد
                $table->decimal('damaged_fee', 10, 2)->default(0);                // بدل تالف
                $table->decimal('stolen_fee', 10, 2)->default(0);                 // بدل مسروق
                $table->boolean('require_payment')->default(true);                // لازم يتدفع قبل ما نطبع؟
                $table->unsignedTinyInteger('payment_due_days')->default(7);      // مهلة سداد مطالبة الكارت
                $table->unsignedTinyInteger('validity_years')->default(1);        // صلاحية الكارت بالسنين من تاريخ الطباعة
                $table->string('primary_color', 9)->default('#0f4c81');
                $table->string('accent_color', 9)->default('#c9a227');
                $table->string('back_text_ar', 600)->nullable();
                $table->string('back_text_en', 600)->nullable();
                $table->string('return_address', 300)->nullable();
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
                $table->unique(['university_id', 'faculty_id'], 'uq_id_card_settings_scope');
            });
        }

        if (!Schema::hasTable('student_id_cards')) {
            Schema::create('student_id_cards', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->unsignedBigInteger('faculty_id')->nullable()->index();
                $table->unsignedBigInteger('student_id')->index();
                $table->string('serial', 24)->unique();                           // رقم الكارت المطبوع (مثلًا IDC-2026-000123)
                $table->string('qr_token', 40)->unique();                         // اللي بيتحط في الـ QR للتحقق
                $table->string('reason', 14)->default('initial');                 // initial | new_year | lost | damaged | stolen | data_change
                $table->string('status', 16)->default('ready')->index();          // awaiting_payment | ready | printed | void
                $table->unsignedTinyInteger('academic_year')->nullable();         // الفرقة وقت الإصدار
                $table->string('study_year_label', 12)->nullable();               // 2026/2027
                $table->unsignedBigInteger('student_fee_id')->nullable()->index();// مستحق المصاريف المرتبط
                $table->unsignedBigInteger('fee_item_id')->nullable();
                $table->decimal('fee_amount', 10, 2)->default(0);
                $table->date('valid_until')->nullable();
                $table->unsignedBigInteger('requested_by_user_id')->nullable();
                $table->string('requested_by_role', 20)->nullable();
                $table->unsignedBigInteger('printed_by_user_id')->nullable();
                $table->timestamp('printed_at')->nullable();
                $table->unsignedSmallInteger('print_count')->default(0);
                $table->timestamp('voided_at')->nullable();
                $table->string('void_reason', 300)->nullable();
                $table->string('note', 500)->nullable();
                $table->json('snapshot')->nullable();                             // بيانات الكارت وقت الطباعة (اسم/كلية/فرقة…)
                $table->timestamps();
                $table->index(['student_id', 'status'], 'idx_id_cards_student_status');
            });
        }

        if (Schema::hasTable('fee_items') && !Schema::hasColumn('fee_items', 'source')) {
            Schema::table('fee_items', function (Blueprint $table) {
                $table->string('source', 16)->nullable()->index();                // null = بند عادي | 'id_card'
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('fee_items') && Schema::hasColumn('fee_items', 'source')) {
            Schema::table('fee_items', function (Blueprint $table) {
                $table->dropColumn('source');
            });
        }
        Schema::dropIfExists('student_id_cards');
        Schema::dropIfExists('id_card_settings');
    }
};
