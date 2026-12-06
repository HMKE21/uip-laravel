<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * سياسات خدمات الموظفين (المرحلة C — البند 6): الجامعة/الكلية تقيّد أو تعطّل خدمة (شات، اجتماعات، منشورات، درايف، بريد، نماذج، مساعد ذكي)
 * على مستوى: الجامعة كلها (كل موظفيها) / كلية / وظيفة / موظف بعينه.
 * بنخزّن القيود بس (blocked | read_only)؛ غياب الصف = مسموح. القيد الأشد من كل المستويات هو اللي بيسري.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('staff_service_policies')) {
            return;
        }
        Schema::create('staff_service_policies', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('university_id')->nullable();   // null = سياسة منصة (أدمن) على موظفين من غير جامعة
            $t->enum('subject_type', ['university', 'faculty', 'job', 'account']);
            $t->unsignedBigInteger('subject_id');                  // university id | faculty id | job template id | staff_accounts.id
            $t->string('service', 40);
            $t->enum('mode', ['blocked', 'read_only']);
            $t->string('reason', 255)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->dateTime('created_at')->useCurrent();
            $t->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
            // قالب وظيفة مشترك ممكن يتقيّد بشكل مختلف في كل جامعة.
            $t->unique(['university_id', 'subject_type', 'subject_id', 'service'], 'uq_ssp_subject_service');
            $t->index(['subject_type', 'subject_id'], 'idx_ssp_subject');
            $t->index('university_id', 'idx_ssp_university');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_service_policies');
    }
};
