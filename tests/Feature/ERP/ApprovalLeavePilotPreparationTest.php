<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\Approval\ApprovalLeavePilot;
use App\Models\Approval\ApprovalLeavePilotEvent;
use App\Models\Approval\ApprovalVersion;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalLeavePilotService;
use App\Services\ERP\Approval\ApprovalWorkflowAdministration;
use Database\Seeders\ApprovalWorkflowPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ApprovalLeavePilotPreparationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private User $reviewer;

    private ApprovalVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ApprovalWorkflowPermissionSeeder::class);
        foreach (['view', 'approve', 'reject'] as $permission) {
            Permission::findOrCreate('erp.leave-requests.'.$permission, 'web');
        }
        Role::findOrCreate('super-admin', 'web');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('super-admin');
        $this->company = Company::query()->create(['code' => 'PILOT-B1', 'name' => 'Leave Pilot', 'status' => 'active', 'currency_code' => 'BDT']);
        $this->reviewer = $this->staff();
        $this->reviewer->givePermissionTo(['erp.leave-requests.view', 'erp.leave-requests.approve', 'erp.leave-requests.reject', 'erp.approval-inbox.view']);
        $service = app(ApprovalWorkflowAdministration::class);
        $this->version = $service->save($this->admin, (int) $this->company->getKey(), ['code' => 'leave', 'name' => 'Pilot leave policy', 'enabled' => true, 'revision' => null, 'version_id' => null,
            'effective_from' => '2026-01-01', 'effective_until' => '2026-12-31', 'min_days' => '0.00', 'max_days' => '9999.99', 'department_ids' => [],
            'steps' => [['name' => 'Independent review', 'user_ids' => [(int) $this->reviewer->getKey()]]], 'reason' => 'Prepare pilot policy']);
        $service->publish($this->admin, (int) $this->company->getKey(), (int) $this->version->getAttribute('definition_id'), (int) $this->version->getKey(), 1, (string) $this->version->getAttribute('payload_hash'), 'Publish pilot policy');
        $this->version->refresh();
    }

    private function staff(): User
    {
        $user = User::factory()->create();
        Employee::query()->create(['company_id' => $this->company->getKey(), 'user_id' => $user->getKey(), 'employee_number' => 'PILOT-'.$user->getKey(), 'first_name' => 'Pilot', 'last_name' => 'Reviewer', 'employment_status' => 'active']);

        return $user;
    }

    private function url(): string
    {
        return '/erp/approval-leave-pilot?company_id='.$this->company->getKey().'&version_id='.$this->version->getKey();
    }

    /** @return array<string, mixed> */
    private function input(int $revision = 0): array
    {
        $service = app(ApprovalLeavePilotService::class);
        $binding = $service->preview($this->admin, (int) $this->company->getKey(), (int) $this->version->getKey());

        return ['company_id' => (int) $this->company->getKey(), 'version_id' => (int) $this->version->getKey(), 'revision' => $revision, 'hash' => $service->fingerprint($binding), 'reason' => 'Reviewed company pilot bindings'];
    }

    private function prepared(): ApprovalLeavePilot
    {
        $data = $this->input();

        return app(ApprovalLeavePilotService::class)->prepare($this->admin, $data['company_id'], $data['version_id'], 0, $data['hash'], $data['reason']);
    }

    private function invalid(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected pilot validation failure.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    public function test_guest_is_redirected_from_screen_and_write(): void
    {
        $this->get('/erp/approval-leave-pilot')->assertRedirect('/login');
        $this->post('/erp/approval-leave-pilot/prepare', [])->assertRedirect('/login');
    }

    public function test_unprivileged_employee_cannot_open_preparation(): void
    {
        $this->actingAs($this->reviewer)->get($this->url())->assertForbidden();
    }

    public function test_global_admin_without_company_sees_selector_without_writes(): void
    {
        $this->actingAs($this->admin)->get('/erp/approval-leave-pilot')->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/Approval/LeavePilot/Index')->where('company', null)->where('activationAvailable', false)->where('preview', null));
        $this->assertDatabaseCount('approval_leave_pilots', 0);
    }

    public function test_preview_exposes_summary_without_raw_reviewer_binding_payload(): void
    {
        $this->actingAs($this->admin)->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/Approval/LeavePilot/Index')->where('preview.step_count', 1)->where('preview.reviewer_count', 1)->where('status', 'not_prepared')->missing('preview.reviewer_bindings')->missing('preview.policy'));
        $this->assertDatabaseCount('approval_leave_pilot_events', 0);
    }

    public function test_view_permission_does_not_grant_preparation_write(): void
    {
        $this->reviewer->givePermissionTo('erp.approval-workflows.view');
        $this->actingAs($this->reviewer)->get($this->url())->assertOk();
        $this->actingAs($this->reviewer)->post('/erp/approval-leave-pilot/prepare', $this->input())->assertForbidden();
    }

    public function test_company_employee_cannot_read_or_prepare_foreign_company(): void
    {
        $other = Company::query()->create(['code' => 'PILOT-OTHER', 'name' => 'Foreign', 'status' => 'active']);
        $this->reviewer->givePermissionTo(['erp.approval-workflows.view', 'erp.approval-workflows.manage']);
        $this->actingAs($this->reviewer)->get('/erp/approval-leave-pilot?company_id='.$other->getKey())->assertForbidden();
        $this->actingAs($this->reviewer)->post('/erp/approval-leave-pilot/prepare', [...$this->input(), 'company_id' => $other->getKey()])->assertForbidden();
    }

    public function test_prepare_captures_evidence_without_creating_shared_or_native_effects(): void
    {
        $this->actingAs($this->admin)->post('/erp/approval-leave-pilot/prepare', $this->input())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('approval_leave_pilots', ['company_id' => $this->company->getKey(), 'state' => 'prepared', 'revision' => 1]);
        $this->assertDatabaseCount('approval_leave_pilot_events', 1);
        foreach (['approval_requests', 'approval_active_claims', 'approval_commands', 'employee_leave_requests', 'leave_decision_events', 'attendance_records'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $page) => $page->where('status', 'prepared_current')->where('activationAvailable', false));
    }

    public function test_captured_bindings_include_stable_company_employee_ids(): void
    {
        $pilot = $this->prepared();
        $snapshot = $pilot->getAttribute('binding_snapshot');
        $employee = Employee::query()->where('user_id', $this->reviewer->getKey())->firstOrFail();
        $this->assertSame((int) $this->reviewer->getKey(), $snapshot['reviewer_bindings'][0]['user_id']);
        $this->assertSame([(int) $employee->getKey()], $snapshot['reviewer_bindings'][0]['employee_ids']);
        $this->assertFalse($snapshot['activation_available']);
        app(ApprovalLeavePilotService::class)->verify($pilot);
    }

    public function test_stale_hash_cannot_be_saved_or_adopted(): void
    {
        $this->actingAs($this->admin)->post('/erp/approval-leave-pilot/prepare', [...$this->input(), 'hash' => str_repeat('0', 64)])->assertSessionHasErrors('workflow');
        $this->assertDatabaseCount('approval_leave_pilots', 0);
    }

    public function test_reviewer_membership_loss_between_preview_and_save_blocks_prepare(): void
    {
        $data = $this->input();
        Employee::query()->where('user_id', $this->reviewer->getKey())->update(['employment_status' => 'inactive']);
        $this->actingAs($this->admin)->post('/erp/approval-leave-pilot/prepare', $data)->assertSessionHasErrors('workflow');
        $this->assertDatabaseCount('approval_leave_pilot_events', 0);
    }

    public function test_reviewer_permission_loss_between_preview_and_save_blocks_prepare(): void
    {
        $data = $this->input();
        $this->reviewer->revokePermissionTo('erp.approval-inbox.view');
        $this->actingAs($this->admin)->post('/erp/approval-leave-pilot/prepare', $data)->assertSessionHasErrors('workflow');
        $this->assertDatabaseCount('approval_leave_pilots', 0);
    }

    public function test_optional_reject_permission_change_also_invalidates_reviewed_hash(): void
    {
        $data = $this->input();
        $this->reviewer->revokePermissionTo('erp.leave-requests.reject');
        $this->actingAs($this->admin)->post('/erp/approval-leave-pilot/prepare', $data)->assertSessionHasErrors('workflow');
        $this->assertDatabaseCount('approval_leave_pilots', 0);
    }

    public function test_disabled_workflow_is_not_preparable(): void
    {
        app(ApprovalWorkflowAdministration::class)->toggle($this->admin, (int) $this->company->getKey(), (int) $this->version->getAttribute('definition_id'), 2, false, 'Pause policy');
        $this->invalid(fn () => $this->input());
    }

    public function test_raw_published_policy_tampering_is_rejected(): void
    {
        DB::table('approval_versions')->where('id', $this->version->getKey())->update(['effective_until' => '2026-11-30']);
        $this->invalid(fn () => $this->input());
        $this->assertDatabaseCount('approval_leave_pilots', 0);
    }

    public function test_existing_preparation_is_marked_stale_after_binding_change(): void
    {
        $this->prepared();
        $this->reviewer->revokePermissionTo('erp.leave-requests.reject');
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $page) => $page->where('status', 'stale')->where('pilot.history_verified', true));
        $this->assertDatabaseCount('approval_leave_pilot_events', 1);
    }

    public function test_reprepare_requires_current_revision_and_appends_history(): void
    {
        $this->prepared();
        $this->actingAs($this->admin)->post('/erp/approval-leave-pilot/prepare', $this->input())->assertSessionHasErrors('workflow');
        $this->actingAs($this->admin)->post('/erp/approval-leave-pilot/prepare', $this->input(1))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('approval_leave_pilots', ['revision' => 2, 'state' => 'prepared']);
        $this->assertDatabaseCount('approval_leave_pilot_events', 2);
    }

    public function test_withdraw_remains_possible_after_reviewer_deactivation(): void
    {
        $pilot = $this->prepared();
        Employee::query()->where('user_id', $this->reviewer->getKey())->update(['employment_status' => 'inactive']);
        $this->actingAs($this->admin)->post('/erp/approval-leave-pilot/withdraw', ['company_id' => $this->company->getKey(), 'revision' => 1, 'reason' => 'Reviewer no longer available'])->assertSessionHasNoErrors();
        $pilot->refresh();
        $this->assertSame('withdrawn', $pilot->getAttribute('state'));
        app(ApprovalLeavePilotService::class)->verify($pilot);
        $this->assertDatabaseCount('approval_leave_pilot_events', 2);
    }

    public function test_missing_pilot_event_is_not_recreated_by_reprepare_or_withdraw(): void
    {
        $this->prepared();
        DB::table('approval_leave_pilot_events')->delete();
        $this->actingAs($this->admin)->post('/erp/approval-leave-pilot/prepare', $this->input(1))->assertSessionHasErrors('workflow');
        $this->actingAs($this->admin)->post('/erp/approval-leave-pilot/withdraw', ['company_id' => $this->company->getKey(), 'revision' => 1, 'reason' => 'Attempt withdrawal'])->assertSessionHasErrors('workflow');
        $this->assertDatabaseCount('approval_leave_pilot_events', 0);
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $page) => $page->where('status', 'evidence_invalid'));
    }

    public function test_raw_pilot_header_change_is_detected(): void
    {
        $pilot = $this->prepared();
        DB::table('approval_leave_pilots')->where('id', $pilot->getKey())->update(['state' => 'withdrawn']);
        $this->invalid(fn () => app(ApprovalLeavePilotService::class)->verify($pilot->refresh()));
    }

    public function test_event_payload_tampering_is_detected(): void
    {
        $pilot = $this->prepared();
        DB::table('approval_leave_pilot_events')->update(['reason' => 'Rewritten']);
        $this->invalid(fn () => app(ApprovalLeavePilotService::class)->verify($pilot));
    }

    public function test_event_models_reject_history_edits(): void
    {
        $this->prepared();
        $this->expectException(\LogicException::class);
        ApprovalLeavePilotEvent::query()->firstOrFail()->update(['reason' => 'Edit']);
    }

    public function test_activation_state_is_rejected_by_model_and_http_input(): void
    {
        $this->actingAs($this->admin)->post('/erp/approval-leave-pilot/prepare', [...$this->input(), 'enabled' => true])->assertSessionHasErrors('workflow');
        $pilot = $this->prepared();
        $this->expectException(\LogicException::class);
        $pilot->update(['state' => 'enabled']);
    }

    public function test_outer_transaction_failure_rolls_back_preparation_and_evidence(): void
    {
        try {
            DB::transaction(function (): void {
                $this->prepared();
                throw new \LogicException('Rollback pilot');
            });
        } catch (\LogicException $exception) {
            $this->assertSame('Rollback pilot', $exception->getMessage());
        }
        $this->assertDatabaseCount('approval_leave_pilots', 0);
        $this->assertDatabaseCount('approval_leave_pilot_events', 0);
    }

    public function test_foreign_version_cannot_be_bound_to_selected_company(): void
    {
        $foreign = Company::query()->create(['code' => 'PILOT-SECOND', 'name' => 'Other company', 'status' => 'active']);
        $data = [...$this->input(), 'company_id' => $foreign->getKey()];
        $this->actingAs($this->admin)->post('/erp/approval-leave-pilot/prepare', $data)->assertNotFound();
        $this->assertDatabaseCount('approval_leave_pilots', 0);
    }
}
