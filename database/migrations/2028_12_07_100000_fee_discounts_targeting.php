<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الخصومات: استهداف بنود معينة + سبب/ملاحظة.
 *
 *  fee_discounts.item_ids : JSON بأرقام بنود الرسوم اللي الخصم بيتطبّق عليها بس (null = كل البنود، أو حسب «نوع البند» applies_kind).
 *                           ده المكان اللي بيحل «أخرى»: بدل نوع عام، تختار البند/البنود بالاسم.
 *  fee_discounts.note     : سبب الخصم / تفاصيله (منحة، إخوة، حالة خاصة، «أخرى» مكتوبة بالنص) — بتظهر في كارت الخصم وفي سطر الخصم عند الطالب.
 * أعمدة nullable، فالخصومات القديمة بتفضل شغالة زي ما هي.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_discounts', function (Blueprint $table) {
            if (!Schema::hasColumn('fee_discounts', 'item_ids')) {
                $table->json('item_ids')->nullable();
            }
            if (!Schema::hasColumn('fee_discounts', 'note')) {
                $table->string('note', 500)->nullable();
            }
        });
    }

    public function down(): void
    {
        foreach (['note', 'item_ids'] as $c) {
            if (Schema::hasColumn('fee_discounts', $c)) {
                Schema::table('fee_discounts', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
    }
};
