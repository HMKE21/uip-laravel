<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UIPull (بند 7): تخصيص UIPull لمستخدم واحد (صف واحد لكل مستخدم عنده تخصيص).
 * الأولوية: تخصيص المستخدم > حد الدور > الحد العام. أي عمود NULL = "ارجع للقيمة الأعلى".
 *   daily_limit  0 = بلا حد · NULL = وراثة
 *   blocked      true = المستخدم ممنوع من UIPull بالكامل (reason بتظهر له)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('uipull_user_limits')) {
            return;
        }
        Schema::create('uipull_user_limits', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->unsignedSmallInteger('daily_limit')->nullable();
            $table->boolean('blocked')->default(false);
            $table->string('reason', 255)->nullable();   // بتظهر للمستخدم لما يتمنع
            $table->text('note')->nullable();            // ملاحظة داخلية للأدمن
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();

            $table->index('blocked');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('uipull_user_limits');
    }
};
