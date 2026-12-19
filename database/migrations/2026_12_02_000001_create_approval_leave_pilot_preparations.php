<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('approval_configuration_events') || ! Schema::hasTable('leave_decision_events')
            || Schema::hasTable('approval_leave_pilots') || Schema::hasTable('approval_leave_pilot_events')) {
            throw new RuntimeException('Leave pilot prerequisites or reserved tables conflict. No DDL attempted.');
        }

        Schema::create('approval_leave_pilots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('source_type', 40);
            $table->unsignedBigInteger('version_id');
            $table->string('state', 20);
            $table->unsignedInteger('revision');
            $table->json('binding_snapshot');
            $table->char('binding_hash', 64);
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'source_type'], 'alpilot_company_source_uq');
            $table->unique(['company_id', 'id'], 'alpilot_company_id_uq');
            $table->foreign(['company_id', 'version_id'], 'alpilot_version_fk')->references(['company_id', 'id'])->on('approval_versions')->restrictOnDelete();
        });

        Schema::create('approval_leave_pilot_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('pilot_id');
            $table->unsignedInteger('revision');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 20);
            $table->text('reason');
            $table->json('payload');
            $table->char('previous_hash', 64)->nullable();
            $table->char('payload_hash', 64);
            $table->dateTime('occurred_at');
            $table->unique(['company_id', 'pilot_id', 'revision'], 'alpevent_revision_uq');
            $table->foreign(['company_id', 'pilot_id'], 'alpevent_pilot_fk')->references(['company_id', 'id'])->on('approval_leave_pilots')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_leave_pilot_events');
        Schema::dropIfExists('approval_leave_pilots');
    }
};
