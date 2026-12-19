<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('approval_definitions') || Schema::hasTable('approval_configuration_events')) {
            throw new RuntimeException('Approval configuration prerequisites or table names conflict. No schema changes attempted.');
        }
        Schema::create('approval_configuration_events', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('definition_id');
            $t->unsignedInteger('revision');
            $t->unsignedBigInteger('actor_id');
            $t->string('action', 24);
            $t->text('reason');
            $t->json('payload');
            $t->char('previous_hash', 64)->nullable();
            $t->char('payload_hash', 64);
            $t->dateTime('occurred_at');
            $t->unique(['company_id', 'definition_id', 'revision'], 'ap_cfg_revision_uq');
            $t->foreign(['company_id', 'definition_id'], 'ap_cfg_def_fk')->references(['company_id', 'id'])->on('approval_definitions')->restrictOnDelete();
            $t->foreign('actor_id', 'ap_cfg_actor_fk')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_configuration_events');
    }
};
