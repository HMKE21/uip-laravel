<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Host control: "Disable meeting link".
 *
 * `link_disabled` turns the join link / meeting code off for everyone except the host and co-hosts (same bypass as "Lock meeting").
 * `link_disabled_until` is optional: when set, the link comes back on by itself once that time passes (no scheduler needed, the
 * check is done on every join attempt); when null, the link stays off until the host switches it back on.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('meetings', 'link_disabled')) {
            Schema::table('meetings', function (Blueprint $t) {
                $t->boolean('link_disabled')->default(false);
            });
        }
        if (!Schema::hasColumn('meetings', 'link_disabled_until')) {
            Schema::table('meetings', function (Blueprint $t) {
                $t->timestamp('link_disabled_until')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['link_disabled_until', 'link_disabled'] as $col) {
            if (Schema::hasColumn('meetings', $col)) {
                Schema::table('meetings', function (Blueprint $t) use ($col) {
                    $t->dropColumn($col);
                });
            }
        }
    }
};
