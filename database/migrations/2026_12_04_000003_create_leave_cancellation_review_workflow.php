<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('approval_leave_effects') || ! Schema::hasColumn('employee_leave_requests', 'approval_activation_id')) {
            throw new RuntimeException('Install the live leave adapter before cancellation review. No DDL attempted.');
        }
        foreach (['leave_cancellation_requests', 'leave_cancellation_events', 'leave_cancellation_claims'] as $table) {
            if (Schema::hasTable($table)) {
                throw new RuntimeException('Reserved cancellation table exists: '.$table.'. No DDL attempted.');
            }
        }
        Schema::create('leave_cancellation_requests', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->foreignId('leave_request_id')->constrained('employee_leave_requests')->restrictOnDelete();
            $t->unsignedBigInteger('approval_request_id');
            $t->foreignId('maker_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('reviewer_id')->constrained('users')->restrictOnDelete();
            $t->text('reason');
            $t->json('source_snapshot');
            $t->char('source_hash', 64);
            $t->json('reviewer_snapshot');
            $t->char('reviewer_hash', 64);
            $t->char('create_key_hash', 64);
            $t->char('create_command_hash', 64);
            $t->string('state', 20)->default('draft');
            $t->unsignedInteger('revision')->default(1);
            $t->timestamps();
            $t->unique(['company_id', 'leave_request_id', 'create_key_hash'], 'lcr_create_key_uq');
            $t->unique(['company_id', 'id'], 'lcr_company_id_uq');
            $t->unique(['company_id', 'id', 'leave_request_id'], 'lcr_source_identity_uq');
            $t->foreign(['company_id', 'approval_request_id'], 'lcr_approval_fk')->references(['company_id', 'id'])->on('approval_requests')->restrictOnDelete();
        });
        Schema::create('leave_cancellation_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('request_id');
            $t->unsignedInteger('revision');
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('action', 20);
            $t->string('from_state', 20)->nullable();
            $t->string('to_state', 20);
            $t->text('decision_reason')->nullable();
            $t->char('key_hash', 64);
            $t->char('command_hash', 64);
            $t->char('binding_hash', 64);
            $t->json('result_snapshot');
            $t->char('previous_hash', 64)->nullable();
            $t->char('payload_hash', 64);
            $t->dateTime('occurred_at');
            $t->unique(['company_id', 'request_id', 'revision'], 'lce_revision_uq');
            $t->unique(['company_id', 'request_id', 'key_hash'], 'lce_command_key_uq');
            $t->foreign(['company_id', 'request_id'], 'lce_request_fk')->references(['company_id', 'id'])->on('leave_cancellation_requests')->restrictOnDelete();
        });
        Schema::create('leave_cancellation_claims', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('leave_request_id');
            $t->unsignedBigInteger('request_id');
            $t->unique(['company_id', 'leave_request_id'], 'lcc_source_uq');
            $t->unique(['company_id', 'request_id'], 'lcc_request_uq');
            $t->foreign(['company_id', 'request_id', 'leave_request_id'], 'lcc_source_fk')->references(['company_id', 'id', 'leave_request_id'])->on('leave_cancellation_requests')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_cancellation_claims');
        Schema::dropIfExists('leave_cancellation_events');
        Schema::dropIfExists('leave_cancellation_requests');
    }
};
