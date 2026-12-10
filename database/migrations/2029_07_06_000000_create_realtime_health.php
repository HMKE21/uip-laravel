<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * خطة Pusher الاحتياطي — بند 5: جداول مراقب الصحة (على قاعدة المنصة الأم).
 *  - realtime_health_buckets : عدّادات كل دقيقة (publish / probe) لكل مزوّد.
 *  - realtime_health_states  : الحالة الحالية (فشل متتالي، سليم من إمتى، آخر خطأ).
 *  - realtime_client_reports : تقارير المتصفحات (صوت واحد لكل مستخدم في الدقيقة).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('realtime_health_buckets')) {
            Schema::create('realtime_health_buckets', function (Blueprint $t) {
                $t->id();
                $t->string('provider', 16);
                $t->string('source', 16);              // publish | probe
                $t->unsignedBigInteger('bucket');      // unix time / 60
                $t->unsignedInteger('ok')->default(0);
                $t->unsignedInteger('fail')->default(0);
                $t->unsignedBigInteger('latency_sum')->default(0);
                $t->unsignedInteger('latency_count')->default(0);
                $t->unsignedInteger('latency_max')->default(0);
                $t->unique(['provider', 'source', 'bucket'], 'rt_buckets_unique');
                $t->index('bucket');
            });
        }

        if (!Schema::hasTable('realtime_health_states')) {
            Schema::create('realtime_health_states', function (Blueprint $t) {
                $t->id();
                $t->string('provider', 16);
                $t->string('source', 16);
                $t->unsignedInteger('consecutive_failures')->default(0);
                $t->unsignedBigInteger('healthy_since')->nullable(); // unix time
                $t->unsignedBigInteger('last_ok_at')->nullable();
                $t->unsignedBigInteger('last_fail_at')->nullable();
                $t->unsignedInteger('last_latency_ms')->nullable();
                $t->string('last_error', 300)->nullable();
                $t->text('meta')->nullable();          // JSON: connections, channels, queue, load
                $t->unique(['provider', 'source'], 'rt_states_unique');
            });
        }

        if (!Schema::hasTable('realtime_client_reports')) {
            Schema::create('realtime_client_reports', function (Blueprint $t) {
                $t->id();
                $t->string('provider', 16);
                $t->char('reporter', 64);              // hash(tenant + user) — مفيش بيانات شخصية
                $t->unsignedBigInteger('bucket');
                $t->boolean('ok');
                $t->unsignedInteger('handshake_ms')->nullable();
                $t->string('reason', 16)->nullable();  // timeout | auth | network | other
                $t->unique(['provider', 'reporter', 'bucket'], 'rt_reports_unique');
                $t->index('bucket');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('realtime_client_reports');
        Schema::dropIfExists('realtime_health_states');
        Schema::dropIfExists('realtime_health_buckets');
    }
};
