<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('reel_comment_blocks', function (Blueprint $t) {
            $t->unsignedBigInteger('owner_id'); $t->unsignedBigInteger('user_id');
            $t->primary(['owner_id','user_id']);
        });
    }
    public function down(): void { Schema::dropIfExists('reel_comment_blocks'); }
};
