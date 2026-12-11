<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تعليقات / feedback المشرف على المشروع — الدفعة 2.
 *
 * thread منفصل عن project_discussion_messages (دي نقاش الفريق الداخلي): ده قناة
 * رسمية بين المشرف والفريق، وكل تعليق ليه نوع وظهور:
 *   kind:       comment | feedback | change_request
 *   visibility: team        = المشرف + الفريق يشوفوه
 *               supervisors = ملاحظة خاصة بالمشرفين (النطاق) ومتظهرش للطلاب
 * parent_id بيدّي ردود على مستوى واحد (رد على تعليق، مش شجرة عميقة).
 * resolved_at/resolved_by: تعليق "اتعالج" — بيقفله المشرف أو الفريق.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('project_supervisor_comments')) {
            return;
        }

        Schema::create('project_supervisor_comments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('author_role', 30)->nullable();
            $table->string('kind', 20)->default('comment');
            $table->string('visibility', 20)->default('team');
            $table->text('body');
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamps();

            $table->index(['project_id', 'created_at'], 'idx_psc_project_created');
            $table->index(['project_id', 'visibility'], 'idx_psc_project_visibility');
            $table->index('parent_id', 'idx_psc_parent');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_supervisor_comments');
    }
};
