<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('buyer_change_requests', function(Blueprint $t){ $t->id(); $t->unsignedBigInteger('user_id'); $t->string('type'); $t->unsignedBigInteger('target_id'); $t->json('changes'); $t->json('document')->nullable(); $t->string('status')->default('pending'); $t->unsignedBigInteger('reviewed_by')->nullable(); $t->text('review_note')->nullable(); $t->timestamps(); }); Schema::create('invoice_change_notices',function(Blueprint $t){$t->id();$t->unsignedBigInteger('invoice_id');$t->unsignedBigInteger('actor_id');$t->text('note');$t->string('email')->nullable();$t->string('phone')->nullable();$t->string('email_status')->default('pending');$t->string('sms_status')->default('pending');$t->timestamps();}); }
 public function down(): void { Schema::dropIfExists('invoice_change_notices'); Schema::dropIfExists('buyer_change_requests'); }
};
