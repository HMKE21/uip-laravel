<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قسم الدين — بند 4: إدارة المحتوى.
 *
 * - deen_content_versions : لقطة لكل نسخة من محتوى مصدر (بصمة + بيانات الترخيص + بصمة كل ملف + مكان أرشيف الملفات الصغيرة).
 *                           بتتاخد قبل إعادة الاستيراد وبعده، وعند الطلب. ده اللي بتتقارن عليه النسخ.
 * - deen_admin_tasks      : مهام إعادة الاستيراد اللي بتتشغّل من صفحة الأدمن (الحالة والمخرجات) — مفيهاش أي بيانات مستخدمين.
 *
 * الصلاحيات: مفيش صلاحية جديدة (deen.manage للتنفيذ، والقراءة manage أو review).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('deen_content_versions')) {
            Schema::create('deen_content_versions', function (Blueprint $t) {
                $t->id();
                $t->string('source_key', 80)->index();
                $t->char('sha256', 64);
                $t->unsignedInteger('items')->default(0);
                $t->timestamp('fetched_at')->nullable();
                $t->longText('meta')->nullable();            // JSON: الاسم، الترخيص، الإسناد، رابط المصدر، الحالة وقت اللقطة
                $t->longText('files')->nullable();           // JSON: [{path, bytes, sha256, archived}]
                $t->unsignedInteger('files_count')->default(0);
                $t->unsignedBigInteger('files_bytes')->default(0);
                $t->string('archive_path', 255)->nullable(); // مسار نسبي جوّه مجلد الأرشيف (ملفات مضغوطة)، أو null
                $t->unsignedBigInteger('archive_bytes')->default(0);
                $t->string('origin', 16)->default('snapshot'); // snapshot | before_reimport | after_reimport | rescan
                $t->unsignedBigInteger('actor_id')->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->unique(['source_key', 'sha256'], 'uq_deen_ver_source_sha');
                $t->index(['source_key', 'id'], 'idx_deen_ver_source_id');
            });
        }

        if (!Schema::hasTable('deen_admin_tasks')) {
            Schema::create('deen_admin_tasks', function (Blueprint $t) {
                $t->id();
                $t->string('kind', 24)->default('reimport');
                $t->string('source_key', 80)->index();
                $t->string('domain', 24)->nullable();
                $t->string('command', 255);                  // الأمر اللي اتنفّذ فعلًا (من القائمة المسموحة بس)
                $t->string('status', 16)->default('queued')->index(); // queued | running | done | failed
                $t->char('before_sha', 64)->nullable();
                $t->char('after_sha', 64)->nullable();
                $t->boolean('changed')->nullable();
                $t->string('status_after', 16)->nullable();  // حالة المراجعة بعد الاستيراد (لو المحتوى اتغيّر بيرجع draft)
                $t->text('output')->nullable();
                $t->string('error', 500)->nullable();
                $t->unsignedBigInteger('actor_id')->nullable()->index();
                $t->string('ip_address', 45)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->timestamp('started_at')->nullable();
                $t->timestamp('finished_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        // عمدًا فاضية: سجل النسخ والمهام مبيتمسحش بـ rollback.
    }
};
