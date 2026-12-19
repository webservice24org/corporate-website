<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\Approval\ApprovalDefinition;
use App\Models\Approval\ApprovalRequest;
use App\Models\Approval\ApprovalVersion;
use App\Models\Approval\ApprovalVersionStep;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalAdapterRegistry;
use App\Services\ERP\Approval\ApprovalRequestEngine;
use App\Services\ERP\Approval\ApprovalWorkflowPublication;
use Database\Seeders\ApprovalWorkflowPermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\ERP\ApprovalEngineTestAdapter;
use Tests\TestCase;

final class ApprovalRequestEngineTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $maker;

    private User $reviewer;

    private ApprovalEngineTestAdapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Synthetic adapter fixtures use SQLite; run real-adapter MySQL concurrency acceptance separately.');
        }
        Schema::create('approval_engine_test_sources', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('maker_id');
            $t->unsignedBigInteger('editor_id');
            $t->unsignedInteger('revision');
            $t->string('days');
            $t->string('state');
        });
        Schema::create('approval_engine_test_effects', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('source_id');
            $t->unsignedBigInteger('request_id');
            $t->string('key_hash');
            $t->string('command_hash');
            $t->string('action');
            $t->unique(['company_id', 'request_id', 'key_hash']);
        });
        $this->seed(ApprovalWorkflowPermissionSeeder::class);
        foreach (['view', 'create', 'approve', 'reject', 'cancel'] as $permission) {
            Permission::findOrCreate('erp.leave-requests.'.$permission, 'web');
        }
        Role::findOrCreate('super-admin', 'web');
        $this->company = Company::query()->create(['code' => 'AP74', 'name' => 'Approval 74', 'status' => 'active', 'currency_code' => 'BDT']);
        $this->maker = User::factory()->create();
        $this->maker->assignRole('super-admin');
        $this->reviewer = $this->member();
        DB::table('approval_engine_test_sources')->insert(['id' => 1, 'company_id' => $this->company->getKey(), 'maker_id' => $this->maker->getKey(), 'editor_id' => $this->maker->getKey(), 'revision' => 1, 'days' => '2.00', 'state' => 'draft']);
        $this->adapter = new ApprovalEngineTestAdapter;
        $this->app->instance(ApprovalAdapterRegistry::class, new ApprovalAdapterRegistry([$this->adapter]));
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['erp.leave-requests.view', 'erp.leave-requests.create', 'erp.leave-requests.approve', 'erp.leave-requests.reject', 'erp.leave-requests.cancel']);
        Employee::query()->create(['company_id' => $this->company->getKey(), 'user_id' => $user->getKey(), 'employee_number' => 'AP74-'.$user->getKey(), 'first_name' => 'Review', 'last_name' => 'User', 'employment_status' => 'active']);

        return $user;
    }

    private function workflow(int $steps = 1): void
    {
        $definition = ApprovalDefinition::query()->create(['company_id' => $this->company->getKey(), 'code' => 'leave', 'name' => 'Leave', 'source_type' => 'hrm.leave_request', 'enabled' => true, 'created_by' => $this->maker->getKey(), 'updated_by' => $this->maker->getKey()]);
        $version = ApprovalVersion::query()->create(['company_id' => $this->company->getKey(), 'definition_id' => $definition->getKey(), 'version_number' => 1, 'effective_from' => '2026-01-01', 'conditions' => [], 'policy_snapshot' => ['mode' => 'sequential', 'exclude_employee' => true], 'payload_hash' => str_repeat('a', 64), 'created_by' => $this->maker->getKey()]);
        for ($sequence = 1; $sequence <= $steps; $sequence++) {
            ApprovalVersionStep::query()->create(['company_id' => $this->company->getKey(), 'version_id' => $version->getKey(), 'sequence' => $sequence, 'name' => 'Review '.$sequence, 'permission' => 'erp.leave-requests.approve', 'approver_policy' => ['user_ids' => [(int) $this->reviewer->getKey()]]]);
        }
        $publication = app(ApprovalWorkflowPublication::class);
        $publication->publish($this->maker, (int) $this->company->getKey(), (int) $version->getKey(), $publication->fingerprint($this->maker, (int) $this->company->getKey(), (int) $version->getKey()));
    }

    /** @return array<string, mixed> */
    private function submit(string $key = 'submission-key-0001'): array
    {
        return app(ApprovalRequestEngine::class)->submit($this->maker, (int) $this->company->getKey(), 'hrm.leave_request', 1, 1, $key);
    }

    /** @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function decide(array $request, string $action = 'approve', string $key = 'decision-key-000001', ?string $reason = null): array
    {
        return app(ApprovalRequestEngine::class)->act($this->reviewer, (int) $this->company->getKey(), $request['request_id'], $request['revision'], $action, $key, $reason);
    }

    public function test_default_registry_has_no_live_adapters(): void
    {
        $this->expectException(\LogicException::class);
        (new ApprovalAdapterRegistry)->get('hrm.leave_request');
    }

    public function test_submission_captures_policy_assignments_claim_and_native_evidence(): void
    {
        $this->workflow();
        $result = $this->submit();
        $this->assertSame('pending', $result['state']);
        foreach (['approval_requests', 'approval_request_steps', 'approval_assignments', 'approval_active_claims', 'approval_actions', 'approval_commands', 'approval_engine_test_effects'] as $table) {
            $this->assertDatabaseCount($table, 1);
        }
    }

    public function test_submission_does_not_require_workflow_configuration_permission(): void
    {
        $this->workflow();
        // A normal company member submits while another user is configured to review.
        $other = $this->member();
        DB::table('approval_engine_test_sources')->where('id', 1)->update(['maker_id' => $other->getKey(), 'editor_id' => $other->getKey()]);
        $result = app(ApprovalRequestEngine::class)->submit($other, (int) $this->company->getKey(), 'hrm.leave_request', 1, 1, 'staff-submit-key-001');
        $this->assertSame('pending', $result['state']);
        $this->assertFalse($other->can('erp.approval-workflows.view'));
    }

    public function test_submission_replay_does_not_duplicate_any_member(): void
    {
        $this->workflow();
        $first = $this->submit();
        $this->assertSame($first, $this->submit());
        $this->assertDatabaseCount('approval_requests', 1);
        $this->assertDatabaseCount('approval_engine_test_effects', 1);
    }

    public function test_another_submission_key_cannot_create_a_second_active_request(): void
    {
        $this->workflow();
        $this->submit();
        $this->expectException(ValidationException::class);
        $this->submit('submission-key-0002');
    }

    public function test_final_approval_commits_native_effect_and_releases_claim(): void
    {
        $this->workflow();
        $result = $this->decide($this->submit());
        $this->assertSame('approved', $result['state']);
        $this->assertSame('approved', DB::table('approval_engine_test_sources')->value('state'));
        $this->assertDatabaseCount('approval_active_claims', 0);
        $this->assertDatabaseCount('approval_actions', 2);
        $this->assertDatabaseCount('approval_engine_test_effects', 2);
    }

    public function test_intermediate_approval_does_not_approve_native_source(): void
    {
        $this->workflow(2);
        $first = $this->decide($this->submit());
        $this->assertSame('pending', $first['state']);
        $this->assertNull($first['native_action']);
        $this->assertSame('pending', DB::table('approval_engine_test_sources')->value('state'));
        $this->assertDatabaseCount('approval_engine_test_effects', 1);
        $last = $this->decide($first, 'approve', 'decision-key-000002');
        $this->assertSame('approved', $last['state']);
    }

    public function test_decision_replay_returns_original_result_after_terminal_state(): void
    {
        $this->workflow();
        $submitted = $this->submit();
        $approved = $this->decide($submitted);
        $this->assertSame($approved, $this->decide($submitted));
        $this->assertSame($submitted, $this->submit());
        $this->assertDatabaseCount('approval_engine_test_effects', 2);
    }

    public function test_command_key_conflict_is_rejected(): void
    {
        $this->workflow();
        $request = $this->submit();
        $this->decide($request);
        $this->expectException(ValidationException::class);
        $this->decide($request, 'reject', 'decision-key-000001', 'Different command');
    }

    public function test_stale_revision_cannot_decide_next_step(): void
    {
        $this->workflow(2);
        $request = $this->submit();
        $this->decide($request);
        $this->expectException(ValidationException::class);
        $this->decide($request, 'approve', 'decision-key-000002');
    }

    public function test_native_failure_rolls_back_submission_completely(): void
    {
        $this->workflow();
        $this->adapter->failApply = true;
        try {
            $this->submit();
            $this->fail('Expected failure.');
        } catch (\LogicException $exception) {
            $this->assertSame('Native failure probe', $exception->getMessage());
        }
        $this->assertDatabaseCount('approval_requests', 0);
        $this->assertDatabaseCount('approval_actions', 0);
        $this->assertDatabaseCount('approval_active_claims', 0);
        $this->assertDatabaseCount('approval_engine_test_effects', 0);
        $this->assertSame('draft', DB::table('approval_engine_test_sources')->value('state'));
    }

    public function test_native_failure_rolls_back_decision_and_step_changes(): void
    {
        $this->workflow();
        $request = $this->submit();
        $this->adapter->failApply = true;
        try {
            $this->decide($request);
            $this->fail('Expected failure.');
        } catch (\LogicException $exception) {
            $this->assertSame('Native failure probe', $exception->getMessage());
        }
        $this->assertSame('pending', ApprovalRequest::query()->findOrFail($request['request_id'])->getAttribute('state'));
        $this->assertDatabaseHas('approval_request_steps', ['state' => 'pending']);
        $this->assertDatabaseCount('approval_actions', 1);
        $this->assertDatabaseCount('approval_engine_test_effects', 1);
    }

    public function test_changed_source_content_blocks_approval(): void
    {
        $this->workflow();
        $request = $this->submit();
        DB::table('approval_engine_test_sources')->where('id', 1)->update(['days' => '3.00']);
        $this->expectException(ValidationException::class);
        $this->decide($request);
    }

    public function test_maker_cannot_bypass_assignment_with_super_admin(): void
    {
        $this->workflow();
        $request = $this->submit();
        $this->expectException(AuthorizationException::class);
        app(ApprovalRequestEngine::class)->act($this->maker, (int) $this->company->getKey(), $request['request_id'], 1, 'approve', 'maker-decision-0001');
    }

    public function test_permission_revocation_blocks_a_new_decision(): void
    {
        $this->workflow();
        $request = $this->submit();
        $this->reviewer->revokePermissionTo('erp.leave-requests.approve');
        $this->expectException(AuthorizationException::class);
        $this->decide($request);
    }

    public function test_frozen_request_survives_definition_disable_and_still_requires_current_reviewer_access(): void
    {
        $this->workflow();
        $request = $this->submit();
        ApprovalDefinition::query()->firstOrFail()->update(['enabled' => false]);
        $this->assertSame('approved', $this->decide($request)['state']);
    }

    public function test_return_closes_request_and_resubmission_creates_next_cycle(): void
    {
        $this->workflow();
        $request = $this->submit();
        $this->assertSame('returned', $this->decide($request, 'return', 'return-key-0000001', 'Please review')['state']);
        $next = $this->submit('submission-key-0002');
        $this->assertNotSame($request['request_id'], $next['request_id']);
        $this->assertDatabaseHas('approval_requests', ['id' => $next['request_id'], 'submission_cycle' => 2]);
    }

    public function test_rejection_requires_reason_and_closes_remaining_steps(): void
    {
        $this->workflow(2);
        $request = $this->submit();
        $this->assertSame('rejected', $this->decide($request, 'reject', 'reject-key-0000001', 'Not eligible')['state']);
        $this->assertDatabaseHas('approval_request_steps', ['sequence' => 2, 'state' => 'cancelled']);
    }

    public function test_missing_reason_is_rejected_without_writes(): void
    {
        $this->workflow();
        $request = $this->submit();
        $this->expectException(ValidationException::class);
        $this->decide($request, 'reject');
    }

    public function test_native_authorized_cancel_closes_request(): void
    {
        $this->workflow();
        $request = $this->submit();
        $result = app(ApprovalRequestEngine::class)->act($this->maker, (int) $this->company->getKey(), $request['request_id'], 1, 'cancel', 'cancel-key-0000001', 'Withdrawn');
        $this->assertSame('cancelled', $result['state']);
        $this->assertDatabaseCount('approval_active_claims', 0);
    }

    public function test_missing_claim_is_not_recreated_on_retry(): void
    {
        $this->workflow();
        $this->submit();
        DB::table('approval_active_claims')->delete();
        $this->expectException(ValidationException::class);
        $this->submit();
    }

    public function test_missing_action_tail_is_not_repaired(): void
    {
        $this->workflow();
        $request = $this->submit();
        $this->decide($request);
        DB::table('approval_actions')->where('sequence', 2)->delete();
        $this->expectException(ValidationException::class);
        $this->decide($request);
    }

    public function test_missing_command_is_not_repaired(): void
    {
        $this->workflow();
        $this->submit();
        DB::table('approval_commands')->delete();
        $this->expectException(ValidationException::class);
        $this->submit();
    }

    public function test_missing_native_effect_blocks_retry(): void
    {
        $this->workflow();
        $this->submit();
        DB::table('approval_engine_test_effects')->delete();
        $this->expectException(ValidationException::class);
        $this->submit();
    }

    public function test_missing_assignment_blocks_decision(): void
    {
        $this->workflow();
        $request = $this->submit();
        DB::table('approval_assignments')->delete();
        $this->expectException(ValidationException::class);
        $this->decide($request);
    }

    public function test_changed_action_evidence_is_rejected(): void
    {
        $this->workflow();
        $request = $this->submit();
        DB::table('approval_actions')->update(['reason' => 'tamper']);
        $this->expectException(ValidationException::class);
        $this->decide($request);
    }

    public function test_completed_replay_requires_read_access_but_not_new_approval_permission(): void
    {
        $this->workflow();
        $request = $this->submit();
        $approved = $this->decide($request);
        $this->reviewer->revokePermissionTo('erp.leave-requests.approve');
        $this->assertSame($approved, $this->decide($request));
        $this->assertDatabaseCount('approval_engine_test_effects', 2);
    }

    public function test_source_permission_does_not_grant_foreign_company_access(): void
    {
        $this->workflow();
        $request = $this->submit();
        $foreign = Company::query()->create(['code' => 'AP74-B', 'name' => 'B', 'status' => 'active', 'currency_code' => 'BDT']);
        $user = User::factory()->create();
        $user->givePermissionTo(['erp.leave-requests.view', 'erp.leave-requests.approve']);
        Employee::query()->create(['company_id' => $foreign->getKey(), 'user_id' => $user->getKey(), 'employee_number' => 'AP74-F', 'first_name' => 'Foreign', 'last_name' => 'User', 'employment_status' => 'active']);
        $this->expectException(AuthorizationException::class);
        app(ApprovalRequestEngine::class)->act($user, (int) $this->company->getKey(), $request['request_id'], 1, 'approve', 'foreign-key-000001');
    }

    public function test_missing_workflow_rolls_back_without_native_submission(): void
    {
        try {
            $this->submit();
            $this->fail('Expected no workflow.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('approval_requests', 0);
        }
        $this->assertSame('draft', DB::table('approval_engine_test_sources')->value('state'));
        $this->assertDatabaseCount('approval_engine_test_effects', 0);
    }

    public function test_outer_rollback_reverts_successful_engine_submission(): void
    {
        $this->workflow();
        try {
            DB::transaction(function (): void {
                $this->submit();
                throw new \LogicException('Outer rollback');
            });
        } catch (\LogicException $exception) {
            $this->assertSame('Outer rollback', $exception->getMessage());
        }
        $this->assertDatabaseCount('approval_requests', 0);
        $this->assertDatabaseCount('approval_engine_test_effects', 0);
    }
}
