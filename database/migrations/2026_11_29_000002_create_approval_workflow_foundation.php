<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['approval_definitions', 'approval_versions', 'approval_version_steps', 'approval_requests', 'approval_request_steps', 'approval_assignments', 'approval_actions', 'approval_commands', 'approval_active_claims'];

    public function up(): void
    {
        $issues = [];
        foreach (['companies', 'users'] as $table) {
            if (! Schema::hasTable($table)) {
                $issues[] = 'Missing prerequisite '.$table;
            }
        }
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table)) {
                $issues[] = 'Reserved table exists: '.$table;
            }
        }
        if ($issues !== []) {
            throw new RuntimeException(implode('; ', $issues).'. No schema changes attempted.');
        }
        Schema::create('approval_definitions', function (Blueprint $t): void {
            $this->identity($t);
            $t->string('code', 64);
            $t->string('name', 160);
            $t->string('source_type', 64);
            $t->boolean('enabled')->default(false);
            $t->unsignedInteger('revision')->default(1);
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('updated_by');
            $t->timestamps();
            $t->unique(['company_id', 'code'], 'ap_def_code_uq');
            $t->index(['company_id', 'source_type', 'enabled'], 'ap_def_resolve_ix');
            $t->foreign('created_by', 'ap_def_maker_fk')->references('id')->on('users')->restrictOnDelete();
            $t->foreign('updated_by', 'ap_def_editor_fk')->references('id')->on('users')->restrictOnDelete();
        });
        Schema::create('approval_versions', function (Blueprint $t): void {
            $this->identity($t);
            $t->unsignedBigInteger('definition_id');
            $t->unsignedInteger('version_number');
            $t->string('state', 16)->default('draft');
            $t->date('effective_from');
            $t->date('effective_until')->nullable();
            $t->json('conditions');
            $t->json('policy_snapshot');
            $t->char('payload_hash', 64);
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('published_by')->nullable();
            $t->dateTime('published_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'definition_id', 'version_number'], 'ap_ver_number_uq');
            $t->index(['company_id', 'state', 'effective_from'], 'ap_ver_date_ix');
            $t->foreign(['company_id', 'definition_id'], 'ap_ver_def_fk')->references(['company_id', 'id'])->on('approval_definitions')->restrictOnDelete();
            $t->foreign('created_by', 'ap_ver_maker_fk')->references('id')->on('users')->restrictOnDelete();
            $t->foreign('published_by', 'ap_ver_publisher_fk')->references('id')->on('users')->restrictOnDelete();
        });
        Schema::create('approval_version_steps', function (Blueprint $t): void {
            $this->identity($t);
            $t->unsignedBigInteger('version_id');
            $t->unsignedInteger('sequence');
            $t->string('name', 160);
            $t->string('permission', 120);
            $t->json('approver_policy');
            $t->boolean('exclude_maker')->default(true);
            $t->boolean('exclude_last_editor')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'version_id', 'sequence'], 'ap_vstep_seq_uq');
            $t->foreign(['company_id', 'version_id'], 'ap_vstep_ver_fk')->references(['company_id', 'id'])->on('approval_versions')->restrictOnDelete();
        });
        Schema::create('approval_requests', function (Blueprint $t): void {
            $this->identity($t);
            $t->unsignedBigInteger('version_id');
            $t->string('source_type', 64);
            $t->unsignedBigInteger('source_id');
            $t->unsignedInteger('submission_cycle');
            $t->unsignedInteger('source_revision');
            $t->char('source_hash', 64);
            $t->json('policy_snapshot');
            $t->char('policy_hash', 64);
            $t->string('state', 16)->default('pending');
            $t->unsignedInteger('revision')->default(1);
            $t->unsignedBigInteger('maker_id');
            $t->unsignedBigInteger('last_editor_id');
            $t->unsignedBigInteger('submitted_by');
            $t->dateTime('submitted_at');
            $t->dateTime('completed_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'source_type', 'source_id', 'submission_cycle'], 'ap_req_cycle_uq');
            $t->unique(['company_id', 'id', 'source_type', 'source_id'], 'ap_req_source_uq');
            $t->index(['company_id', 'state', 'id'], 'ap_req_inbox_ix');
            $t->foreign(['company_id', 'version_id'], 'ap_req_ver_fk')->references(['company_id', 'id'])->on('approval_versions')->restrictOnDelete();
            foreach (['maker_id', 'last_editor_id', 'submitted_by'] as $index => $field) {
                $t->foreign($field, 'ap_req_actor_'.$index.'_fk')->references('id')->on('users')->restrictOnDelete();
            }
        });
        Schema::create('approval_request_steps', function (Blueprint $t): void {
            $this->identity($t);
            $t->unsignedBigInteger('request_id');
            $t->unsignedInteger('sequence');
            $t->string('state', 16)->default('waiting');
            $t->json('policy_snapshot');
            $t->unsignedInteger('revision')->default(1);
            $t->dateTime('decided_at')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'request_id', 'sequence'], 'ap_rstep_seq_uq');
            $t->unique(['company_id', 'request_id', 'id'], 'ap_rstep_req_uq');
            $t->foreign(['company_id', 'request_id'], 'ap_rstep_req_fk')->references(['company_id', 'id'])->on('approval_requests')->restrictOnDelete();
        });
        Schema::create('approval_assignments', function (Blueprint $t): void {
            $this->identity($t);
            $t->unsignedBigInteger('request_id');
            $t->unsignedBigInteger('request_step_id');
            $t->unsignedBigInteger('user_id');
            $t->string('permission', 120);
            $t->dateTime('assigned_at');
            $t->unique(['company_id', 'request_step_id', 'user_id'], 'ap_assign_user_uq');
            $t->index(['company_id', 'user_id', 'request_id'], 'ap_assign_inbox_ix');
            $t->foreign(['company_id', 'request_id', 'request_step_id'], 'ap_assign_step_fk')->references(['company_id', 'request_id', 'id'])->on('approval_request_steps')->restrictOnDelete();
            $t->foreign('user_id', 'ap_assign_user_fk')->references('id')->on('users')->restrictOnDelete();
        });
        Schema::create('approval_actions', function (Blueprint $t): void {
            $this->identity($t);
            $t->unsignedBigInteger('request_id');
            $t->unsignedInteger('sequence');
            $t->unsignedBigInteger('actor_id');
            $t->string('action', 24);
            $t->string('from_state', 16)->nullable();
            $t->string('to_state', 16);
            $t->unsignedInteger('request_revision');
            $t->char('command_key_hash', 64);
            $t->char('command_hash', 64);
            $t->char('previous_hash', 64)->nullable();
            $t->char('payload_hash', 64);
            $t->text('reason')->nullable();
            $t->json('evidence');
            $t->dateTime('occurred_at');
            $t->unique(['company_id', 'request_id', 'sequence'], 'ap_action_seq_uq');
            $t->unique(['company_id', 'request_id', 'command_key_hash'], 'ap_action_key_uq');
            $t->foreign(['company_id', 'request_id'], 'ap_action_req_fk')->references(['company_id', 'id'])->on('approval_requests')->restrictOnDelete();
            $t->foreign('actor_id', 'ap_action_actor_fk')->references('id')->on('users')->restrictOnDelete();
        });
        Schema::create('approval_commands', function (Blueprint $t): void {
            $this->identity($t);
            $t->unsignedBigInteger('request_id');
            $t->unsignedBigInteger('actor_id');
            $t->char('key_hash', 64);
            $t->char('command_hash', 64);
            $t->json('result_snapshot');
            $t->dateTime('occurred_at');
            $t->unique(['company_id', 'request_id', 'key_hash'], 'ap_cmd_key_uq');
            $t->foreign(['company_id', 'request_id'], 'ap_cmd_req_fk')->references(['company_id', 'id'])->on('approval_requests')->restrictOnDelete();
            $t->foreign('actor_id', 'ap_cmd_actor_fk')->references('id')->on('users')->restrictOnDelete();
        });
        Schema::create('approval_active_claims', function (Blueprint $t): void {
            $this->identity($t);
            $t->string('source_type', 64);
            $t->unsignedBigInteger('source_id');
            $t->unsignedBigInteger('request_id');
            $t->dateTime('claimed_at');
            $t->unique(['company_id', 'source_type', 'source_id'], 'ap_claim_source_uq');
            $t->unique(['company_id', 'request_id'], 'ap_claim_req_uq');
            $t->foreign(['company_id', 'request_id', 'source_type', 'source_id'], 'ap_claim_source_fk')->references(['company_id', 'id', 'source_type', 'source_id'])->on('approval_requests')->restrictOnDelete();
        });
    }

    private function identity(Blueprint $t): void
    {
        $t->id();
        $t->unsignedBigInteger('company_id');
        $t->unique(['company_id', 'id'], $t->getTable().'_owner_uq');
        $t->foreign('company_id', $t->getTable().'_company_fk')->references('id')->on('companies')->restrictOnDelete();
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
