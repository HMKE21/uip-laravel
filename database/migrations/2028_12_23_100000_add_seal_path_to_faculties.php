<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ختم الشهادة (المنتصف) الخاص بالكلية — لو فاضي بيتاخد ختم الجامعة. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('faculties', 'seal_path')) {
            Schema::table('faculties', function (Blueprint $t) {
                $t->string('seal_path', 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('faculties', 'seal_path')) {
            Schema::table('faculties', function (Blueprint $t) {
                $t->dropColumn('seal_path');
            });
        }
    }
};
