<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * قسم الدين: deen.use لكل الأدوار (قراءة المحتوى واستخدام الميزات)، و deen.manage للأدمن بس (لوحة المحتوى والمراجعة - F3).
 * نفس نمط seed_posts_permission: INSERT IGNORE فقط، مبيمسحش ولا بيعدّل أي صلاحية موجودة، والأدمن يقدر يسحبها من /admin/roles.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            ['slug' => 'deen.use', 'module' => 'deen', 'description' => 'Use the Islamic section (Quran reader, adhkar, prayer times...)'],
            ['slug' => 'deen.manage', 'module' => 'deen', 'description' => 'Manage Islamic section content (import, sharia review, publish)'],
        ]);

        $permIds = DB::table('permissions')->whereIn('slug', ['deen.use', 'deen.manage'])->pluck('id', 'slug');
        $roles = DB::table('roles')->pluck('id', 'slug');

        foreach ($roles as $slug => $roleId) {
            DB::table('role_permission')->insertOrIgnore(['role_id' => (int) $roleId, 'permission_id' => (int) $permIds['deen.use']]);
            if ($slug === 'admin') {
                DB::table('role_permission')->insertOrIgnore(['role_id' => (int) $roleId, 'permission_id' => (int) $permIds['deen.manage']]);
            }
        }
    }

    public function down(): void
    {
        // عمدًا فاضية (نفس سياسة migrations الصلاحيات التانية).
    }
};
