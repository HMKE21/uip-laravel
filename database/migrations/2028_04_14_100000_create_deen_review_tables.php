<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — F3: سجل مصادر المحتوى + سجل المراجعة (append-only) + صلاحية deen.review.
 *
 * - deen_content_sources    : صف لكل مصدر (نص المصحف، الفهرس، كل ترجمة، كل تفسير) وحالته: draft | in_review | approved | suspended.
 * - deen_content_revisions  : كل انتقال حالة/استيراد/تغيّر محتوى. بيتضاف بس، مفيش تعديل ولا مسح من الكود.
 * - deen.review             : صلاحية الاعتماد والرفض والإيقاف (المراجع الشرعي). الأدمن بياخدها تلقائيًا، وتتسحب/تتمنح من /admin/roles.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('deen_content_sources')) {
            Schema::create('deen_content_sources', function (Blueprint $t) {
                $t->id();
                $t->string('source_key', 80)->unique();
                $t->string('domain', 24)->default('quran')->index();
                $t->string('type', 24)->default('text');
                $t->string('name_ar', 190);
                $t->string('name_en', 190);
                $t->string('source_url', 500)->nullable();
                $t->string('license', 190)->nullable();
                $t->string('license_url', 500)->nullable();
                $t->text('attribution')->nullable();
                $t->text('notice')->nullable();
                $t->char('sha256', 64)->nullable();
                $t->unsignedInteger('items')->default(0);
                $t->timestamp('fetched_at')->nullable();
                $t->string('status', 16)->default('draft')->index();
                $t->text('review_note')->nullable();
                $t->unsignedBigInteger('submitted_by')->nullable();
                $t->timestamp('submitted_at')->nullable();
                $t->unsignedBigInteger('reviewed_by')->nullable();
                $t->timestamp('reviewed_at')->nullable();
                $t->unsignedBigInteger('approved_by')->nullable();
                $t->timestamp('approved_at')->nullable();
                $t->char('approved_sha256', 64)->nullable();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('deen_content_revisions')) {
            Schema::create('deen_content_revisions', function (Blueprint $t) {
                $t->id();
                $t->string('source_key', 80)->index();
                $t->string('action', 24)->index();          // register | import | content_changed | submit | approve | reject | suspend | reopen
                $t->string('from_status', 16)->nullable();
                $t->string('to_status', 16)->nullable();
                $t->unsignedBigInteger('actor_id')->nullable()->index();
                $t->text('note')->nullable();
                $t->char('sha256', 64)->nullable();
                $t->string('ip_address', 45)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['source_key', 'id'], 'idx_deen_rev_source_id');
            });
        }

        // صلاحية المراجعة الشرعية (INSERT IGNORE فقط، نفس سياسة migration الصلاحيات الأولى).
        DB::table('permissions')->insertOrIgnore([
            ['slug' => 'deen.review', 'module' => 'deen', 'description' => 'Sharia review of Islamic section content (approve, reject, suspend)'],
        ]);
        $permId = DB::table('permissions')->where('slug', 'deen.review')->value('id');
        if ($permId) {
            foreach (DB::table('roles')->where('slug', 'admin')->pluck('id') as $roleId) {
                DB::table('role_permission')->insertOrIgnore(['role_id' => (int) $roleId, 'permission_id' => (int) $permId]);
            }
        }
    }

    public function down(): void
    {
        // عمدًا فاضية: سجل المراجعة مبيتمسحش بـ rollback.
    }
};
