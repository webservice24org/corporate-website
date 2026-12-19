<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\AttendanceRecord;
use App\Models\AttendanceShift;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLeaveRequest;
use App\Models\EmployeeShiftAssignment;
use App\Models\LeaveDecisionEvent;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\Attendance\AttendanceDayFinalizer;
use App\Services\Leave\LeaveAttendanceReconciler;
use App\Services\Leave\LeaveBalanceService;
use App\Services\Leave\NativeLeaveWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class NativeLeaveHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Employee $employee;

    private LeaveType $type;

    private User $maker;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['erp.leave-requests.view', 'erp.leave-requests.create', 'erp.leave-requests.approve', 'erp.leave-requests.reject', 'erp.leave-requests.cancel', 'erp.leave-balances.view', 'erp.leave-balances.adjust'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        Role::findOrCreate('super-admin', 'web');
        $this->maker = User::factory()->create();
        $this->maker->assignRole('super-admin');
        $this->company = Company::query()->create(['code' => 'LEAVE-A', 'name' => 'Leave A', 'status' => 'active', 'currency_code' => 'BDT', 'timezone' => 'Asia/Dhaka']);
        $this->employee = Employee::query()->create(['company_id' => $this->company->getKey(), 'employee_number' => 'LV-001', 'first_name' => 'Employee', 'last_name' => 'One', 'employment_status' => 'active', 'national_id' => 'PRIVATE-ID']);
        $this->type = LeaveType::query()->create(['company_id' => $this->company->getKey(), 'name' => 'Annual', 'code' => 'AN', 'annual_allowance' => '20.00', 'allow_half_day' => true, 'exclude_weekly_off' => false, 'exclude_holidays' => false, 'status' => 'active']);
        $this->reviewer = User::factory()->create();
        $this->reviewer->givePermissionTo(['erp.leave-requests.view', 'erp.leave-requests.create', 'erp.leave-requests.approve', 'erp.leave-requests.reject', 'erp.leave-requests.cancel', 'erp.leave-balances.view', 'erp.leave-balances.adjust']);
        Employee::query()->create(['company_id' => $this->company->getKey(), 'user_id' => $this->reviewer->getKey(), 'employee_number' => 'LV-REVIEW', 'first_name' => 'Reviewer', 'last_name' => 'Two', 'employment_status' => 'active']);
        Storage::fake('local');
        Storage::fake('public');
    }

    /** @return array<string, mixed> */
    private function data(string $date = '2026-10-01'): array
    {
        return ['employee_id' => $this->employee->getKey(), 'leave_type_id' => $this->type->getKey(), 'start_date' => $date, 'end_date' => $date, 'duration_type' => 'full_day', 'half_day_period' => null, 'reason' => 'Leave request'];
    }

    private function draft(): EmployeeLeaveRequest
    {
        return app(NativeLeaveWorkflow::class)->create($this->maker, $this->data());
    }

    private function approve(EmployeeLeaveRequest $row): EmployeeLeaveRequest
    {
        return app(NativeLeaveWorkflow::class)->decide($this->reviewer, (int) $row->getKey(), (int) $row->getAttribute('state_revision'), 'approve');
    }

    /** @param array<string, mixed> $extra */
    private function attendance(array $extra = []): AttendanceRecord
    {
        return AttendanceRecord::query()->create([...['company_id' => $this->company->getKey(), 'employee_id' => $this->employee->getKey(), 'attendance_date' => '2026-10-01', 'attendance_status' => 'absent', 'source' => 'finalizer', 'is_manual' => false, 'punch_count' => 0], ...$extra]);
    }

    public function test_creation_records_real_maker_and_independent_content_state_revisions(): void
    {
        $row = $this->draft();
        $this->assertSame((int) $this->maker->getKey(), (int) $row->getAttribute('created_by'));
        $this->assertSame(1, $row->getAttribute('content_revision'));
        $this->assertSame(1, $row->getAttribute('state_revision'));
        $this->assertDatabaseHas('leave_decision_events', ['leave_request_id' => $row->getKey(), 'action' => 'create']);
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'pending_days' => 1]);
    }

    public function test_approval_moves_reserved_balance_and_attendance_atomically(): void
    {
        $attendance = $this->attendance();
        $row = $this->approve($this->draft());
        $this->assertSame('approved', $row->getAttribute('status'));
        $this->assertSame(2, $row->getAttribute('state_revision'));
        $this->assertSame(1, $row->getAttribute('content_revision'));
        $this->assertSame('leave', $attendance->refresh()->getAttribute('attendance_status'));
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'used_days' => 1, 'pending_days' => 0]);
    }

    public function test_maker_cannot_self_approve_even_as_super_admin(): void
    {
        $row = $this->draft();
        $this->expectException(AuthorizationException::class);
        app(NativeLeaveWorkflow::class)->decide($this->maker, (int) $row->getKey(), 1, 'approve');
    }

    public function test_employee_cannot_approve_own_leave_created_by_hr(): void
    {
        $employee = Employee::query()->where('user_id', $this->reviewer->getKey())->firstOrFail();
        $row = app(NativeLeaveWorkflow::class)->create($this->maker, [...$this->data(), 'employee_id' => $employee->getKey()]);
        $this->expectException(AuthorizationException::class);
        $this->approve($row);
    }

    public function test_stale_action_does_not_repeat_decision(): void
    {
        $row = $this->draft();
        $this->approve($row);
        $this->expectException(ValidationException::class);
        app(NativeLeaveWorkflow::class)->decide($this->reviewer, (int) $row->getKey(), 1, 'reject', 'Stale');
    }

    public function test_overlapping_request_is_rejected_before_balance_or_evidence_changes(): void
    {
        $this->draft();
        try {
            $this->draft();
            $this->fail('Expected overlap.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('employee_leave_requests', 1);
        }
        $this->assertDatabaseCount('leave_decision_events', 1);
    }

    public function test_reservations_prevent_insufficient_balance_submission(): void
    {
        $this->type->update(['annual_allowance' => '1.00']);
        $this->draft();
        $this->expectException(ValidationException::class);
        app(NativeLeaveWorkflow::class)->create($this->maker, $this->data('2026-10-02'));
    }

    public function test_half_day_remains_exact_half_a_day(): void
    {
        $row = app(NativeLeaveWorkflow::class)->create($this->maker, [...$this->data(), 'duration_type' => 'half_day', 'half_day_period' => 'first_half']);
        $this->assertSame('0.50', $row->getAttribute('total_days'));
    }

    public function test_cross_year_leave_requires_separate_requests(): void
    {
        $this->expectException(ValidationException::class);
        app(NativeLeaveWorkflow::class)->create($this->maker, [...$this->data('2026-12-31'), 'end_date' => '2027-01-01']);
    }

    public function test_manual_attendance_is_preserved(): void
    {
        $record = $this->attendance(['is_manual' => true]);
        $before = $record->refresh()->getRawOriginal();
        $this->approve($this->draft());
        $this->assertSame($before, $record->refresh()->getRawOriginal());
    }

    public function test_biometric_evidence_is_preserved(): void
    {
        $record = $this->attendance(['punch_count' => 1, 'check_in_at' => '2026-10-01 03:00:00']);
        $before = $record->refresh()->getRawOriginal();
        $this->approve($this->draft());
        $this->assertSame($before, $record->refresh()->getRawOriginal());
    }

    public function test_rejection_releases_pending_balance(): void
    {
        $row = $this->draft();
        app(NativeLeaveWorkflow::class)->decide($this->reviewer, (int) $row->getKey(), 1, 'reject', 'Not eligible');
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'pending_days' => 0, 'used_days' => 0]);
    }

    public function test_cancellation_releases_used_balance_and_targets_only_the_employee(): void
    {
        $this->attendance();
        $row = $this->approve($this->draft());
        $other = Employee::query()->where('user_id', $this->reviewer->getKey())->firstOrFail();
        $record = AttendanceRecord::query()->create(['company_id' => $this->company->getKey(), 'employee_id' => $other->getKey(), 'attendance_date' => '2026-10-01', 'attendance_status' => 'absent', 'source' => 'finalizer']);
        $before = $record->refresh()->getRawOriginal();
        $cancelled = app(NativeLeaveWorkflow::class)->decide($this->maker, (int) $row->getKey(), 2, 'cancel', 'Withdrawn');
        $this->assertSame('cancelled', $cancelled->getAttribute('status'));
        $this->assertSame($before, $record->refresh()->getRawOriginal());
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'pending_days' => 0, 'used_days' => 0]);
        $this->assertDatabaseHas('attendance_finalization_runs', ['employees_checked' => 1]);
    }

    public function test_finalizer_failure_rolls_back_cancel_balance_and_attendance(): void
    {
        $record = $this->attendance();
        $row = $this->approve($this->draft());
        $this->mock(AttendanceDayFinalizer::class, function ($mock): void {
            $mock->shouldReceive('finalizeEmployee')->once()->andThrow(new \RuntimeException('Finalizer failure'));
        });
        try {
            app(NativeLeaveWorkflow::class)->decide($this->maker, (int) $row->getKey(), 2, 'cancel', 'Withdrawn');
            $this->fail('Expected finalizer error.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Finalizer failure', $exception->getMessage());
        }
        $this->assertSame('approved', $row->refresh()->getAttribute('status'));
        $this->assertSame('leave', $record->refresh()->getAttribute('attendance_status'));
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'used_days' => 1]);
        $this->assertDatabaseCount('leave_decision_events', 2);
    }

    public function test_future_cancellation_explicitly_defers_finalization(): void
    {
        $row = app(NativeLeaveWorkflow::class)->create($this->maker, $this->data('2099-10-01'));
        $record = $this->attendance(['attendance_date' => '2099-10-01']);
        $row = $this->approve($row);
        $this->mock(AttendanceDayFinalizer::class, function ($mock): void {
            $mock->shouldNotReceive('finalizeEmployee');
        });
        $cancelled = app(NativeLeaveWorkflow::class)->decide($this->maker, (int) $row->getKey(), 2, 'cancel', 'Withdrawn');
        $this->assertSame('cancelled', $cancelled->getAttribute('status'));
        $this->assertDatabaseMissing('attendance_records', ['id' => $record->getKey()]);
    }

    public function test_legacy_unknown_maker_is_not_invented_or_approved(): void
    {
        $row = EmployeeLeaveRequest::query()->create([...$this->data(), 'company_id' => $this->company->getKey(), 'total_days' => '1.00', 'status' => 'pending']);
        $this->expectException(ValidationException::class);
        $this->approve($row->refresh());
    }

    public function test_legacy_pending_request_can_be_cancelled_without_fake_maker(): void
    {
        $row = EmployeeLeaveRequest::query()->create([...$this->data(), 'company_id' => $this->company->getKey(), 'total_days' => '1.00', 'status' => 'pending']);
        app(NativeLeaveWorkflow::class)->decide($this->maker, (int) $row->getKey(), 1, 'cancel', 'Withdraw legacy');
        $this->assertNull($row->refresh()->getAttribute('created_by'));
        $this->assertDatabaseHas('leave_decision_events', ['state_revision' => 2, 'action' => 'cancel']);
    }

    public function test_missing_new_request_history_is_not_rebuilt(): void
    {
        $row = $this->draft();
        DB::table('leave_decision_events')->delete();
        $this->expectException(ValidationException::class);
        $this->approve($row);
    }

    public function test_content_tampering_blocks_decision(): void
    {
        $row = $this->draft();
        DB::table('employee_leave_requests')->where('id', $row->getKey())->update(['reason' => 'Changed without revision']);
        $this->expectException(ValidationException::class);
        $this->approve($row);
    }

    public function test_new_attachment_is_private_and_download_requires_company_permission(): void
    {
        $row = app(NativeLeaveWorkflow::class)->create($this->maker, $this->data(), UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'));
        Storage::disk('local')->assertExists($row->getAttribute('attachment'));
        Storage::disk('public')->assertMissing($row->getAttribute('attachment'));
        $this->actingAs($this->reviewer)->get('/erp/leave/requests/'.$row->getKey().'/attachment')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertContains($this->get('/storage/'.$row->getAttribute('attachment'))->status(), [403, 404]);
    }

    public function test_changed_attachment_bytes_block_approval(): void
    {
        $row = app(NativeLeaveWorkflow::class)->create($this->maker, $this->data(), UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'));
        Storage::disk('local')->put($row->getAttribute('attachment'), 'tampered');
        $this->expectException(ValidationException::class);
        $this->approve($row);
    }

    public function test_forged_maker_or_status_input_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        app(NativeLeaveWorkflow::class)->create($this->maker, [...$this->data(), 'created_by' => $this->reviewer->getKey(), 'status' => 'approved']);
    }

    public function test_outer_rollback_reverts_source_balance_and_history(): void
    {
        try {
            DB::transaction(function (): void {
                $this->draft();
                throw new \LogicException('Rollback');
            });
        } catch (\LogicException $exception) {
            $this->assertSame('Rollback', $exception->getMessage());
        }
        $this->assertDatabaseCount('employee_leave_requests', 0);
        $this->assertDatabaseCount('leave_decision_events', 0);
        $this->assertDatabaseCount('employee_leave_balances', 0);
    }

    public function test_foreign_employee_and_request_cannot_be_read_or_decided_with_permission_alone(): void
    {
        $foreign = Company::query()->create(['code' => 'LV-B', 'name' => 'Foreign', 'status' => 'active', 'currency_code' => 'BDT']);
        $employee = Employee::query()->create(['company_id' => $foreign->getKey(), 'employee_number' => 'LV-FOREIGN', 'first_name' => 'Foreign', 'last_name' => 'Person', 'employment_status' => 'active']);
        $type = LeaveType::query()->create(['company_id' => $foreign->getKey(), 'name' => 'Foreign leave', 'code' => 'F', 'annual_allowance' => '20.00', 'exclude_weekly_off' => false, 'exclude_holidays' => false, 'status' => 'active']);
        $row = app(NativeLeaveWorkflow::class)->create($this->maker, [...$this->data(), 'employee_id' => $employee->getKey(), 'leave_type_id' => $type->getKey()]);
        $this->actingAs($this->reviewer)->get('/erp/leave/requests/'.$row->getKey())->assertForbidden();
        $this->actingAs($this->reviewer)->post('/erp/leave/requests/'.$row->getKey().'/approve', ['state_revision' => 1])->assertForbidden();
        $this->actingAs($this->reviewer)->post('/erp/leave/requests', [...$this->data(), 'employee_id' => $employee->getKey(), 'leave_type_id' => $type->getKey()])->assertForbidden();
    }

    public function test_register_and_create_choices_are_company_scoped(): void
    {
        $this->draft();
        $foreign = Company::query()->create(['code' => 'LV-C', 'name' => 'Other', 'status' => 'active', 'currency_code' => 'BDT']);
        $employee = Employee::query()->create(['company_id' => $foreign->getKey(), 'employee_number' => 'LV-OTHER', 'first_name' => 'Other', 'last_name' => 'Person', 'employment_status' => 'active']);
        $this->actingAs($this->reviewer)->get('/erp/leave/requests')->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/HRM/Leave/Requests/Index')->has('companies', 1)->has('leaveRequests.data', 1)->missing('leaveRequests.data.0.reason'));
        $this->actingAs($this->reviewer)->get('/erp/leave/requests/create')->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/HRM/Leave/Requests/Create')->has('employees', 2)->where('employees.0.company_id', $this->company->getKey()));
        $this->actingAs($this->reviewer)->get('/erp/leave/requests?company_id='.$foreign->getKey())->assertForbidden();
    }

    public function test_detail_does_not_expose_employee_private_fields_or_storage_path(): void
    {
        $row = app(NativeLeaveWorkflow::class)->create($this->maker, $this->data(), UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'));
        $this->actingAs($this->reviewer)->get('/erp/leave/requests/'.$row->getKey())->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/HRM/Leave/Requests/Show')->where('leaveRequest.attachment', 'available')->where('canApprove', true)->missing('leaveRequest.employee.national_id')->missing('leaveRequest.attachment_disk')->missing('leaveRequest.attachment_hash'));
    }

    public function test_http_decision_requires_revision_and_updates_existing_screen_flow(): void
    {
        $row = $this->draft();
        $this->actingAs($this->reviewer)->post('/erp/leave/requests/'.$row->getKey().'/approve')->assertSessionHasErrors('state_revision');
        $this->actingAs($this->reviewer)->post('/erp/leave/requests/'.$row->getKey().'/approve', ['state_revision' => 1])->assertSessionHasNoErrors();
        $this->assertSame('approved', $row->refresh()->getAttribute('status'));
    }

    public function test_foreign_leave_type_cannot_be_attached_to_own_employee(): void
    {
        $foreign = Company::query()->create(['code' => 'LV-D', 'name' => 'D', 'status' => 'active', 'currency_code' => 'BDT']);
        $type = LeaveType::query()->create(['company_id' => $foreign->getKey(), 'name' => 'Foreign', 'code' => 'F', 'annual_allowance' => '20.00']);
        $this->actingAs($this->reviewer)->post('/erp/leave/requests', [...$this->data(), 'leave_type_id' => $type->getKey()])->assertNotFound();
        $this->assertDatabaseCount('employee_leave_requests', 0);
    }

    public function test_targeted_finalizer_restores_absence_after_approved_cancellation(): void
    {
        $shift = AttendanceShift::query()->create(['company_id' => $this->company->getKey(), 'name' => 'Day', 'code' => 'D', 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'working_days' => ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun']]);
        EmployeeShiftAssignment::query()->create(['employee_id' => $this->employee->getKey(), 'shift_id' => $shift->getKey(), 'effective_from' => '2026-01-01', 'status' => 'active']);
        $this->attendance();
        $row = $this->approve($this->draft());
        app(NativeLeaveWorkflow::class)->decide($this->maker, (int) $row->getKey(), 2, 'cancel', 'Withdrawn');
        $this->assertDatabaseHas('attendance_records', ['employee_id' => $this->employee->getKey(), 'attendance_date' => '2026-10-01', 'attendance_status' => 'absent']);
    }

    public function test_balance_adjustment_is_scoped_and_serializes_with_reservations(): void
    {
        $this->draft();
        $this->actingAs($this->reviewer)->post('/erp/leave/balances/adjust', ['employee_id' => $this->employee->getKey(), 'leave_type_id' => $this->type->getKey(), 'year' => 2026, 'days' => '1.50', 'reason' => 'Audited adjustment'])->assertSessionHasNoErrors();
        $balance = app(LeaveBalanceService::class)->recalculate($this->employee, $this->type, 2026);
        $this->assertSame('1.50', $balance->getAttribute('adjustment_days'));
        $this->assertSame('1.00', $balance->getAttribute('pending_days'));
        $foreign = Company::query()->create(['code' => 'LV-E', 'name' => 'E', 'status' => 'active', 'currency_code' => 'BDT']);
        $this->actingAs($this->reviewer)->get('/erp/leave/balances?company_id='.$foreign->getKey().'&year=2026')->assertForbidden();
    }

    public function test_decision_events_are_append_only_through_models(): void
    {
        $this->draft();
        $this->expectException(\LogicException::class);
        LeaveDecisionEvent::query()->firstOrFail()->delete();
    }

    public function test_approval_attendance_failure_can_be_retried_after_full_rollback(): void
    {
        $record = $this->attendance();
        $row = $this->draft();
        $this->mock(LeaveAttendanceReconciler::class, function ($mock): void {
            $mock->shouldReceive('reconcile')->once()->andThrow(new \RuntimeException('Attendance failure'));
        });
        try {
            $this->approve($row);
            $this->fail('Expected attendance failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Attendance failure', $exception->getMessage());
        }
        $this->assertSame('pending', $row->refresh()->getAttribute('status'));
        $this->assertSame('absent', $record->refresh()->getAttribute('attendance_status'));
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'pending_days' => 1, 'used_days' => 0]);
        $this->assertDatabaseCount('leave_decision_events', 1);
        $this->app->forgetInstance(LeaveAttendanceReconciler::class);
        $this->assertSame('approved', $this->approve($row)['status']);
        $this->assertDatabaseCount('leave_decision_events', 2);
    }
}
