<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Summer registration — price + instructor + schedule.
 *  - summer_terms.fee_per_credit : default price per credit hour for the whole term (optional).
 *  - summer_terms.fee_due_on     : when the summer fees fall due (optional).
 *  - summer_offerings.fee_amount : fixed price for one course (overrides fee_per_credit).
 *  - summer_offerings.instructor_id : academic_staff.id teaching the course this summer.
 *  - summer_offerings.schedule   : free text (days / time / room).
 *  - summer_offerings.fee_item_id: the fee_items row issued to approved students (created lazily).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('summer_terms', function (Blueprint $table) {
            if (!Schema::hasColumn('summer_terms', 'fee_per_credit')) {
                $table->decimal('fee_per_credit', 10, 2)->nullable()->after('only_failed');
            }
            if (!Schema::hasColumn('summer_terms', 'fee_due_on')) {
                $table->date('fee_due_on')->nullable()->after('fee_per_credit');
            }
        });
        Schema::table('summer_offerings', function (Blueprint $table) {
            if (!Schema::hasColumn('summer_offerings', 'fee_amount')) {
                $table->decimal('fee_amount', 10, 2)->nullable()->after('capacity');
            }
            if (!Schema::hasColumn('summer_offerings', 'instructor_id')) {
                $table->unsignedBigInteger('instructor_id')->nullable()->index()->after('fee_amount');
            }
            if (!Schema::hasColumn('summer_offerings', 'schedule')) {
                $table->string('schedule', 160)->nullable()->after('instructor_id');
            }
            if (!Schema::hasColumn('summer_offerings', 'fee_item_id')) {
                $table->unsignedBigInteger('fee_item_id')->nullable()->after('schedule');
            }
        });
    }

    public function down(): void
    {
        Schema::table('summer_offerings', function (Blueprint $table) {
            foreach (['fee_item_id', 'schedule', 'instructor_id', 'fee_amount'] as $c) {
                if (Schema::hasColumn('summer_offerings', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
        Schema::table('summer_terms', function (Blueprint $table) {
            foreach (['fee_due_on', 'fee_per_credit'] as $c) {
                if (Schema::hasColumn('summer_terms', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
};
