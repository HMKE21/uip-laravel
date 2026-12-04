<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قواعد الكارت:
 *  levels                : اسم كل سنة دراسية على الكارت (مثلًا 1 = Freshman / الفرقة الأولى) ولونها، JSON {"1":{"en":"..","ar":"..","color":"#.."}, ...}
 *                          null = يورث من إعداد الجامعة، ولو الجامعة كمان null يبقى الأسماء الافتراضية (Freshman/Sophomore/Junior/Senior…).
 *  require_academic_year : لو true (الافتراضي) الكارت ما يتطبعش لطالب فرقته غير محددة، عشان الكارت ما يطلعش من غير مستوى.
 * migration منفصل عن الأول عشان يشتغل حتى لو الأول اتنفذ قبل كده.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('id_card_settings')) {
            return;
        }
        Schema::table('id_card_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('id_card_settings', 'levels')) {
                $table->json('levels')->nullable();
            }
            if (!Schema::hasColumn('id_card_settings', 'require_academic_year')) {
                $table->boolean('require_academic_year')->default(true);
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('id_card_settings')) {
            return;
        }
        Schema::table('id_card_settings', function (Blueprint $table) {
            foreach (['levels', 'require_academic_year'] as $col) {
                if (Schema::hasColumn('id_card_settings', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
