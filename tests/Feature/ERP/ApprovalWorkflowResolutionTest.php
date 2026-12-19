<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\Approval\ApprovalDefinition;
use App\Models\Approval\ApprovalVersion;
use App\Models\Approval\ApprovalVersionStep;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalWorkflowPublication;
use App\Services\ERP\Approval\ApprovalWorkflowResolver;
use Database\Seeders\ApprovalWorkflowPermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ApprovalWorkflowResolutionTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $actor;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ApprovalWorkflowPermissionSeeder::class);
        Permission::findOrCreate('erp.leave-requests.approve', 'web');
        Role::findOrCreate('super-admin', 'web');
        $this->actor = User::factory()->create();
        $this->actor->assignRole('super-admin');
        $this->company = Company::query()->create(['code' => 'AP73', 'name' => 'Approval 73', 'status' => 'active', 'currency_code' => 'BDT']);
        $this->reviewer = $this->member();
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo('erp.leave-requests.approve');
        Employee::query()->create(['company_id' => $this->company->getKey(), 'user_id' => $user->getKey(), 'employee_number' => 'AP73-'.$user->getKey(), 'first_name' => 'Review', 'last_name' => 'User', 'employment_status' => 'active']);

        return $user;
    }

    /** @param array<string, mixed> $conditions */
    private function draft(string $code = 'leave', array $conditions = [], string $from = '2026-01-01', ?string $until = null): ApprovalVersion
    {
        $definition = ApprovalDefinition::query()->create(['company_id' => $this->company->getKey(), 'code' => $code, 'name' => 'Leave review', 'source_type' => 'hrm.leave_request', 'enabled' => true, 'created_by' => $this->actor->getKey(), 'updated_by' => $this->actor->getKey()]);
        $version = ApprovalVersion::query()->create(['company_id' => $this->company->getKey(), 'definition_id' => $definition->getKey(), 'version_number' => 1, 'effective_from' => $from, 'effective_until' => $until, 'conditions' => $conditions, 'policy_snapshot' => ['mode' => 'sequential', 'exclude_employee' => true], 'payload_hash' => str_repeat('a', 64), 'created_by' => $this->actor->getKey()]);
        ApprovalVersionStep::query()->create(['company_id' => $this->company->getKey(), 'version_id' => $version->getKey(), 'sequence' => 1, 'name' => 'Review', 'permission' => 'erp.leave-requests.approve', 'approver_policy' => ['user_ids' => [(int) $this->reviewer->getKey()]]]);

        return $version;
    }

    private function publish(ApprovalVersion $version): ApprovalVersion
    {
        $service = app(ApprovalWorkflowPublication::class);
        $hash = $service->fingerprint($this->actor, (int) $this->company->getKey(), (int) $version->getKey());

        return $service->publish($this->actor, (int) $this->company->getKey(), (int) $version->getKey(), $hash);
    }

    /** @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function resolve(array $changes = [], string $date = '2026-10-29'): array
    {
        return app(ApprovalWorkflowResolver::class)->resolve($this->actor, (int) $this->company->getKey(), 'hrm.leave_request', $date, [...['total_days' => '2.00', 'department_id' => null, 'maker_id' => (int) $this->actor->getKey(), 'last_editor_id' => (int) $this->actor->getKey(), 'employee_user_id' => null], ...$changes]);
    }

    public function test_publication_seals_version_and_resolution_is_read_only(): void
    {
        $version = $this->publish($this->draft());
        $result = $this->resolve();
        $this->assertSame('published', $version->getAttribute('state'));
        $this->assertSame($version->getAttribute('payload_hash'), $result['policy_hash']);
        $this->assertSame([(int) $this->reviewer->getKey()], $result['resolved_steps'][0]['user_ids']);
        $this->assertSame('preview_only', $result['authority']);
        $this->assertDatabaseCount('approval_requests', 0);
        $this->assertDatabaseCount('approval_actions', 0);
    }

    public function test_publication_retry_preserves_evidence(): void
    {
        $version = $this->publish($this->draft());
        $before = $version->getRawOriginal();
        $again = $this->publish($version);
        $this->assertSame($before, $again->getRawOriginal());
    }

    public function test_stale_draft_fingerprint_blocks_publication(): void
    {
        $version = $this->draft();
        $service = app(ApprovalWorkflowPublication::class);
        $hash = $service->fingerprint($this->actor, (int) $this->company->getKey(), (int) $version->getKey());
        ApprovalVersionStep::query()->where('version_id', $version->getKey())->firstOrFail()->update(['name' => 'Changed']);
        try {
            $service->publish($this->actor, (int) $this->company->getKey(), (int) $version->getKey(), $hash);
            $this->fail('Expected stale fingerprint refusal.');
        } catch (ValidationException) {
            $this->assertSame('draft', $version->refresh()->getAttribute('state'));
        }
    }

    public function test_overlapping_published_workflows_are_rejected(): void
    {
        $this->publish($this->draft());
        $this->expectException(ValidationException::class);
        $this->publish($this->draft('second'));
    }

    public function test_disjoint_day_bands_resolve_deterministically(): void
    {
        $first = $this->publish($this->draft('short', ['min_days' => '0.01', 'max_days' => '2.00']));
        $second = $this->publish($this->draft('long', ['min_days' => '2.01']));
        $this->assertSame((int) $first->getKey(), $this->resolve()['policy_snapshot']['version_id']);
        $this->assertSame((int) $second->getKey(), $this->resolve(['total_days' => '3.00'])['policy_snapshot']['version_id']);
    }

    public function test_effective_until_is_inclusive_and_next_day_selects_new_version(): void
    {
        $first = $this->publish($this->draft('old', [], '2026-01-01', '2026-10-28'));
        $second = $this->publish($this->draft('new', [], '2026-10-29'));
        $this->assertSame((int) $first->getKey(), $this->resolve([], '2026-10-28')['policy_snapshot']['version_id']);
        $this->assertSame((int) $second->getKey(), $this->resolve()['policy_snapshot']['version_id']);
    }

    public function test_missing_workflow_does_not_auto_approve(): void
    {
        $this->expectException(ValidationException::class);
        $this->resolve();
    }

    public function test_disabled_definition_does_not_match(): void
    {
        $version = $this->publish($this->draft());
        ApprovalDefinition::query()->findOrFail($version->getAttribute('definition_id'))->update(['enabled' => false]);
        $this->expectException(ValidationException::class);
        $this->resolve();
    }

    public function test_role_permission_revocation_blocks_new_resolution(): void
    {
        $this->publish($this->draft());
        $this->reviewer->revokePermissionTo('erp.leave-requests.approve');
        $this->expectException(ValidationException::class);
        $this->resolve();
    }

    public function test_inactive_reviewer_cannot_be_selected(): void
    {
        $this->publish($this->draft());
        Employee::query()->where('user_id', $this->reviewer->getKey())->update(['employment_status' => 'inactive']);
        $this->expectException(ValidationException::class);
        $this->resolve();
    }

    public function test_maker_cannot_approve_even_when_they_are_super_admin(): void
    {
        $this->reviewer->assignRole('super-admin');
        $this->publish($this->draft());
        $this->expectException(ValidationException::class);
        $this->resolve(['maker_id' => (int) $this->reviewer->getKey()]);
    }

    public function test_last_editor_cannot_approve(): void
    {
        $this->publish($this->draft());
        $this->expectException(ValidationException::class);
        $this->resolve(['last_editor_id' => (int) $this->reviewer->getKey()]);
    }

    public function test_employee_cannot_approve_their_own_leave(): void
    {
        $this->publish($this->draft());
        $this->expectException(ValidationException::class);
        $this->resolve(['employee_user_id' => (int) $this->reviewer->getKey()]);
    }

    public function test_another_configured_independent_reviewer_remains_eligible(): void
    {
        $other = $this->member();
        $version = $this->draft();
        ApprovalVersionStep::query()->where('version_id', $version->getKey())->firstOrFail()->update(['approver_policy' => ['user_ids' => [(int) $this->reviewer->getKey(), (int) $other->getKey()]]]);
        $this->publish($version);
        $this->assertSame([(int) $other->getKey()], $this->resolve(['maker_id' => (int) $this->reviewer->getKey()])['resolved_steps'][0]['user_ids']);
    }

    public function test_raw_step_tampering_is_detected(): void
    {
        $version = $this->publish($this->draft());
        DB::table('approval_version_steps')->where('version_id', $version->getKey())->update(['name' => 'Tampered']);
        $this->expectException(ValidationException::class);
        $this->resolve();
    }

    public function test_reordered_policy_json_does_not_break_evidence(): void
    {
        $version = $this->publish($this->draft());
        DB::table('approval_versions')->where('id', $version->getKey())->update(['policy_snapshot' => json_encode(['exclude_employee' => true, 'mode' => 'sequential'])]);
        $this->assertSame('preview_only', $this->resolve()['authority']);
    }

    public function test_unknown_condition_keys_are_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->publish($this->draft('leave', ['expression' => 'true']));
    }

    public function test_float_days_are_rejected(): void
    {
        $this->publish($this->draft());
        $this->expectException(ValidationException::class);
        $this->resolve(['total_days' => 2.5]);
    }

    public function test_invalid_calendar_date_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->resolve([], '2026-02-30');
    }

    public function test_publication_refuses_ineligible_configured_user(): void
    {
        $version = $this->draft();
        $this->reviewer->revokePermissionTo('erp.leave-requests.approve');
        $this->expectException(ValidationException::class);
        $this->publish($version);
    }

    public function test_permission_alone_does_not_grant_foreign_company_access(): void
    {
        $this->reviewer->givePermissionTo('erp.approval-workflows.view');
        $foreign = Company::query()->create(['code' => 'AP73-B', 'name' => 'B', 'status' => 'active', 'currency_code' => 'BDT']);
        $this->expectException(AuthorizationException::class);
        app(ApprovalWorkflowPublication::class)->fingerprint($this->reviewer, (int) $foreign->getKey(), 1);
    }

    public function test_manage_permission_does_not_grant_publication(): void
    {
        $version = $this->draft();
        $this->reviewer->givePermissionTo('erp.approval-workflows.manage');
        $this->expectException(AuthorizationException::class);
        app(ApprovalWorkflowPublication::class)->publish($this->reviewer, (int) $this->company->getKey(), (int) $version->getKey(), str_repeat('a', 64));
    }

    public function test_outer_publication_rollback_preserves_draft(): void
    {
        $version = $this->draft();
        try {
            DB::transaction(function () use ($version): void {
                $this->publish($version);
                throw new \LogicException('rollback');
            });
        } catch (\LogicException) {
            $this->assertSame('draft', $version->refresh()->getAttribute('state'));
        }
    }

    public function test_ambiguous_imported_configuration_is_not_resolved_by_first_match(): void
    {
        $this->publish($this->draft());
        $other = $this->draft('imported');
        $hash = app(ApprovalWorkflowPublication::class)->fingerprint($this->actor, (int) $this->company->getKey(), (int) $other->getKey());
        DB::table('approval_versions')->where('id', $other->getKey())->update(['state' => 'published', 'payload_hash' => $hash, 'published_by' => $this->actor->getKey(), 'published_at' => now()]);
        $this->expectException(ValidationException::class);
        $this->resolve();
    }

    public function test_foreign_department_is_rejected_before_resolution(): void
    {
        $foreign = Company::query()->create(['code' => 'AP73-C', 'name' => 'C', 'status' => 'active', 'currency_code' => 'BDT']);
        $department = Department::query()->create(['company_id' => $foreign->getKey(), 'code' => 'DP73', 'name' => 'Foreign', 'status' => 'active']);
        $this->publish($this->draft());
        $this->expectException(ValidationException::class);
        $this->resolve(['department_id' => (int) $department->getKey()]);
    }

    public function test_unknown_adapter_cannot_be_used(): void
    {
        $this->expectException(ValidationException::class);
        app(ApprovalWorkflowResolver::class)->resolve($this->actor, (int) $this->company->getKey(), 'arbitrary.table', '2026-10-29', []);
    }
}
