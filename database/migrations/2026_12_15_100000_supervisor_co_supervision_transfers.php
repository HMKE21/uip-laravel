<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الدفعة 6 — إدارة الإشراف: مشرف مشارك + نقل الطلاب/المشاريع + حد أقصى للمشاريع.
 *
 * 1) supervisor_assignments:
 *      role      'primary' (الافتراضي) | 'co' — المشرف المشارك دايمًا إسناد بنطاق مشروع (project) بصلاحيات محددة.
 *      added_by  users.id اللي أضاف الإسناد ده (الجامعة أو المشرف الأساسي) — للتتبّع.
 *      note      ملاحظة اختيارية.
 *    الصفوف القديمة كلها بتبقى primary تلقائيًا، فمفيش حاجة بتتغيّر في سلوك الدفعات 1–5.
 *
 * 2) supervisors.max_projects: الحد الأقصى للمشاريع الشغالة اللي المشرف يكون أساسي فيها (NULL = من غير حد).
 *
 * 3) supervisor_transfers: سجل طلبات/عمليات النقل (مشروع / طالب / نطاق / كل شيء) من مشرف لمشرف.
 *    status: requested (طلب من مشرف بانتظار الجامعة) | completed | rejected | cancelled.
 *    result (JSON): اللي اتنقل فعلًا واللي اتخطّى وسببه.
 *    مفيش FK على المشرفين عمدًا، عشان السجل يفضل حتى لو اتمسح مشرف.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('supervisor_assignments')) {
            Schema::table('supervisor_assignments', function (Blueprint $table) {
                if (!Schema::hasColumn('supervisor_assignments', 'role')) {
                    $table->string('role', 10)->default('primary')->after('permissions');
                }
                if (!Schema::hasColumn('supervisor_assignments', 'added_by')) {
                    $table->unsignedBigInteger('added_by')->nullable()->after('role');
                }
                if (!Schema::hasColumn('supervisor_assignments', 'note')) {
                    $table->string('note', 255)->nullable()->after('added_by');
                }
            });

            Schema::table('supervisor_assignments', function (Blueprint $table) {
                $table->index(['project_id', 'role'], 'idx_supervisor_assignments_project_role');
            });
        }

        if (Schema::hasTable('supervisors') && !Schema::hasColumn('supervisors', 'max_projects')) {
            Schema::table('supervisors', function (Blueprint $table) {
                $table->unsignedSmallInteger('max_projects')->nullable()->after('permissions');
            });
        }

        if (!Schema::hasTable('supervisor_transfers')) {
            Schema::create('supervisor_transfers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('university_id');
                $table->string('kind', 10);                       // project | student | scope | all
                $table->string('status', 12)->default('requested'); // requested | completed | rejected | cancelled
                $table->unsignedBigInteger('project_id')->nullable();
                $table->unsignedBigInteger('student_user_id')->nullable();
                $table->unsignedBigInteger('assignment_id')->nullable();
                $table->unsignedBigInteger('from_supervisor_id');
                $table->unsignedBigInteger('to_supervisor_id');
                $table->text('reason')->nullable();
                $table->text('decision_note')->nullable();
                $table->unsignedBigInteger('requested_by');        // users.id
                $table->string('requested_role', 20);              // supervisor | university
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->json('result')->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('decided_at')->nullable();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

                $table->foreign('university_id')->references('id')->on('universities')->onDelete('cascade');
                $table->index(['university_id', 'status'], 'idx_sup_transfers_uni_status');
                $table->index(['from_supervisor_id'], 'idx_sup_transfers_from');
                $table->index(['to_supervisor_id'], 'idx_sup_transfers_to');
                $table->index(['project_id'], 'idx_sup_transfers_project');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supervisor_transfers');

        if (Schema::hasTable('supervisors') && Schema::hasColumn('supervisors', 'max_projects')) {
            Schema::table('supervisors', function (Blueprint $table) {
                $table->dropColumn('max_projects');
            });
        }

        if (Schema::hasTable('supervisor_assignments')) {
            Schema::table('supervisor_assignments', function (Blueprint $table) {
                $table->dropIndex('idx_supervisor_assignments_project_role');
            });
            Schema::table('supervisor_assignments', function (Blueprint $table) {
                foreach (['note', 'added_by', 'role'] as $col) {
                    if (Schema::hasColumn('supervisor_assignments', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
