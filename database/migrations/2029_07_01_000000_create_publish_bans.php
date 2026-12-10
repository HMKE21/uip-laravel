<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('publish_bans', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->nullable()->index(); $t->string('role',50)->nullable();
            $t->string('scope',10); $t->timestamp('until')->nullable(); $t->string('reason')->nullable();
            $t->unsignedBigInteger('created_by'); $t->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('publish_bans'); }
};
