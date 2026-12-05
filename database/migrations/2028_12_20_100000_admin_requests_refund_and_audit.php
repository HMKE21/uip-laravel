<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الطلبات الإدارية — أعمدة إضافية:
 *  refund_amount     : المبلغ الفعلي المستحق للاسترداد (ممكن يبقى جزء من الرسوم لو الطالب دفع جزئيًا قبل الإلغاء).
 *  reminded_at       : آخر تذكير بقرب انتهاء مهلة السداد (مرة واحدة).
 *  sla_alerted_at    : آخر تنبيه للمراجِع بتأخّر الطلب عن مهلة الإنجاز (مرة واحدة).
 *  verifications     : عدد مرات التحقق العام من المستند + last_verified_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('admin_requests')) {
            return;
        }
        Schema::table('admin_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('admin_requests', 'refund_amount')) {
                $table->decimal('refund_amount', 10, 2)->default(0);
            }
            if (!Schema::hasColumn('admin_requests', 'reminded_at')) {
                $table->dateTime('reminded_at')->nullable();
            }
            if (!Schema::hasColumn('admin_requests', 'sla_alerted_at')) {
                $table->dateTime('sla_alerted_at')->nullable();
            }
            if (!Schema::hasColumn('admin_requests', 'verifications')) {
                $table->unsignedInteger('verifications')->default(0);
            }
            if (!Schema::hasColumn('admin_requests', 'last_verified_at')) {
                $table->dateTime('last_verified_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('admin_requests')) {
            foreach (['refund_amount', 'reminded_at', 'sla_alerted_at', 'verifications', 'last_verified_at'] as $c) {
                if (Schema::hasColumn('admin_requests', $c)) {
                    Schema::table('admin_requests', fn (Blueprint $t) => $t->dropColumn($c));
                }
            }
        }
    }
};
