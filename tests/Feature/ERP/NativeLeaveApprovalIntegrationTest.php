<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\Approval\ApprovalLeaveActivationEvent;
use App\Models\Approval\ApprovalLeaveEffect;
use App\Models\Approval\ApprovalLeavePilot;
use App\Models\Approval\ApprovalRequest;
use App\Models\Approval\ApprovalVersion;
use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalLeavePilotService;
use App\Services\ERP\Approval\ApprovalRequestEngine;
use App\Services\ERP\Approval\ApprovalWorkflowAdministration;
use App\Services\ERP\Approval\Leave\LeaveApprovalActivation;
use App\Services\Leave\LeaveAttendanceReconciler;
use App\Services\Leave\NativeLeaveWorkflow;
use Database\Seeders\ApprovalWorkflowPermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class NativeLeaveApprovalIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Employee $employee;

    private LeaveType $type;

    private User $maker;

    private User $reviewer;

    private ApprovalVersion $version;

    private ApprovalLeavePilot $pilot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ApprovalWorkflowPermissionSeeder::class);
        foreach (['view', 'create', 'approve', 'reject', 'cancel'] as $permission) {
            Permission::findOrCreate('erp.leave-requests.'.$permission, 'web');
        }
        Role::findOrCreate('super-admin', 'web');
        $this->maker = User::factory()->create();
        $this->maker->assignRole('super-admin');
        $this->company = Company::query()->create(['code' => 'LV-B2', 'name' => 'Live leave pilot', 'status' => 'active', 'currency_code' => 'BDT', 'timezone' => 'Asia/Dhaka']);
        $this->employee = Employee::query()->create(['company_id' => $this->company->getKey(), 'employee_number' => 'LV-B2-W', 'first_name' => 'Worker', 'last_name' => 'One', 'employment_status' => 'active']);
        $this->type = LeaveType::query()->create(['company_id' => $this->company->getKey(), 'name' => 'Annual', 'code' => 'ANNUAL', 'annual_allowance' => '20.00', 'allow_half_day' => true, 'requires_attachment' => false, 'exclude_weekly_off' => false, 'exclude_holidays' => false, 'status' => 'active']);
        $this->reviewer = $this->reviewer('R1');
        $this->reviewer->givePermissionTo(['erp.approval-workflows.view', 'erp.approval-workflows.publish']);
        Storage::fake('local');
        Storage::fake('public');
    }

    private function reviewer(string $number): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['erp.leave-requests.view', 'erp.leave-requests.create', 'erp.leave-requests.approve', 'erp.leave-requests.reject', 'erp.leave-requests.cancel', 'erp.approval-inbox.view']);
        Employee::query()->create(['company_id' => $this->company->getKey(), 'user_id' => $user->getKey(), 'employee_number' => 'LV-B2-'.$number, 'first_name' => 'Review', 'last_name' => $number, 'employment_status' => 'active']);

        return $user;
    }

    /** @param list<array{name: string, user_ids: list<int>}>|null $steps */
    private function prepare(?array $steps = null): void
    {
        $admin = app(ApprovalWorkflowAdministration::class);
        $this->version = $admin->save($this->maker, (int) $this->company->getKey(), ['code' => 'leave', 'name' => 'Native leave review', 'enabled' => true, 'revision' => null, 'version_id' => null,
            'effective_from' => '2026-01-01', 'effective_until' => '2026-12-31', 'min_days' => '0.00', 'max_days' => '9999.99', 'department_ids' => [],
            'steps' => $steps ?? [['name' => 'Review', 'user_ids' => [(int) $this->reviewer->getKey()]]], 'reason' => 'Pilot policy']);
        $admin->publish($this->maker, (int) $this->company->getKey(), (int) $this->version->getAttribute('definition_id'), (int) $this->version->getKey(), 1, (string) $this->version->getAttribute('payload_hash'), 'Reviewed policy');
        $service = app(ApprovalLeavePilotService::class);
        $binding = $service->preview($this->maker, (int) $this->company->getKey(), (int) $this->version->getKey());
        $this->pilot = $service->prepare($this->maker, (int) $this->company->getKey(), (int) $this->version->getKey(), 0, $service->fingerprint($binding), 'Reviewed reviewer bindings');
    }

    private function activate(): ApprovalLeaveActivationEvent
    {
        return app(LeaveApprovalActivation::class)->enable($this->reviewer, (int) $this->company->getKey(), 0, 1, (string) $this->pilot->getAttribute('binding_hash'), 'Independent pilot activation');
    }

    /** @return array<string, mixed> */
    private function data(string $date = '2026-10-01'): array
    {
        return ['employee_id' => $this->employee->getKey(), 'leave_type_id' => $this->type->getKey(), 'start_date' => $date, 'end_date' => $date, 'duration_type' => 'full_day', 'half_day_period' => null, 'reason' => 'PRIVATE-LEAVE-REASON'];
    }

    private function leave(string $date = '2026-10-01'): EmployeeLeaveRequest
    {
        return app(NativeLeaveWorkflow::class)->create($this->maker, $this->data($date));
    }

    /** @return array<string, mixed> */
    private function submit(EmployeeLeaveRequest $row): array
    {
        return app(ApprovalRequestEngine::class)->submit($this->maker, (int) $this->company->getKey(), 'hrm.leave_request', (int) $row->getKey(), 1, 'native-submit-key-0001');
    }

    /** @param array<string, mixed> $request @return array<string, mixed> */
    private function decide(array $request, string $action = 'approve', ?string $reason = null, ?User $actor = null): array
    {
        return app(ApprovalRequestEngine::class)->act($actor ?? $this->reviewer, (int) $this->company->getKey(), $request['request_id'], $request['revision'], $action, 'native-'.$action.'-key-'.$request['revision'], $reason);
    }

    private function invalid(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected leave validation failure.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    public function test_default_install_keeps_native_leave_working_without_activation(): void
    {
        $row = $this->leave();
        $this->assertNull($row->getAttribute('approval_activation_id'));
        app(NativeLeaveWorkflow::class)->decide($this->reviewer, (int) $row->getKey(), 1, 'approve');
        $this->assertDatabaseCount('approval_requests', 0);
    }

    public function test_preparer_cannot_activate_even_as_super_admin(): void
    {
        $this->prepare();
        $this->expectException(AuthorizationException::class);
        app(LeaveApprovalActivation::class)->enable($this->maker, (int) $this->company->getKey(), 0, 1, (string) $this->pilot->getAttribute('binding_hash'), 'Self activation');
    }

    public function test_activation_requires_publish_permission_and_company_membership(): void
    {
        $this->prepare();
        $actor = $this->reviewer('R2');
        $actor->givePermissionTo('erp.approval-workflows.view');
        $this->actingAs($actor)->post('/erp/approval-leave-pilot/activate', ['company_id' => $this->company->getKey(), 'revision' => 0, 'pilot_revision' => 1, 'hash' => $this->pilot->getAttribute('binding_hash'), 'reason' => 'Attempt'])->assertForbidden();
    }

    public function test_activation_rechecks_preparation_and_stale_revision(): void
    {
        $this->prepare();
        $this->invalid(fn () => app(LeaveApprovalActivation::class)->enable($this->reviewer, (int) $this->company->getKey(), 99, 1, (string) $this->pilot->getAttribute('binding_hash'), 'Stale'));
        $this->reviewer->revokePermissionTo('erp.leave-requests.reject');
        $this->invalid(fn () => $this->activate());
        $this->assertDatabaseCount('approval_leave_activation_events', 0);
    }

    public function test_pending_unmanaged_leave_blocks_activation_without_adoption(): void
    {
        $this->leave();
        $this->prepare();
        $this->invalid(fn () => $this->activate());
        $this->assertDatabaseCount('approval_leave_activation_events', 0);
    }

    public function test_activation_marks_new_leave_and_does_not_submit_it_implicitly(): void
    {
        $this->prepare();
        $event = $this->activate();
        $row = $this->leave();
        $this->assertSame((int) $event->getKey(), (int) $row->getAttribute('approval_activation_id'));
        $this->assertSame('pending', $row->getAttribute('status'));
        $this->assertDatabaseCount('approval_requests', 0);
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'pending_days' => 1]);
    }

    public function test_marked_leave_cannot_use_native_approval_before_shared_submission(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $this->invalid(fn () => app(NativeLeaveWorkflow::class)->decide($this->reviewer, (int) $row->getKey(), 1, 'approve'));
        $this->assertSame('pending', $row->refresh()->getAttribute('status'));
    }

    public function test_submission_captures_real_source_and_links_original_creation_event(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $result = $this->submit($row);
        $this->assertSame('pending', $result['state']);
        $this->assertDatabaseCount('approval_leave_effects', 1);
        $this->assertDatabaseHas('approval_leave_effects', ['request_id' => $result['request_id'], 'action' => 'submit', 'leave_request_id' => $row->getKey()]);
        $stored = ApprovalRequest::query()->findOrFail($result['request_id']);
        $this->assertStringNotContainsString('PRIVATE-LEAVE-REASON', json_encode($stored->getAttribute('policy_snapshot'), JSON_THROW_ON_ERROR));
    }

    public function test_final_approval_commits_native_balance_attendance_and_shared_evidence(): void
    {
        $this->prepare();
        $this->activate();
        $record = AttendanceRecord::query()->create(['company_id' => $this->company->getKey(), 'employee_id' => $this->employee->getKey(), 'attendance_date' => '2026-10-01', 'attendance_status' => 'absent', 'source' => 'finalizer']);
        $row = $this->leave();
        $result = $this->decide($this->submit($row));
        $this->assertSame('approved', $result['state']);
        $this->assertSame('approved', $row->refresh()->getAttribute('status'));
        $this->assertSame('leave', $record->refresh()->getAttribute('attendance_status'));
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'used_days' => 1, 'pending_days' => 0]);
        $this->assertDatabaseCount('approval_leave_effects', 2);
        $this->assertDatabaseCount('approval_active_claims', 0);
    }

    public function test_intermediate_approval_has_no_native_decision_or_balance_effect(): void
    {
        $second = $this->reviewer('R2');
        $this->prepare([['name' => 'First', 'user_ids' => [(int) $this->reviewer->getKey()]], ['name' => 'Final', 'user_ids' => [(int) $second->getKey()]]]);
        $this->activate();
        $row = $this->leave();
        $first = $this->decide($this->submit($row));
        $this->assertSame('pending', $first['state']);
        $this->assertNull($first['native_action']);
        $this->assertSame(1, $row->refresh()->getAttribute('state_revision'));
        $this->assertDatabaseCount('approval_leave_effects', 1);
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'pending_days' => 1, 'used_days' => 0]);
        $this->assertSame('approved', $this->decide($first, 'approve', null, $second)['state']);
    }

    public function test_rejection_preserves_exact_shared_reason_in_native_leave(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $this->decide($this->submit($row), 'reject', 'Independent review rejected');
        $this->assertSame('rejected', $row->refresh()->getAttribute('status'));
        $this->assertSame('Independent review rejected', $row->getAttribute('rejection_reason'));
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'pending_days' => 0, 'used_days' => 0]);
    }

    public function test_maker_can_cancel_pending_shared_leave_and_release_reservation(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $this->decide($this->submit($row), 'cancel', 'Maker withdraws pending leave', $this->maker);
        $this->assertSame('cancelled', $row->refresh()->getAttribute('status'));
        $this->assertSame('Maker withdraws pending leave', $row->getAttribute('cancellation_reason'));
        $this->assertDatabaseCount('approval_active_claims', 0);
    }

    public function test_nonmaker_cannot_cancel_pending_shared_leave(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $request = $this->submit($row);
        $this->expectException(AuthorizationException::class);
        $this->decide($request, 'cancel', 'Not maker');
    }

    public function test_super_admin_maker_cannot_decide_own_shared_review(): void
    {
        $this->prepare();
        $this->activate();
        $request = $this->submit($this->leave());
        $this->expectException(AuthorizationException::class);
        $this->decide($request, 'approve', null, $this->maker);
    }

    public function test_employee_is_excluded_from_own_review_without_substitution(): void
    {
        $this->prepare();
        $this->activate();
        $employee = Employee::query()->where('user_id', $this->reviewer->getKey())->firstOrFail();
        $row = app(NativeLeaveWorkflow::class)->create($this->maker, [...$this->data(), 'employee_id' => $employee->getKey()]);
        $this->invalid(fn () => $this->submit($row));
        $this->assertDatabaseCount('approval_requests', 0);
    }

    public function test_submission_retry_after_terminal_approval_replays_original_result(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $submitted = $this->submit($row);
        $this->decide($submitted);
        $this->assertSame($submitted, $this->submit($row));
        $this->assertDatabaseCount('approval_commands', 2);
        $this->assertDatabaseCount('approval_leave_effects', 2);
    }

    public function test_decision_retry_replays_without_duplicate_native_event(): void
    {
        $this->prepare();
        $this->activate();
        $request = $this->submit($this->leave());
        $approved = $this->decide($request);
        $this->assertSame($approved, $this->decide($request));
        $this->assertDatabaseCount('leave_decision_events', 2);
        $this->assertDatabaseCount('approval_leave_effects', 2);
    }

    public function test_replay_survives_pause_and_review_permission_loss_with_view_access(): void
    {
        $this->prepare();
        $this->activate();
        $request = $this->submit($this->leave());
        $approved = $this->decide($request);
        app(LeaveApprovalActivation::class)->disable($this->reviewer, (int) $this->company->getKey(), 1, 'Pause new requests');
        $this->reviewer->revokePermissionTo(['erp.leave-requests.approve', 'erp.leave-requests.reject']);
        $this->assertSame($approved, $this->decide($request));
    }

    public function test_view_permission_loss_blocks_replay(): void
    {
        $this->prepare();
        $this->activate();
        $request = $this->submit($this->leave());
        $this->decide($request);
        $this->reviewer->revokePermissionTo('erp.leave-requests.view');
        $this->expectException(AuthorizationException::class);
        $this->decide($request);
    }

    public function test_missing_effect_is_not_repaired_by_retry(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $this->submit($row);
        DB::table('approval_leave_effects')->delete();
        $this->invalid(fn () => $this->submit($row));
        $this->assertDatabaseCount('approval_leave_effects', 0);
    }

    public function test_corrupt_effect_blocks_decision_without_reposting(): void
    {
        $this->prepare();
        $this->activate();
        $request = $this->submit($this->leave());
        DB::table('approval_leave_effects')->update(['command_hash' => str_repeat('0', 64)]);
        $this->invalid(fn () => $this->decide($request));
        $this->assertDatabaseCount('approval_commands', 1);
    }

    public function test_missing_activation_head_blocks_new_leave_and_existing_retry(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $this->submit($row);
        DB::table('approval_leave_activation_heads')->delete();
        $this->invalid(fn () => $this->leave('2026-10-02'));
        $this->invalid(fn () => $this->submit($row));
        $this->assertDatabaseCount('employee_leave_requests', 1);
    }

    public function test_attendance_failure_rolls_back_step_native_balance_and_links(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $request = $this->submit($row);
        $this->mock(LeaveAttendanceReconciler::class, function ($mock): void {
            $mock->shouldReceive('reconcile')->once()->andThrow(new \RuntimeException('Atomic attendance failure'));
        });
        try {
            $this->decide($request);
            $this->fail('Expected attendance failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Atomic attendance failure', $exception->getMessage());
        }
        $this->assertSame('pending', $row->refresh()->getAttribute('status'));
        $this->assertDatabaseHas('approval_request_steps', ['request_id' => $request['request_id'], 'state' => 'pending', 'revision' => 1]);
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'pending_days' => 1, 'used_days' => 0]);
        $this->assertDatabaseCount('approval_commands', 1);
        $this->assertDatabaseCount('approval_leave_effects', 1);
        $this->app->forgetInstance(LeaveAttendanceReconciler::class);
        $this->assertSame('approved', $this->decide($request)['state']);
    }

    public function test_pausing_does_not_allow_native_bypass_for_marked_leave(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        app(LeaveApprovalActivation::class)->disable($this->reviewer, (int) $this->company->getKey(), 1, 'Pause enrollment');
        $this->invalid(fn () => app(NativeLeaveWorkflow::class)->decide($this->reviewer, (int) $row->getKey(), 1, 'approve'));
        $this->invalid(fn () => $this->submit($row));
        $this->assertNull($this->leave('2026-10-02')->getAttribute('approval_activation_id'));
    }

    public function test_captured_request_can_finish_after_new_enrollment_is_paused(): void
    {
        $this->prepare();
        $this->activate();
        $request = $this->submit($this->leave());
        app(LeaveApprovalActivation::class)->disable($this->reviewer, (int) $this->company->getKey(), 1, 'Pause enrollment');
        $this->assertSame('approved', $this->decide($request)['state']);
    }

    public function test_changed_reviewer_binding_blocks_new_decision_but_maker_can_cancel(): void
    {
        $this->prepare();
        $this->activate();
        $request = $this->submit($this->leave());
        $this->reviewer->revokePermissionTo('erp.approval-inbox.view');
        $this->invalid(fn () => $this->decide($request));
        $this->assertSame('cancelled', $this->decide($request, 'cancel', 'Reviewer unavailable', $this->maker)['state']);
    }

    public function test_source_employee_binding_change_blocks_new_review(): void
    {
        $this->prepare();
        $this->activate();
        $request = $this->submit($this->leave());
        $newUser = User::factory()->create();
        $this->employee->update(['user_id' => $newUser->getKey()]);
        $this->invalid(fn () => $this->decide($request));
        $this->assertDatabaseCount('approval_leave_effects', 1);
    }

    public function test_native_source_tampering_blocks_replay(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $this->submit($row);
        DB::table('employee_leave_requests')->where('id', $row->getKey())->update(['approval_activation_id' => null]);
        $this->invalid(fn () => $this->submit($row));
    }

    public function test_wrong_business_date_cannot_resolve_a_different_or_missing_policy(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave('2027-01-02');
        $this->invalid(fn () => $this->submit($row));
        $this->assertDatabaseCount('approval_requests', 0);
    }

    public function test_shared_approved_leave_cannot_be_cancelled_through_legacy_endpoint(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $this->decide($this->submit($row));
        $this->invalid(fn () => app(NativeLeaveWorkflow::class)->decide($this->maker, (int) $row->getKey(), 2, 'cancel', 'Unsafe legacy cancel'));
        $this->assertSame('approved', $row->refresh()->getAttribute('status'));
    }

    public function test_native_detail_and_inbox_offer_integrated_links_and_hide_legacy_actions(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $this->actingAs($this->maker)->get('/erp/leave/requests/'.$row->getKey())->assertInertia(fn (Assert $page) => $page->where('integration.required', true)->where('integration.can_submit', true)->where('canApprove', false)->missing('leaveRequest.approval_activation_id'));
        $result = $this->submit($row);
        $this->actingAs($this->reviewer)->get('/erp/approvals/'.$result['request_id'].'?company_id='.$this->company->getKey())->assertOk()->assertInertia(fn (Assert $page) => $page->where('canApprove', true));
    }

    public function test_http_submission_replays_and_rejects_forged_fields(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $url = '/erp/leave/requests/'.$row->getKey().'/submit-shared';
        $data = ['content_revision' => 1, 'key' => 'native-http-submit-0001'];
        $this->actingAs($this->maker)->post($url, [...$data, 'actor_id' => $this->reviewer->getKey()])->assertSessionHasErrors('workflow');
        $this->actingAs($this->maker)->post($url, $data)->assertSessionHasNoErrors();
        $this->actingAs($this->maker)->post($url, $data)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('approval_leave_effects', 1);
    }

    public function test_foreign_company_staff_cannot_submit_or_view_native_source(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $user = User::factory()->create();
        $user->givePermissionTo(['erp.leave-requests.view', 'erp.leave-requests.create']);
        $foreign = Company::query()->create(['code' => 'LV-B2-F', 'name' => 'Foreign', 'status' => 'active']);
        Employee::query()->create(['company_id' => $foreign->getKey(), 'user_id' => $user->getKey(), 'employee_number' => 'LV-B2-F', 'first_name' => 'Foreign', 'last_name' => 'User', 'employment_status' => 'active']);
        $this->actingAs($user)->post('/erp/leave/requests/'.$row->getKey().'/submit-shared', ['content_revision' => 1, 'key' => 'foreign-submit-key-0001'])->assertForbidden();
    }

    public function test_effects_and_activation_events_are_append_only(): void
    {
        $this->prepare();
        $event = $this->activate();
        try {
            $event->update(['reason' => 'Rewrite']);
            $this->fail('Expected activation guard.');
        } catch (\LogicException) {
            $this->assertDatabaseCount('approval_leave_activation_events', 1);
        }
        $this->submit($this->leave());
        $this->expectException(\LogicException::class);
        ApprovalLeaveEffect::query()->firstOrFail()->delete();
    }

    public function test_no_notification_or_accounting_writes_are_added_by_submission_or_review(): void
    {
        $this->prepare();
        $this->activate();
        $this->decide($this->submit($this->leave()));
        $this->assertDatabaseCount('business_notification_deliveries', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_unsubmitted_marked_leave_can_be_cancelled_after_pause_without_bypass(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        app(LeaveApprovalActivation::class)->disable($this->reviewer, (int) $this->company->getKey(), 1, 'Pause enrollment');
        $cancelled = app(NativeLeaveWorkflow::class)->decide($this->maker, (int) $row->getKey(), 1, 'cancel', 'Withdraw before shared submission');
        $this->assertSame('cancelled', $cancelled->getAttribute('status'));
        $this->assertDatabaseCount('approval_requests', 0);
    }

    public function test_direct_shared_callback_cannot_skip_the_engine_review_step(): void
    {
        $this->prepare();
        $this->activate();
        $row = $this->leave();
        $request = $this->submit($row);
        $this->expectException(AuthorizationException::class);
        app(NativeLeaveWorkflow::class)->decideShared($this->reviewer, (int) $row->getKey(), 1, 'approve', null, $request['request_id']);
    }

    public function test_unmarked_legacy_source_cannot_be_submitted_into_active_pilot(): void
    {
        $this->prepare();
        $this->activate();
        $row = EmployeeLeaveRequest::query()->create([...$this->data(), 'company_id' => $this->company->getKey(), 'total_days' => '1.00', 'status' => 'pending']);
        $this->invalid(fn () => $this->submit($row));
        $this->assertDatabaseCount('approval_requests', 0);
    }

    public function test_half_day_approval_preserves_exact_half_day_balance(): void
    {
        $this->prepare();
        $this->activate();
        $row = app(NativeLeaveWorkflow::class)->create($this->maker, [...$this->data(), 'duration_type' => 'half_day', 'half_day_period' => 'first_half']);
        $this->decide($this->submit($row));
        $this->assertSame('0.50', $row->refresh()->getAttribute('total_days'));
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'used_days' => 0.5, 'pending_days' => 0]);
    }
}
