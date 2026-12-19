<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('approval_leave_pilots') || ! Schema::hasTable('leave_decision_events')
            || Schema::hasColumn('employee_leave_requests', 'approval_activation_id')) {
            throw new RuntimeException('Leave integration prerequisites or reserved column conflict. No DDL attempted.');
        }
        foreach (['approval_leave_activation_events', 'approval_leave_activation_heads', 'approval_leave_effects'] as $table) {
            if (Schema::hasTable($table)) {
                throw new RuntimeException('Reserved leave integration table exists: '.$table.'. No DDL attempted.');
            }
        }
        Schema::create('approval_leave_activation_events', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('revision');
            $t->string('state', 20);
            $t->unsignedBigInteger('pilot_id');
            $t->unsignedInteger('pilot_revision');
            $t->json('binding_snapshot');
            $t->char('binding_hash', 64);
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->text('reason');
            $t->char('previous_hash', 64)->nullable();
            $t->char('payload_hash', 64);
            $t->dateTime('occurred_at');
            $t->unique(['company_id', 'revision'], 'alaevent_revision_uq');
            $t->unique(['company_id', 'id'], 'alaevent_company_id_uq');
            $t->foreign(['company_id', 'pilot_id'], 'alaevent_pilot_fk')->references(['company_id', 'id'])->on('approval_leave_pilots')->restrictOnDelete();
        });
        Schema::create('approval_leave_activation_heads', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('company_id')->unique()->constrained()->restrictOnDelete();
            $t->unsignedBigInteger('event_id');
            $t->unsignedInteger('revision');
            $t->string('state', 20);
            $t->foreign(['company_id', 'event_id'], 'alahead_event_fk')->references(['company_id', 'id'])->on('approval_leave_activation_events')->restrictOnDelete();
        });
        Schema::table('employee_leave_requests', function (Blueprint $t): void {
            $t->unsignedBigInteger('approval_activation_id')->nullable();
            $t->foreign('approval_activation_id', 'leave_activation_fk')->references('id')->on('approval_leave_activation_events')->restrictOnDelete();
        });
        Schema::create('approval_leave_effects', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('request_id');
            $t->foreignId('leave_request_id')->constrained('employee_leave_requests')->restrictOnDelete();
            $t->unsignedBigInteger('activation_event_id');
            $t->foreignId('native_event_id')->constrained('leave_decision_events')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->string('action', 20);
            $t->char('key_hash', 64);
            $t->char('command_hash', 64);
            $t->char('native_event_hash', 64);
            $t->char('native_source_hash', 64);
            $t->char('payload_hash', 64);
            $t->unique(['company_id', 'request_id', 'key_hash'], 'aleffect_command_uq');
            $t->unique('native_event_id', 'aleffect_native_event_uq');
            $t->foreign(['company_id', 'request_id'], 'aleffect_request_fk')->references(['company_id', 'id'])->on('approval_requests')->restrictOnDelete();
            $t->foreign(['company_id', 'activation_event_id'], 'aleffect_activation_fk')->references(['company_id', 'id'])->on('approval_leave_activation_events')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_leave_effects');
        Schema::table('employee_leave_requests', function (Blueprint $t): void {
            $t->dropForeign('leave_activation_fk');
            $t->dropColumn('approval_activation_id');
        });
        Schema::dropIfExists('approval_leave_activation_heads');
        Schema::dropIfExists('approval_leave_activation_events');
    }
};
