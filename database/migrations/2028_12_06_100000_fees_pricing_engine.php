<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * محرك المصاريف (التسعير + الخصومات + الغرامات + طرق الدفع + الإيميلات).
 *
 *  fee_items (إضافات)    : استهداف (كلية/قسم/فرقة) + تسعير (ثابت | بالساعة المعتمدة) + موعد استحقاق بالدقيقة (due_at, UTC)
 *                          + سياسة غرامة التأخير + أيام التنبيه + اختيار طرق الدفع.
 *  student_fees (إضافات) : due_at + ساعات الطالب وقت الإصدار + تتبّع الإيميلات المبعوتة (عشان متتكررش).
 *  fee_lines             : تفصيل المبلغ لكل طالب (base | discount | penalty | adjustment) — student_fees.amount = مجموعها.
 *  fee_discounts         : قواعد خصم (نسبة/مبلغ) بشرط (الكل | معدل أدنى | فرقة | قسم | يدوي).
 *  fee_discount_students : الطلاب اللي اتمنحوا خصم يدوي.
 *  fee_methods           : طرق الدفع (إزاي وفين) لكل جامعة/كلية.
 * كل الأعمدة الجديدة nullable أو ليها default، فالبنود والمستحقات القديمة (والصيفي) بتفضل شغالة زي ما هي.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_items', function (Blueprint $table) {
            if (!Schema::hasColumn('fee_items', 'department_id')) {
                $table->unsignedBigInteger('department_id')->nullable()->index()->after('faculty_id');
            }
            if (!Schema::hasColumn('fee_items', 'academic_year')) {
                $table->unsignedTinyInteger('academic_year')->nullable()->after('department_id');
            }
            if (!Schema::hasColumn('fee_items', 'description')) {
                $table->text('description')->nullable();
            }
            if (!Schema::hasColumn('fee_items', 'pricing_mode')) {
                $table->string('pricing_mode', 12)->default('fixed');            // fixed | per_credit
            }
            if (!Schema::hasColumn('fee_items', 'per_credit_amount')) {
                $table->decimal('per_credit_amount', 10, 2)->nullable();
            }
            if (!Schema::hasColumn('fee_items', 'min_hours')) {
                $table->unsignedTinyInteger('min_hours')->nullable();
            }
            if (!Schema::hasColumn('fee_items', 'max_hours')) {
                $table->unsignedTinyInteger('max_hours')->nullable();
            }
            if (!Schema::hasColumn('fee_items', 'apply_discounts')) {
                $table->boolean('apply_discounts')->default(true);
            }
            if (!Schema::hasColumn('fee_items', 'due_at')) {
                $table->dateTime('due_at')->nullable();
            }
            if (!Schema::hasColumn('fee_items', 'late_type')) {
                $table->string('late_type', 10)->default('none');                // none | fixed | percent | per_day | per_week
            }
            if (!Schema::hasColumn('fee_items', 'late_value')) {
                $table->decimal('late_value', 10, 2)->default(0);
            }
            if (!Schema::hasColumn('fee_items', 'late_cap')) {
                $table->decimal('late_cap', 10, 2)->nullable();
            }
            if (!Schema::hasColumn('fee_items', 'grace_days')) {
                $table->unsignedTinyInteger('grace_days')->default(0);
            }
            if (!Schema::hasColumn('fee_items', 'remind_days')) {
                $table->unsignedTinyInteger('remind_days')->default(3);
            }
            if (!Schema::hasColumn('fee_items', 'send_email')) {
                $table->boolean('send_email')->default(true);
            }
            if (!Schema::hasColumn('fee_items', 'method_ids')) {
                $table->json('method_ids')->nullable();                           // null = كل الطرق المفعّلة
            }
        });

        Schema::table('student_fees', function (Blueprint $table) {
            if (!Schema::hasColumn('student_fees', 'due_at')) {
                $table->dateTime('due_at')->nullable();
            }
            if (!Schema::hasColumn('student_fees', 'credit_hours')) {
                $table->unsignedSmallInteger('credit_hours')->nullable();
            }
            foreach (['issued_email_at', 'reminder_sent_at', 'overdue_sent_at'] as $col) {
                if (!Schema::hasColumn('student_fees', $col)) {
                    $table->timestamp($col)->nullable();
                }
            }
        });

        if (!Schema::hasTable('fee_lines')) {
            Schema::create('fee_lines', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('student_fee_id')->index();
                $table->string('kind', 12);                                       // base | discount | penalty | adjustment
                $table->string('label', 160)->nullable();
                $table->decimal('amount', 10, 2);                                 // الخصم بالسالب
                $table->json('meta')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('fee_discounts')) {
            Schema::create('fee_discounts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->unsignedBigInteger('faculty_id')->nullable()->index();
                $table->string('name', 160);
                $table->string('type', 8)->default('percent');                    // percent | fixed
                $table->decimal('value', 10, 2);
                $table->string('applies_kind', 16)->nullable();                   // null = كل أنواع البنود
                $table->string('condition', 14)->default('none');                 // none | min_gpa | academic_year | department | manual
                $table->string('condition_value', 40)->nullable();
                $table->unsignedBigInteger('department_id')->nullable();
                $table->boolean('active')->default(true);
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('fee_discount_students')) {
            Schema::create('fee_discount_students', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('discount_id')->index();
                $table->unsignedBigInteger('student_id')->index();
                $table->timestamps();
                $table->unique(['discount_id', 'student_id']);
            });
        }

        if (!Schema::hasTable('fee_methods')) {
            Schema::create('fee_methods', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->unsignedBigInteger('faculty_id')->nullable()->index();
                $table->string('kind', 16)->default('bank_transfer');             // bank_transfer | instapay | wallet | cash | card | other
                $table->string('label', 120);
                $table->string('account_name', 160)->nullable();
                $table->string('account_number', 120)->nullable();
                $table->text('instructions')->nullable();
                $table->boolean('active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->unsignedBigInteger('created_by_user_id')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fee_methods');
        Schema::dropIfExists('fee_discount_students');
        Schema::dropIfExists('fee_discounts');
        Schema::dropIfExists('fee_lines');
        foreach (['issued_email_at', 'reminder_sent_at', 'overdue_sent_at', 'credit_hours', 'due_at'] as $c) {
            if (Schema::hasColumn('student_fees', $c)) {
                Schema::table('student_fees', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
        foreach (['method_ids', 'send_email', 'remind_days', 'grace_days', 'late_cap', 'late_value', 'late_type', 'due_at', 'apply_discounts', 'max_hours', 'min_hours', 'per_credit_amount', 'pricing_mode', 'description', 'academic_year', 'department_id'] as $c) {
            if (Schema::hasColumn('fee_items', $c)) {
                Schema::table('fee_items', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
    }
};
