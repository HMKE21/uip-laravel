<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * مستندات الطلبات الإدارية: هوية الكلية على المستند (ختم / توقيع / عميد الكلية — الشعار موجود أصلًا في faculties.logo_path)
 * + خيار «يحتاج ختم فعلي» لكل نوع مستند (admin_request_types.wet_stamp، null = الافتراضي بتاع النوع).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faculties', function (Blueprint $t) {
            if (!Schema::hasColumn('faculties', 'stamp_path')) {
                $t->string('stamp_path', 255)->nullable();
            }
            if (!Schema::hasColumn('faculties', 'signature_path')) {
                $t->string('signature_path', 255)->nullable();
            }
            if (!Schema::hasColumn('faculties', 'dean_signature_path')) {
                $t->string('dean_signature_path', 255)->nullable();
            }
            foreach (['dean_name_ar', 'dean_name_en', 'dean_title_ar', 'dean_title_en'] as $c) {
                if (!Schema::hasColumn('faculties', $c)) {
                    $t->string($c, 200)->nullable();
                }
            }
        });

        if (Schema::hasTable('admin_request_types') && !Schema::hasColumn('admin_request_types', 'wet_stamp')) {
            Schema::table('admin_request_types', function (Blueprint $t) {
                $t->boolean('wet_stamp')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('faculties', function (Blueprint $t) {
            $t->dropColumn(['stamp_path', 'signature_path', 'dean_signature_path', 'dean_name_ar', 'dean_name_en', 'dean_title_ar', 'dean_title_en']);
        });
        if (Schema::hasTable('admin_request_types') && Schema::hasColumn('admin_request_types', 'wet_stamp')) {
            Schema::table('admin_request_types', function (Blueprint $t) {
                $t->dropColumn('wet_stamp');
            });
        }
    }
};
