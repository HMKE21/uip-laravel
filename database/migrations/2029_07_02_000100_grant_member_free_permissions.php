<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $role = DB::table('roles')->where('slug', 'member')->value('id');
        $perm = DB::table('permissions')->where('slug', 'deen.use')->value('id');
        if ($role && $perm) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $role, 'permission_id' => $perm]);
        }
    }

    public function down(): void
    {
        $role = DB::table('roles')->where('slug', 'member')->value('id');
        DB::table('role_permissions')->where('role_id', $role)->delete();
    }
};
