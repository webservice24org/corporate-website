<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employee_leave_requests') || Schema::hasTable('leave_decision_events')) {
            throw new RuntimeException('Leave prerequisites or evidence table conflict. No schema changes attempted.');
        }
        foreach (['created_by', 'last_edited_by', 'content_revision', 'state_revision', 'attachment_disk', 'attachment_hash'] as $column) {
            if (Schema::hasColumn('employee_leave_requests', $column)) {
                throw new RuntimeException('Reserved leave evidence column exists: '.$column.'. No schema changes attempted.');
            }
        }
        Schema::table('employee_leave_requests', function (Blueprint $t): void {
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('last_edited_by')->nullable();
            $t->unsignedInteger('content_revision')->default(1);
            $t->unsignedInteger('state_revision')->default(1);
            $t->string('attachment_disk', 16)->nullable();
            $t->char('attachment_hash', 64)->nullable();
            $t->foreign('created_by', 'leave_maker_fk')->references('id')->on('users')->restrictOnDelete();
            $t->foreign('last_edited_by', 'leave_editor_fk')->references('id')->on('users')->restrictOnDelete();
        });
        Schema::create('leave_decision_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('leave_request_id');
            $t->unsignedInteger('state_revision');
            $t->unsignedBigInteger('actor_id');
            $t->string('action', 24);
            $t->string('from_state', 30)->nullable();
            $t->string('to_state', 30);
            $t->char('source_hash', 64);
            $t->char('state_hash', 64);
            $t->char('previous_hash', 64)->nullable();
            $t->char('payload_hash', 64);
            $t->dateTime('occurred_at');
            $t->unique(['company_id', 'leave_request_id', 'state_revision'], 'leave_event_revision_uq');
            $t->foreign('company_id', 'leave_event_company_fk')->references('id')->on('companies')->restrictOnDelete();
            $t->foreign('leave_request_id', 'leave_event_request_fk')->references('id')->on('employee_leave_requests')->restrictOnDelete();
            $t->foreign('actor_id', 'leave_event_actor_fk')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_decision_events');
        Schema::table('employee_leave_requests', function (Blueprint $t): void {
            $t->dropForeign('leave_maker_fk');
            $t->dropForeign('leave_editor_fk');
            $t->dropColumn(['created_by', 'last_edited_by', 'content_revision', 'state_revision', 'attachment_disk', 'attachment_hash']);
        });
    }
};
