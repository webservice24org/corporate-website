<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('inventory_cleanup_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('target_type', 32);
            $table->unsignedBigInteger('target_id');
            $table->string('operation', 32);
            $table->string('document_number', 100)->nullable()->index();
            $table->unsignedBigInteger('actor_id');
            $table->string('actor_name');
            $table->text('reason');
            $table->json('snapshot');
            $table->timestamp('created_at');
            $table->index(['target_type', 'target_id']);
        });
        Schema::create('inventory_cleanup_archives', function (Blueprint $table) {
            $table->id();
            $table->string('target_type', 32);
            $table->unsignedBigInteger('target_id');
            $table->timestamp('created_at');
            $table->unique(['target_type', 'target_id']);
        });
    }

    public function down(): void
    {
        // Never silently destroy an inventory audit trail.
        if (\Illuminate\Support\Facades\DB::table('inventory_cleanup_events')->exists()) {
            throw new \RuntimeException('Inventory cleanup history exists; retain these tables.');
        }
        Schema::dropIfExists('inventory_cleanup_archives');
        Schema::dropIfExists('inventory_cleanup_events');
    }
};
