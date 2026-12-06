<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * سايكل المشروع — التعاون داخل الفريق:
 *  - project_team_members.duties       : مسؤوليات العضو (نص حر يكتبه المالك/المشرف).
 *  - project_team_members.permissions  : JSON تجاوزات صلاحيات للعضو (edit/upload/delete_files/manage_team/manage_tasks/view_restricted).
 *  - project_files.access_level        : everyone | team | staff — مين يشوف/ينزّل الملف.
 *  - project_files.password_hash       : باسورد اختياري لتحميل الملف (bcrypt) + password_hint.
 *  - project_files.is_private          : الملف متخزّن خارج public/ ومبيتخدمش إلا من endpoint التحقق.
 *  - project_tasks                     : قايمة مهام المشروع (مسؤول، أولوية، موعد، حالة).
 *  - project_task_comments             : تعليقات على المهمة.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_team_members', function (Blueprint $table) {
            if (!Schema::hasColumn('project_team_members', 'duties')) {
                $table->text('duties')->nullable();
            }
            if (!Schema::hasColumn('project_team_members', 'permissions')) {
                $table->json('permissions')->nullable();
            }
        });

        Schema::table('project_files', function (Blueprint $table) {
            if (!Schema::hasColumn('project_files', 'access_level')) {
                $table->string('access_level', 20)->default('everyone');
            }
            if (!Schema::hasColumn('project_files', 'password_hash')) {
                $table->string('password_hash', 255)->nullable();
            }
            if (!Schema::hasColumn('project_files', 'password_hint')) {
                $table->string('password_hint', 190)->nullable();
            }
            if (!Schema::hasColumn('project_files', 'is_private')) {
                $table->boolean('is_private')->default(0);
            }
        });

        if (!Schema::hasTable('project_tasks')) {
            Schema::create('project_tasks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('project_id');
                $table->string('title', 255);
                $table->text('description')->nullable();
                $table->string('status', 20)->default('todo');      // todo | in_progress | review | done
                $table->string('priority', 10)->default('medium');  // low | medium | high
                $table->unsignedBigInteger('assignee_member_id')->nullable(); // project_team_members.id (يشمل الأعضاء اليدويين)
                $table->unsignedBigInteger('assignee_user_id')->nullable();   // لو العضو له حساب
                $table->date('due_date')->nullable();
                $table->unsignedBigInteger('created_by');
                $table->dateTime('completed_at')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
                $table->foreign('project_id')->references('id')->on('projects')->onDelete('cascade');
                $table->foreign('created_by')->references('id')->on('users')->onDelete('cascade');
                $table->index(['project_id', 'status'], 'idx_project_tasks_status');
                $table->index(['assignee_user_id'], 'idx_project_tasks_assignee');
            });
        }

        if (!Schema::hasTable('project_task_comments')) {
            Schema::create('project_task_comments', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('task_id');
                $table->unsignedBigInteger('user_id');
                $table->text('body');
                $table->dateTime('created_at')->useCurrent();
                $table->foreign('task_id')->references('id')->on('project_tasks')->onDelete('cascade');
                $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
                $table->index(['task_id'], 'idx_project_task_comments_task');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('project_task_comments');
        Schema::dropIfExists('project_tasks');
        Schema::table('project_files', function (Blueprint $table) {
            foreach (['access_level', 'password_hash', 'password_hint', 'is_private'] as $c) {
                if (Schema::hasColumn('project_files', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
        Schema::table('project_team_members', function (Blueprint $table) {
            foreach (['duties', 'permissions'] as $c) {
                if (Schema::hasColumn('project_team_members', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
