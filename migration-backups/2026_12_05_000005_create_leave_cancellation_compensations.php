<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('leave_cancellation_events') || ! Schema::hasTable('approval_leave_effects') || Schema::hasTable('leave_cancellation_compensations')) {
            throw new RuntimeException('Cancellation application prerequisites or reserved table conflict. No DDL attempted.');
        }
        Schema::create('leave_cancellation_compensations', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('request_id');
            $t->foreignId('leave_request_id')->constrained('employee_leave_requests')->restrictOnDelete();
            $t->unsignedBigInteger('approval_request_id');
            $t->foreignId('review_event_id')->constrained('leave_cancellation_events')->restrictOnDelete();
            $t->foreignId('post_event_id')->constrained('leave_cancellation_events')->restrictOnDelete();
            $t->foreignId('native_event_id')->constrained('leave_decision_events')->restrictOnDelete();
            $t->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $t->char('review_event_hash', 64);
            $t->char('post_event_hash', 64);
            $t->char('native_event_hash', 64);
            $t->char('native_source_hash', 64);
            $t->char('key_hash', 64);
            $t->char('command_hash', 64);
            $t->json('balance_evidence');
            $t->json('attendance_evidence');
            $t->char('payload_hash', 64);
            $t->unique(['company_id', 'request_id'], 'lcomp_request_uq');
            $t->unique(['company_id', 'leave_request_id'], 'lcomp_native_source_uq');
            $t->unique('native_event_id', 'lcomp_native_event_uq');
            $t->unique('post_event_id', 'lcomp_post_event_uq');
            $t->foreign(['company_id', 'request_id'], 'lcomp_request_fk')->references(['company_id', 'id'])->on('leave_cancellation_requests')->restrictOnDelete();
            $t->foreign(['company_id', 'approval_request_id'], 'lcomp_approval_fk')->references(['company_id', 'id'])->on('approval_requests')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_cancellation_compensations');
    }
};
