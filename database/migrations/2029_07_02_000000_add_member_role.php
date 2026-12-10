<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** عضو عام: مالوش علاقة بالتعليم. بيتضاف من غير أي صلاحيات (كل حاجة بتتفتح بعدين بالطلب). */
return new class extends Migration {
    public function up(): void
    {
        if (!DB::table('roles')->where('slug', 'member')->exists()) {
            DB::table('roles')->insert([
                'slug' => 'member', 'name_ar' => 'عضو عام', 'name_en' => 'Member',
                'description' => 'General user outside education; services are granted on request',
                'portal_prefix' => 'member', 'is_system' => 1,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('roles')->where('slug', 'member')->delete();
    }
};
