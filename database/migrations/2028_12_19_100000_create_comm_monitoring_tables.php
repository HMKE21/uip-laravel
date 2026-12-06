<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * UIPE Communication Gateway — البند 5 (المراقبة والحماية).
 *
 *  comm_messages        : أعمدة جديدة → التكلفة (cost_micro/cost_currency)، الدولة، hash الـ IP، حالة تقرير التسليم (dlr_*)، وقت التحقق من الكود.
 *  comm_rates           : أسعار الشريحة لكل مزوّد/دولة (لعدّاد التكلفة).
 *  comm_bad_numbers     : أرقام غلط/محظورة (بالـ hash) — الإرسال ليها بيتحجب.
 *  comm_security_events : سجل أحداث الحماية (audit): دايرة مفتوحة، IP مشبوه، رقم غلط، webhook مرفوض…
 *  comm_circuits        : قواطع الدايرة (إيقاف مؤقت لإرسال أكواد الـ SMS على مستوى المنصة أو جامعة) ضد SMS pumping.
 *  comm_usage_daily     : تجميع يومي دائم (بيفضل بعد حذف الرسائل القديمة بالـ retention).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('comm_messages')) {
            Schema::table('comm_messages', function (Blueprint $table) {
                if (!Schema::hasColumn('comm_messages', 'cost_micro')) {
                    $table->unsignedBigInteger('cost_micro')->default(0);          // تكلفة الرسالة بوحدة 1e-6 من العملة
                }
                if (!Schema::hasColumn('comm_messages', 'cost_currency')) {
                    $table->char('cost_currency', 3)->nullable();
                }
                if (!Schema::hasColumn('comm_messages', 'country')) {
                    $table->string('country', 6)->nullable();                      // كود الدولة (مثلًا 20)
                }
                if (!Schema::hasColumn('comm_messages', 'ip_hash')) {
                    $table->char('ip_hash', 64)->nullable();                       // hash لـ IP اللي طلب الإرسال (HTTP بس)
                }
                if (!Schema::hasColumn('comm_messages', 'dlr_status')) {
                    $table->string('dlr_status', 24)->nullable();                  // delivered | failed (من تقرير المزوّد)
                }
                if (!Schema::hasColumn('comm_messages', 'dlr_code')) {
                    $table->string('dlr_code', 48)->nullable();
                }
                if (!Schema::hasColumn('comm_messages', 'dlr_at')) {
                    $table->timestamp('dlr_at')->nullable();
                }
                if (!Schema::hasColumn('comm_messages', 'verified_at')) {
                    $table->timestamp('verified_at')->nullable();                  // المستخدم دخل الكود فعلًا (مقياس التحويل)
                }
            });
            if (!Schema::hasIndex('comm_messages', 'idx_comm_msg_ip')) {
                Schema::table('comm_messages', fn (Blueprint $table) => $table->index(['ip_hash', 'created_at'], 'idx_comm_msg_ip'));
            }
        }

        if (!Schema::hasTable('comm_rates')) {
            Schema::create('comm_rates', function (Blueprint $table) {
                $table->id();
                $table->string('driver', 24)->default('*');                       // * = أي مزوّد
                $table->string('country', 6)->default('*');                       // * = أي دولة
                $table->unsignedBigInteger('segment_cost_micro')->default(0);
                $table->char('currency', 3)->default('USD');
                $table->unsignedBigInteger('updated_by_user_id')->nullable();
                $table->timestamps();
                $table->unique(['driver', 'country'], 'uq_comm_rate_scope');
            });
        }

        if (!Schema::hasTable('comm_bad_numbers')) {
            Schema::create('comm_bad_numbers', function (Blueprint $table) {
                $table->id();
                $table->char('to_hash', 64)->unique();
                $table->string('to_masked', 64);
                $table->string('country', 6)->nullable();
                $table->string('reason', 24);                                      // invalid | user_blocked | unreachable | manual
                $table->unsignedSmallInteger('fail_count')->default(1);
                $table->string('last_error_code', 48)->nullable();
                $table->boolean('manual')->default(false);
                $table->timestamp('blocked_until')->nullable();
                $table->timestamp('first_seen_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->unsignedBigInteger('university_id')->nullable();
                $table->timestamps();
                $table->index('blocked_until');
            });
        }

        if (!Schema::hasTable('comm_security_events')) {
            Schema::create('comm_security_events', function (Blueprint $table) {
                $table->id();
                $table->string('kind', 32);
                $table->string('severity', 10)->default('info');                   // info | warning | high
                $table->unsignedBigInteger('university_id')->nullable()->index();
                $table->string('summary', 240);
                $table->json('detail')->nullable();
                $table->unsignedBigInteger('by_user_id')->nullable();
                $table->timestamp('created_at')->nullable()->index();
                $table->index(['kind', 'created_at'], 'idx_comm_evt_kind');
            });
        }

        if (!Schema::hasTable('comm_circuits')) {
            Schema::create('comm_circuits', function (Blueprint $table) {
                $table->id();
                $table->string('scope_key', 24)->unique();                         // g | u:{id}
                $table->string('reason', 32);
                $table->timestamp('opened_at')->nullable();
                $table->timestamp('until')->nullable()->index();
                $table->unsignedBigInteger('opened_by_user_id')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('comm_usage_daily')) {
            Schema::create('comm_usage_daily', function (Blueprint $table) {
                $table->id();
                $table->date('day');
                $table->unsignedBigInteger('university_id')->default(0);          // 0 = غير مرتبط بجامعة
                $table->string('channel', 12);
                $table->string('driver', 24)->default('');
                $table->string('country', 6)->default('');
                $table->string('status', 16);
                $table->char('currency', 3)->default('');
                $table->unsignedInteger('messages')->default(0);
                $table->unsignedBigInteger('segments')->default(0);
                $table->unsignedBigInteger('cost_micro')->default(0);
                $table->timestamps();
                $table->unique(['day', 'university_id', 'channel', 'driver', 'country', 'status', 'currency'], 'uq_comm_usage_day');
                $table->index('day');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('comm_usage_daily');
        Schema::dropIfExists('comm_circuits');
        Schema::dropIfExists('comm_security_events');
        Schema::dropIfExists('comm_bad_numbers');
        Schema::dropIfExists('comm_rates');
        if (Schema::hasTable('comm_messages')) {
            if (Schema::hasIndex('comm_messages', 'idx_comm_msg_ip')) {
                Schema::table('comm_messages', fn (Blueprint $t) => $t->dropIndex('idx_comm_msg_ip'));
            }
            Schema::table('comm_messages', function (Blueprint $table) {
                foreach (['cost_micro', 'cost_currency', 'country', 'ip_hash', 'dlr_status', 'dlr_code', 'dlr_at', 'verified_at'] as $c) {
                    if (Schema::hasColumn('comm_messages', $c)) {
                        $table->dropColumn($c);
                    }
                }
            });
        }
    }
};
