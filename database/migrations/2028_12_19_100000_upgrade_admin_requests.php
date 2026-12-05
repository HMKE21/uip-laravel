<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الطلبات الإدارية — ترقية كاملة (مطالبة دفع + إصدار مستند رسمي قابل للتحقق + استرداد).
 *
 *  admin_request_types : إعدادات كل نوع مستند لكل جامعة (السعر، الإتاحة، مدة الصلاحية، مسار الموافقة، مهلة الإنجاز...).
 *                        لو الجامعة ماعدّلتش حاجة بيتستخدم الافتراضي من AdminRequestService::DEFAULTS (الصف بيتكوّن عند أول تعديل).
 *  admin_requests      : أعمدة جديدة —
 *      الطلب: copies (عدد النسخ) · doc_lang (ar | en | both)
 *      الدفع: student_fee_id / fee_item_id (المطالبة في نظام المصاريف) · fee_amount · payment_due_at · paid_at
 *      الإنجاز: sla_due_at (آخر موعد لإنجاز الطلب بعد الدفع)
 *      الإصدار: document_no · verify_token (للـ QR) · issued_at · issued_by_user_id · valid_until · doc_snapshot (بيانات المستند وقت الإصدار — ثابتة)
 *      المتابعة: downloads · last_downloaded_at
 *      الإبطال: revoked_at · revoked_reason · revoked_by_user_id
 *      الاسترداد: refund_status (due | refunded) · refund_note · refunded_at
 *  status بقى يشمل: awaiting_payment (مطالبة صادرة منتظرة السداد) · pending (مدفوع وتحت المراجعة) · approved (صدر المستند) · rejected · cancelled · expired.
 *  كل الأعمدة الجديدة nullable أو ليها default، فالطلبات القديمة بتفضل شغالة (وأي طلب قديم معتمد بيتصدر له رقم مستند أول ما يتحمّل).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('admin_request_types')) {
            Schema::create('admin_request_types', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id')->index();
                $table->string('type_key', 24);
                $table->boolean('enabled')->default(true);
                $table->decimal('price', 10, 2)->default(0);
                $table->string('currency', 3)->default('EGP');
                $table->string('approval', 20)->default('faculty_university');   // faculty | university | faculty_university
                $table->unsignedSmallInteger('validity_days')->nullable();       // null = بدون انتهاء
                $table->unsignedTinyInteger('processing_days')->default(3);      // مهلة الإنجاز بعد الدفع
                $table->unsignedTinyInteger('payment_days')->default(3);         // مهلة سداد المطالبة قبل إلغاء الطلب تلقائيًا
                $table->unsignedTinyInteger('max_copies')->default(3);
                $table->boolean('requires_purpose')->default(false);
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
                $table->unique(['university_id', 'type_key']);
            });
        }

        if (Schema::hasTable('admin_requests')) {
            Schema::table('admin_requests', function (Blueprint $table) {
                $add = function (string $col, callable $def) use ($table) {
                    if (!Schema::hasColumn('admin_requests', $col)) {
                        $def($table);
                    }
                };
                $add('copies', fn ($t) => $t->unsignedTinyInteger('copies')->default(1));
                $add('doc_lang', fn ($t) => $t->string('doc_lang', 4)->default('ar'));
                $add('student_fee_id', fn ($t) => $t->unsignedBigInteger('student_fee_id')->nullable()->index());
                $add('fee_item_id', fn ($t) => $t->unsignedBigInteger('fee_item_id')->nullable());
                $add('fee_amount', fn ($t) => $t->decimal('fee_amount', 10, 2)->default(0));
                $add('payment_due_at', fn ($t) => $t->dateTime('payment_due_at')->nullable());
                $add('paid_at', fn ($t) => $t->dateTime('paid_at')->nullable());
                $add('sla_due_at', fn ($t) => $t->dateTime('sla_due_at')->nullable());
                $add('document_no', fn ($t) => $t->string('document_no', 32)->nullable()->unique());
                $add('verify_token', fn ($t) => $t->string('verify_token', 32)->nullable()->unique());
                $add('issued_at', fn ($t) => $t->dateTime('issued_at')->nullable());
                $add('issued_by_user_id', fn ($t) => $t->unsignedBigInteger('issued_by_user_id')->nullable());
                $add('valid_until', fn ($t) => $t->date('valid_until')->nullable());
                $add('doc_snapshot', fn ($t) => $t->longText('doc_snapshot')->nullable());
                $add('downloads', fn ($t) => $t->unsignedInteger('downloads')->default(0));
                $add('last_downloaded_at', fn ($t) => $t->dateTime('last_downloaded_at')->nullable());
                $add('revoked_at', fn ($t) => $t->dateTime('revoked_at')->nullable());
                $add('revoked_reason', fn ($t) => $t->string('revoked_reason', 500)->nullable());
                $add('revoked_by_user_id', fn ($t) => $t->unsignedBigInteger('revoked_by_user_id')->nullable());
                $add('refund_status', fn ($t) => $t->string('refund_status', 10)->nullable()->index());
                $add('refund_note', fn ($t) => $t->string('refund_note', 500)->nullable());
                $add('refunded_at', fn ($t) => $t->dateTime('refunded_at')->nullable());
            });

            // status كان string(12) و 'awaiting_payment' أطول — نوسّع الأعمدة اللي محتاجة.
            Schema::table('admin_requests', function (Blueprint $table) {
                $table->string('status', 20)->default('pending')->change();
                $table->string('type', 32)->change();
            });
        }

        if (Schema::hasTable('admin_request_events')) {
            Schema::table('admin_request_events', function (Blueprint $table) {
                $table->string('action', 24)->change();
                $table->string('role', 16)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_requests')) {
            $cols = ['copies', 'doc_lang', 'student_fee_id', 'fee_item_id', 'fee_amount', 'payment_due_at', 'paid_at', 'sla_due_at',
                'document_no', 'verify_token', 'issued_at', 'issued_by_user_id', 'valid_until', 'doc_snapshot', 'downloads',
                'last_downloaded_at', 'revoked_at', 'revoked_reason', 'revoked_by_user_id', 'refund_status', 'refund_note', 'refunded_at'];
            foreach ($cols as $c) {
                if (Schema::hasColumn('admin_requests', $c)) {
                    Schema::table('admin_requests', function (Blueprint $t) use ($c) {
                        if (in_array($c, ['document_no', 'verify_token'], true)) {
                            $t->dropUnique([$c]);
                        }
                        $t->dropColumn($c);
                    });
                }
            }
        }
        Schema::dropIfExists('admin_request_types');
    }
};
