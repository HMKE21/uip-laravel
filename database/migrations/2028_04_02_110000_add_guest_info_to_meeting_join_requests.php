<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extra details a guest had to give before entering a meeting (the host picks which ones in the meeting settings:
 * mobile / email / national ID). Stored as JSON: { phone, email, national_id, birth_date, gender, governorate, governorate_ar }.
 * Birth date, gender and governorate are read from the national ID itself, never typed by the guest.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('meeting_join_requests', 'guest_info')) {
            Schema::table('meeting_join_requests', function (Blueprint $t) {
                $t->json('guest_info')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('meeting_join_requests', 'guest_info')) {
            Schema::table('meeting_join_requests', function (Blueprint $t) {
                $t->dropColumn('guest_info');
            });
        }
    }
};
