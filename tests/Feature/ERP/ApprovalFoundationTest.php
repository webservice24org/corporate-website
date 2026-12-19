<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\Approval\ApprovalAction;
use App\Models\Approval\ApprovalActiveClaim;
use App\Models\Approval\ApprovalAssignment;
use App\Models\Approval\ApprovalCommand;
use App\Models\Approval\ApprovalDefinition;
use App\Models\Approval\ApprovalRequest;
use App\Models\Approval\ApprovalRequestStep;
use App\Models\Approval\ApprovalVersion;
use App\Models\Approval\ApprovalVersionStep;
use App\Models\Company;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalPayload;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

final class ApprovalFoundationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::query()->create(['name' => 'Approval A', 'code' => 'AP-A', 'status' => 'active', 'currency_code' => 'BDT']);
        $this->actor = User::factory()->create();
    }

    private function definition(): ApprovalDefinition
    {
        return ApprovalDefinition::query()->create(['company_id' => $this->company->getKey(), 'code' => 'leave', 'name' => 'Leave review', 'source_type' => 'hrm.leave_request', 'created_by' => $this->actor->getKey(), 'updated_by' => $this->actor->getKey()]);
    }

    private function version(bool $publish = true): ApprovalVersion
    {
        $definition = $this->definition();
        $row = ApprovalVersion::query()->create(['company_id' => $this->company->getKey(), 'definition_id' => $definition->getKey(), 'version_number' => 1, 'effective_from' => '2026-01-01', 'conditions' => [], 'policy_snapshot' => ['mode' => 'sequential'], 'payload_hash' => str_repeat('a', 64), 'created_by' => $this->actor->getKey()]);
        ApprovalVersionStep::query()->create(['company_id' => $this->company->getKey(), 'version_id' => $row->getKey(), 'sequence' => 1, 'name' => 'Review', 'permission' => 'erp.leave-requests.approve', 'approver_policy' => ['users' => [$this->actor->getKey()]]]);
        if ($publish) {
            $row->fill(['state' => 'published', 'published_by' => $this->actor->getKey(), 'published_at' => now()])->save();
        }

        return $row;
    }

    private function request(?ApprovalVersion $version = null, int $cycle = 1): ApprovalRequest
    {
        $version ??= $this->version();

        return ApprovalRequest::query()->create(['company_id' => $this->company->getKey(), 'version_id' => $version->getKey(), 'source_type' => 'hrm.leave_request', 'source_id' => 99, 'submission_cycle' => $cycle, 'source_revision' => 1, 'source_hash' => str_repeat('b', 64), 'policy_snapshot' => ['mode' => 'sequential'], 'policy_hash' => str_repeat('a', 64), 'maker_id' => $this->actor->getKey(), 'last_editor_id' => $this->actor->getKey(), 'submitted_by' => $this->actor->getKey(), 'submitted_at' => now()]);
    }

    public function test_definitions_start_disabled_and_no_existing_module_is_opted_in(): void
    {
        $definition = $this->definition()->refresh();
        $this->assertFalse($definition->getAttribute('enabled'));
        $this->assertDatabaseCount('approval_requests', 0);
        $this->assertFalse(Schema::hasColumn('employee_leave_requests', 'approval_request_id'));
    }

    public function test_published_version_cannot_be_edited(): void
    {
        $row = $this->version();
        $this->expectException(LogicException::class);
        $row->update(['conditions' => ['changed' => true]]);
    }

    public function test_published_version_cannot_be_deleted_even_if_local_state_changes(): void
    {
        $row = $this->version();
        $row->setAttribute('state', 'draft');
        $this->expectException(LogicException::class);
        $row->delete();
    }

    public function test_published_steps_cannot_be_added_or_changed(): void
    {
        $row = $this->version();
        $this->expectException(LogicException::class);
        ApprovalVersionStep::query()->create(['company_id' => $this->company->getKey(), 'version_id' => $row->getKey(), 'sequence' => 2, 'name' => 'Later', 'permission' => 'erp.leave-requests.approve', 'approver_policy' => []]);
    }

    public function test_draft_version_cannot_fund_a_request(): void
    {
        $version = $this->version(false);
        $this->expectException(LogicException::class);
        $this->request($version);
    }

    public function test_publication_requires_steps(): void
    {
        $row = $this->version(false);
        ApprovalVersionStep::query()->where('version_id', $row->getKey())->delete();
        $this->expectException(LogicException::class);
        $row->update(['state' => 'published', 'published_by' => $this->actor->getKey(), 'published_at' => now()]);
    }

    public function test_company_link_is_enforced_by_database_even_when_models_are_bypassed(): void
    {
        $definition = $this->definition();
        $foreign = Company::query()->create(['name' => 'B', 'code' => 'AP-B', 'status' => 'active', 'currency_code' => 'BDT']);
        $this->expectException(QueryException::class);
        DB::table('approval_versions')->insert(['company_id' => $foreign->getKey(), 'definition_id' => $definition->getKey(), 'version_number' => 1, 'state' => 'draft', 'effective_from' => '2026-01-01', 'conditions' => '[]', 'policy_snapshot' => '[]', 'payload_hash' => str_repeat('a', 64), 'created_by' => $this->actor->getKey()]);
    }

    public function test_duplicate_version_number_is_rejected(): void
    {
        $row = $this->version(false);
        $this->expectException(QueryException::class);
        $row->replicate()->save();
    }

    public function test_only_one_active_claim_exists_per_source_across_submission_cycles(): void
    {
        $request = $this->request();
        $other = $this->request(ApprovalVersion::query()->findOrFail($request->getAttribute('version_id')), 2);
        ApprovalActiveClaim::query()->create(['company_id' => $this->company->getKey(), 'source_type' => 'hrm.leave_request', 'source_id' => 99, 'request_id' => $request->getKey(), 'claimed_at' => now()]);
        $this->expectException(QueryException::class);
        ApprovalActiveClaim::query()->create(['company_id' => $this->company->getKey(), 'source_type' => 'hrm.leave_request', 'source_id' => 99, 'request_id' => $other->getKey(), 'claimed_at' => now()]);
    }

    public function test_active_claim_cannot_point_to_a_different_source(): void
    {
        $request = $this->request();
        $this->expectException(QueryException::class);
        ApprovalActiveClaim::query()->create(['company_id' => $this->company->getKey(), 'source_type' => 'hrm.leave_request', 'source_id' => 100, 'request_id' => $request->getKey(), 'claimed_at' => now()]);
    }

    public function test_request_snapshot_cannot_change(): void
    {
        $request = $this->request();
        $this->expectException(LogicException::class);
        $request->update(['source_hash' => str_repeat('c', 64)]);
    }

    public function test_action_is_append_only_through_model(): void
    {
        $request = $this->request();
        $action = ApprovalAction::query()->create(['company_id' => $this->company->getKey(), 'request_id' => $request->getKey(), 'sequence' => 1, 'actor_id' => $this->actor->getKey(), 'action' => 'submit', 'to_state' => 'pending', 'request_revision' => 1, 'command_key_hash' => str_repeat('d', 64), 'command_hash' => str_repeat('e', 64), 'payload_hash' => str_repeat('f', 64), 'evidence' => [], 'occurred_at' => now()]);
        $this->expectException(LogicException::class);
        $action->update(['reason' => 'rewrite']);
    }

    public function test_command_evidence_cannot_be_deleted(): void
    {
        $request = $this->request();
        $command = ApprovalCommand::query()->create(['company_id' => $this->company->getKey(), 'request_id' => $request->getKey(), 'actor_id' => $this->actor->getKey(), 'key_hash' => str_repeat('d', 64), 'command_hash' => str_repeat('e', 64), 'result_snapshot' => ['state' => 'pending'], 'occurred_at' => now()]);
        $this->expectException(LogicException::class);
        $command->delete();
    }

    public function test_assignment_must_belong_to_its_request_step(): void
    {
        $request = $this->request();
        $other = $this->request(ApprovalVersion::query()->findOrFail($request->getAttribute('version_id')), 2);
        $step = ApprovalRequestStep::query()->create(['company_id' => $this->company->getKey(), 'request_id' => $request->getKey(), 'sequence' => 1, 'policy_snapshot' => []]);
        $this->expectException(QueryException::class);
        ApprovalAssignment::query()->create(['company_id' => $this->company->getKey(), 'request_id' => $other->getKey(), 'request_step_id' => $step->getKey(), 'user_id' => $this->actor->getKey(), 'permission' => 'erp.leave-requests.approve', 'assigned_at' => now()]);
    }

    public function test_evidence_hash_preserves_list_order_but_ignores_object_key_order(): void
    {
        $hash = new ApprovalPayload;
        $this->assertSame($hash->hash(['a' => '1.00', 'b' => ['y' => 2, 'x' => 1]]), $hash->hash(['b' => ['x' => 1, 'y' => 2], 'a' => '1.00']));
        $this->assertNotSame($hash->hash(['steps' => [1, 2]]), $hash->hash(['steps' => [2, 1]]));
    }

    public function test_evidence_hash_rejects_float_amounts(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ApprovalPayload)->hash(['amount' => 1.25]);
    }

    public function test_outer_rollback_leaves_no_partial_definition(): void
    {
        try {
            DB::transaction(function (): void {
                $this->definition();
                throw new LogicException('Rollback probe');
            });
        } catch (LogicException $exception) {
            $this->assertSame('Rollback probe', $exception->getMessage());
        }
        $this->assertDatabaseCount('approval_definitions', 0);
    }

    public function test_migration_collision_reports_before_modifying_existing_schema(): void
    {
        $files = glob(database_path('migrations/*_create_approval_workflow_foundation.php')) ?: [];
        $this->assertCount(1, $files);
        $migration = require $files[0];
        try {
            $migration->up();
            $this->fail('Expected a reserved-table collision.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('No schema changes attempted', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('approval_active_claims'));
        $this->assertDatabaseCount('approval_definitions', 0);
    }

    public function test_duplicate_command_key_cannot_record_a_second_result(): void
    {
        $request = $this->request();
        $row = ApprovalCommand::query()->create(['company_id' => $this->company->getKey(), 'request_id' => $request->getKey(), 'actor_id' => $this->actor->getKey(), 'key_hash' => str_repeat('d', 64), 'command_hash' => str_repeat('e', 64), 'result_snapshot' => ['state' => 'pending'], 'occurred_at' => now()]);
        $this->expectException(QueryException::class);
        $row->replicate()->save();
    }

    public function test_hashes_are_validated_before_storage(): void
    {
        $row = $this->version(false);
        $this->expectException(LogicException::class);
        $row->update(['payload_hash' => 'not-a-hash']);
    }
}
