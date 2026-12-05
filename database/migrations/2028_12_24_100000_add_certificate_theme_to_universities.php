<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * لون شهادة التخرج (ثيم): الجامعة بتختاره من إعدادات الجامعة > الشهادة.
 * بنخزّن مفتاح الثيم (emerald / navy / burgundy / plum / graphite) مش كود لون حر.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('universities', 'certificate_theme')) {
            Schema::table('universities', function (Blueprint $table) {
                $table->string('certificate_theme', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('universities', 'certificate_theme')) {
            Schema::table('universities', function (Blueprint $table) {
                $table->dropColumn('certificate_theme');
            });
        }
    }
};
