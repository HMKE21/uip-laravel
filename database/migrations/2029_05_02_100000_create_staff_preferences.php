<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** تفضيلات الموظف الشخصية (إخفاء عناصر من القائمة زي الدين/جهازي، وإعدادات الإشعارات). بتخص صاحبها بس. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('staff_preferences')) {
            return;
        }
        Schema::create('staff_preferences', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id')->primary();
            $t->json('data')->nullable();
            $t->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_preferences');
    }
};
