<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ختم الشهادة (منتصف الورقة بين التوقيعين): صورة بترفعها الجامعة من إعدادات "توقيع وختم الشهادة".
 * المسار نسبي جوه public/ (نفس اتفاقية stamp_path).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('universities', 'seal_path')) {
            Schema::table('universities', function (Blueprint $table) {
                $table->string('seal_path', 255)->nullable()->after('stamp_path');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('universities', 'seal_path')) {
            Schema::table('universities', function (Blueprint $table) {
                $table->dropColumn('seal_path');
            });
        }
    }
};
