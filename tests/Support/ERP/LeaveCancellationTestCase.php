<?php

declare(strict_types=1);

namespace Tests\Support\ERP;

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
use App\Services\ERP\Approval\Leave\LeaveCancellationWorkflow;
use App\Services\Leave\NativeLeaveWorkflow;
use Database\Seeders\ApprovalWorkflowPermissionSeeder;
use Database\Seeders\LeaveCancellationPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

abstract class LeaveCancellationTestCase extends TestCase
{
    use RefreshDatabase;

    protected Company $company;
    protected Employee $employee;
    protected User $employeeUser;
    protected User $maker;
    protected User $nativeReviewer;
    protected User $cancellationReviewer;
    protected EmployeeLeaveRequest $leave;
    protected int $originalApprovalId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ApprovalWorkflowPermissionSeeder::class);
        $this->seed(LeaveCancellationPermissionSeeder::class);
        foreach (['view', 'create', 'approve', 'reject', 'cancel'] as $permission) { Permission::findOrCreate('erp.leave-requests.'.$permission, 'web'); }
        Role::findOrCreate('super-admin', 'web');
        $this->maker = User::factory()->create(); $this->maker->assignRole('super-admin');
        $this->company = Company::query()->create(['code' => 'CANCEL-C1', 'name' => 'Cancellation Review', 'status' => 'active', 'currency_code' => 'BDT']);
        $this->employeeUser = User::factory()->create();
        $this->employeeUser->givePermissionTo(['erp.leave-requests.view', 'erp.leave-requests.cancel', 'erp.leave-cancellations.view', 'erp.leave-cancellations.approve', 'erp.leave-cancellations.reject']);
        $this->employee = Employee::query()->create(['company_id' => $this->company->getKey(), 'user_id' => $this->employeeUser->getKey(), 'employee_number' => 'C1-WORKER', 'first_name' => 'Leave', 'last_name' => 'Employee', 'employment_status' => 'active']);
        $this->nativeReviewer = $this->staff('NATIVE');
        $this->nativeReviewer->givePermissionTo(['erp.approval-workflows.view', 'erp.approval-workflows.publish']);
        $this->cancellationReviewer = $this->staff('CANCEL');
        $this->cancellationReviewer->givePermissionTo(['erp.leave-cancellations.view', 'erp.leave-cancellations.approve', 'erp.leave-cancellations.reject']);
        Storage::fake('local'); Storage::fake('public');
        $admin = app(ApprovalWorkflowAdministration::class);
        $version = $admin->save($this->maker, (int) $this->company->getKey(), ['code' => 'leave', 'name' => 'Original shared approval', 'enabled' => true, 'revision' => null, 'version_id' => null,
            'effective_from' => '2026-01-01', 'effective_until' => $this->policyEnd(), 'min_days' => '0.00', 'max_days' => '9999.99', 'department_ids' => [], 'steps' => [['name' => 'Original review', 'user_ids' => [(int) $this->nativeReviewer->getKey()]]], 'reason' => 'Original policy']);
        $admin->publish($this->maker, (int) $this->company->getKey(), (int) $version->getAttribute('definition_id'), (int) $version->getKey(), 1, (string) $version->getAttribute('payload_hash'), 'Original publication');
        $preparation = app(ApprovalLeavePilotService::class);
        $binding = $preparation->preview($this->maker, (int) $this->company->getKey(), (int) $version->getKey());
        $pilot = $preparation->prepare($this->maker, (int) $this->company->getKey(), (int) $version->getKey(), 0, $preparation->fingerprint($binding), 'Original pilot preparation');
        app(LeaveApprovalActivation::class)->enable($this->nativeReviewer, (int) $this->company->getKey(), 0, 1, (string) $pilot->getAttribute('binding_hash'), 'Independent activation');
        $type = LeaveType::query()->create(['company_id' => $this->company->getKey(), 'name' => 'Annual', 'code' => 'ANNUAL', 'annual_allowance' => '20.00', 'allow_half_day' => true, 'requires_attachment' => false, 'exclude_weekly_off' => false, 'exclude_holidays' => false, 'status' => 'active']);
        $this->leave = app(NativeLeaveWorkflow::class)->create($this->maker, ['employee_id' => $this->employee->getKey(), 'leave_type_id' => $type->getKey(), 'start_date' => $this->sourceDate(), 'end_date' => $this->sourceDate(), 'duration_type' => 'full_day', 'half_day_period' => null, 'reason' => 'PRIVATE-ORIGINAL-LEAVE-REASON']);
        AttendanceRecord::query()->create(['company_id' => $this->company->getKey(), 'employee_id' => $this->employee->getKey(), 'attendance_date' => $this->sourceDate(), 'attendance_status' => 'absent', 'source' => 'finalizer']);
        $engine = app(ApprovalRequestEngine::class);
        $submitted = $engine->submit($this->maker, (int) $this->company->getKey(), 'hrm.leave_request', (int) $this->leave->getKey(), 1, 'c1-original-submit-0001');
        $engine->act($this->nativeReviewer, (int) $this->company->getKey(), $submitted['request_id'], 1, 'approve', 'c1-original-approve-0001');
        $this->originalApprovalId = $submitted['request_id'];
        $this->leave->refresh();
    }

    protected function sourceDate(): string { return '2026-10-01'; }

    protected function policyEnd(): string { return '2026-12-31'; }

    protected function staff(string $number): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(['erp.leave-requests.view', 'erp.leave-requests.create', 'erp.leave-requests.approve', 'erp.leave-requests.reject', 'erp.leave-requests.cancel', 'erp.approval-inbox.view']);
        Employee::query()->create(['company_id' => $this->company->getKey(), 'user_id' => $user->getKey(), 'employee_number' => 'C1-'.$number, 'first_name' => 'Company', 'last_name' => $number, 'employment_status' => 'active']);

        return $user;
    }

    /** @return array<string, mixed> */
    protected function input(): array
    {
        return ['company_id' => (int) $this->company->getKey(), 'leave_id' => (int) $this->leave->getKey(), 'native_revision' => 2, 'reviewer_id' => (int) $this->cancellationReviewer->getKey(), 'reason' => 'Travel cancelled; request leave cancellation', 'key' => 'c1-create-command-0001'];
    }

    /** @return array<string, mixed> */
    protected function proposal(?User $actor = null, string $key = 'c1-create-command-0001'): array
    {
        return app(LeaveCancellationWorkflow::class)->create($actor ?? $this->maker, (int) $this->company->getKey(), (int) $this->leave->getKey(), 2, (int) $this->cancellationReviewer->getKey(), 'Travel cancelled; request leave cancellation', $key);
    }

    /** @param array<string, mixed> $proposal @return array<string, mixed> */
    protected function action(array $proposal, string $action, User $actor, ?string $reason = null, ?string $key = null): array
    {
        return app(LeaveCancellationWorkflow::class)->act($actor, (int) $this->company->getKey(), $proposal['request_id'], $proposal['revision'], $action, $key ?? 'c1-'.$action.'-command-'.$proposal['revision'], $reason);
    }

    protected function url(int $id): string
    {
        return '/erp/leave-cancellations/'.$id.'?company_id='.$this->company->getKey();
    }

    /** @return array<string, mixed> */
    protected function nativeState(): array
    {
        $data = [];
        foreach (['employee_leave_requests', 'employee_leave_balances', 'attendance_records', 'leave_decision_events', 'approval_requests', 'approval_actions', 'approval_commands', 'approval_leave_effects'] as $table) {
            $rows = [];
            foreach (DB::table($table)->orderBy('id')->get() as $row) { $rows[] = (array) $row; }
            $data[$table] = $rows;
        }

        return $data;
    }
}
