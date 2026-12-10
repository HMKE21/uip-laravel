<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** الصلاحيتين دول للريلز ورفع الفيديو. باقي المنشورات والرسائل مقفولة بالمسار (MemberAccess). */
return new class extends Migration {
    public function up(): void
    {
        $role = DB::table('roles')->where('slug', 'member')->value('id');
        foreach (DB::table('permissions')->whereIn('slug', ['posts.use', 'messaging.use'])->pluck('id') as $perm) {
            if ($role) DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $perm]);
        }
    }

    public function down(): void
    {
        $role = DB::table('roles')->where('slug', 'member')->value('id');
        $perms = DB::table('permissions')->whereIn('slug', ['posts.use', 'messaging.use'])->pluck('id');
        DB::table('role_permissions')->where('role_id', $role)->whereIn('permission_id', $perms)->delete();
    }
};
