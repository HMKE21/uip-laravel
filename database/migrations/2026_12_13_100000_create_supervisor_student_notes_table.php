<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ملاحظات المشرف الخاصة على الطالب — الدفعة 3.
 *
 * ملاحظات داخلية بين المشرفين اللي نطاقهم بيغطي الطالب: عمرها ما بتظهر للطالب ولا للفريق
 * ومفيش إشعار ليها. كل ملاحظة ليها كاتب (author_user_id) وهو الوحيد اللي يعدّل/يمسح.
 * pinned: تثبيت ملاحظة مهمة في أول القايمة.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('supervisor_student_notes')) {
            return;
        }

        Schema::create('supervisor_student_notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('student_user_id');
            $table->unsignedBigInteger('author_user_id');
            $table->text('body');
            $table->boolean('pinned')->default(false);
            $table->timestamps();

            $table->index(['student_user_id', 'pinned', 'created_at'], 'idx_ssn_student');
            $table->index('author_user_id', 'idx_ssn_author');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supervisor_student_notes');
    }
};
