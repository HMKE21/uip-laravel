<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * المصاريف: الأقساط + صورة إيصال الدفع.
 *
 *  fee_plans        : خطط أقساط لبند رسوم (مثلًا «قسطين»، «3 أقساط»، «4 أقساط») — كل خطة صفوف {pct, due_at} مجموع النسب = 100.
 *  fee_installments : أقساط كل طالب (بتتولّد من الخطة على صافي المبلغ). المدفوع المؤكَّد بيتوزّع عليها بالترتيب.
 *  student_fees.plan_id          : الخطة اللي الطالب عليها (null = دفعة واحدة).
 *  fee_items.allow_plan_choice   : الطالب يقدر يختار خطته بنفسه (قبل أي دفعة).
 *  fee_payments.proof_*          : صورة/ملف إيصال التحويل (تخزين خاص — بيتسلّم بصلاحيات بس) + method_id طريقة الدفع المختارة.
 * كل الأعمدة الجديدة nullable أو ليها default، فالبنود والمستحقات القديمة بتفضل شغالة زي ما هي.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('fee_plans')) {
            Schema::create('fee_plans', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('fee_item_id')->index();
                $table->string('name', 120);
                $table->json('rows');                                   // [{pct: 25, due_at: "2028-12-20 09:00:00"}, ...] (UTC)
                $table->boolean('is_default')->default(false);          // بتتطبّق أوتوماتيك وقت الإصدار
                $table->boolean('active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('fee_installments')) {
            Schema::create('fee_installments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('student_fee_id')->index();
                $table->unsignedTinyInteger('seq');
                $table->decimal('amount', 10, 2);
                $table->dateTime('due_at')->nullable();
                $table->timestamps();
                $table->unique(['student_fee_id', 'seq']);
            });
        }

        Schema::table('student_fees', function (Blueprint $table) {
            if (!Schema::hasColumn('student_fees', 'plan_id')) {
                $table->unsignedBigInteger('plan_id')->nullable()->index();
            }
        });

        Schema::table('fee_items', function (Blueprint $table) {
            if (!Schema::hasColumn('fee_items', 'allow_plan_choice')) {
                $table->boolean('allow_plan_choice')->default(false);
            }
        });

        Schema::table('fee_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('fee_payments', 'method_id')) {
                $table->unsignedBigInteger('method_id')->nullable();
            }
            if (!Schema::hasColumn('fee_payments', 'proof_path')) {
                $table->string('proof_path', 500)->nullable();
            }
            if (!Schema::hasColumn('fee_payments', 'proof_name')) {
                $table->string('proof_name', 255)->nullable();
            }
            if (!Schema::hasColumn('fee_payments', 'proof_mime')) {
                $table->string('proof_mime', 120)->nullable();
            }
            if (!Schema::hasColumn('fee_payments', 'proof_size')) {
                $table->unsignedInteger('proof_size')->nullable();
            }
        });
    }

    public function down(): void
    {
        foreach (['proof_size', 'proof_mime', 'proof_name', 'proof_path', 'method_id'] as $c) {
            if (Schema::hasColumn('fee_payments', $c)) {
                Schema::table('fee_payments', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
        if (Schema::hasColumn('fee_items', 'allow_plan_choice')) {
            Schema::table('fee_items', fn (Blueprint $t) => $t->dropColumn('allow_plan_choice'));
        }
        if (Schema::hasColumn('student_fees', 'plan_id')) {
            Schema::table('student_fees', fn (Blueprint $t) => $t->dropColumn('plan_id'));
        }
        Schema::dropIfExists('fee_installments');
        Schema::dropIfExists('fee_plans');
    }
};
