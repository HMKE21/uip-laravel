<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تصميم الكارت:
 *  card_design : classic (التصميم القديم) | holo (التصميم الهولوجرام الأزرق). null = يورث من إعداد الجامعة، وإلا classic.
 *  design_opts : JSON لنصوص التصميم الهولوجرام {short_name, tagline_en, tagline_ar, slogan, website, email}
 *                short_name = الحروف اللامعة (مثلًا NUB) وبتتكرر على الكارت وفي الباركود؛ لو اتغيرت بتتغير على كل الكروت.
 * الأعمدة nullable فمفيش كارت قديم بيتأثر.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('id_card_settings')) {
            return;
        }
        Schema::table('id_card_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('id_card_settings', 'card_design')) {
                $table->string('card_design', 16)->nullable();
            }
            if (!Schema::hasColumn('id_card_settings', 'design_opts')) {
                $table->json('design_opts')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('id_card_settings')) {
            return;
        }
        Schema::table('id_card_settings', function (Blueprint $table) {
            foreach (['card_design', 'design_opts'] as $col) {
                if (Schema::hasColumn('id_card_settings', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
