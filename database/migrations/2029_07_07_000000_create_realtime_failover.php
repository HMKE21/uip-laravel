<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * خطة Pusher الاحتياطي — بند 6: حالة محرك القرار على قاعدة المنصة الأم.
 *
 * مش Laravel Cache لأنه معزول لكل tenant، وإحنا محتاجين مزوّد نشط واحد للمنصة كلها.
 *  - realtime_failover_state  : صف واحد (id = 1): المزوّد النشط، آخر تبديل، والتحكم اليدوي (force).
 *  - realtime_failover_events : سجل التبديل (مين ومتى وليه) — بيتعرض في لوحة الأدمن (بند 10).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('realtime_failover_state')) {
            Schema::create('realtime_failover_state', function (Blueprint $t) {
                $t->unsignedTinyInteger('id')->primary();          // دايماً 1
                $t->string('active', 16)->nullable();              // reverb | pusher | null (= استخدم الـ primary)
                $t->unsignedBigInteger('changed_at')->default(0);  // unix time لآخر تبديل
                $t->string('forced', 16)->nullable();               // تحكم يدوي (force): reverb | pusher
                $t->unsignedBigInteger('forced_by')->nullable();
                $t->unsignedBigInteger('forced_at')->nullable();
                $t->string('last_reason', 80)->nullable();         // آخر قرار (حتى لو مفيش تبديل)
                $t->unsignedBigInteger('evaluated_at')->default(0);
            });
        }

        if (!Schema::hasTable('realtime_failover_events')) {
            Schema::create('realtime_failover_events', function (Blueprint $t) {
                $t->id();
                $t->string('from_provider', 16)->nullable();
                $t->string('to_provider', 16);
                $t->string('source', 16);                         // auto | manual
                $t->string('reason', 80);
                $t->unsignedBigInteger('actor_id')->nullable();    // الأدمن لو يدوي
                $t->text('snapshot')->nullable();                  // JSON: حالة المزوّدين وقت القرار (من غير أي secret)
                $t->unsignedBigInteger('created_at');              // unix time
                $t->index('created_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('realtime_failover_events');
        Schema::dropIfExists('realtime_failover_state');
    }
};
