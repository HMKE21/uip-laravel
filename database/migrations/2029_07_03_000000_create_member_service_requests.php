<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('member_service_requests', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id'); $t->string('service', 20); $t->string('status', 20)->default('pending');
            $t->decimal('price', 10, 2)->nullable(); $t->string('note')->nullable(); $t->timestamps();
            $t->unique(['user_id', 'service']);
        });
    }
    public function down(): void { Schema::dropIfExists('member_service_requests'); }
};
