<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval\Leave;

use App\Models\Approval\LeaveCancellationCompensation;
use App\Models\Approval\LeaveCancellationEvent;
use App\Models\Approval\LeaveCancellationRequest;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\EmployeeLeaveRequest;
use App\Models\LeaveDecisionEvent;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalPayload;
use App\Services\Leave\LeaveBalanceService;
use App\Services\Leave\LeaveDecisionEvidence;
use App\Services\Leave\NativeLeaveWorkflow;

final class LeaveCancellationApplication
{
    public function __construct(private readonly LeaveCancellationExecution $execution, private readonly NativeLeaveWorkflow $native, private readonly LeaveBalanceService $balances, private readonly LeaveCancellationAttendanceEvidence $attendance, private readonly LeaveCancellationCompensationEvidence $evidence, private readonly LeaveDecisionEvidence $history, private readonly ApprovalPayload $hash) {}

    /** Called only after current source, independent review and posting authority checks.
     * @return array<string, mixed>
     */
    public function apply(User $actor, LeaveCancellationRequest $request): array
    {
        $this->execution->assert($actor, (int) $request->getKey(), (int) $request->getAttribute('leave_request_id'));
        $company = (int) $request->getAttribute('company_id');
        $row = EmployeeLeaveRequest::query()->where('company_id', $company)->findOrFail($request->getAttribute('leave_request_id'));
        $employee = Employee::query()->where('company_id', $company)->findOrFail($row->getAttribute('employee_id'));
        $type = LeaveType::query()->where('company_id', $company)->findOrFail($row->getAttribute('leave_type_id'));
        $year = (int) $row->getAttribute('start_date')->format('Y');
        $beforeBalance = $this->balance($this->balances->recalculate($employee, $type, $year), $company);
        $beforeAttendance = $this->attendance->capture($row);
        $row = $this->native->cancelApprovedShared($actor, (int) $row->getKey(), (int) $row->getAttribute('state_revision'), (int) $request->getKey(), (string) $request->getAttribute('reason'));
        $balance = ['before' => $beforeBalance, 'after' => $this->balance($this->balances->recalculate($employee, $type, $year), $company)];
        $attendance = ['before' => $beforeAttendance, 'after' => $this->attendance->capture($row)];
        $source = $request->getAttribute('source_snapshot');
        $this->evidence->balance($row, $source['total_days'], $balance);
        $this->attendance->verify($row, $attendance);
        $review = LeaveCancellationEvent::query()->where('company_id', $company)->where('request_id', $request->getKey())->where('action', 'approve')->firstOrFail();
        $event = LeaveDecisionEvent::query()->where('company_id', $company)->where('leave_request_id', $row->getKey())->where('state_revision', $row->getAttribute('state_revision'))->firstOrFail();

        return ['company_id' => $company, 'request_id' => (int) $request->getKey(), 'leave_request_id' => (int) $row->getKey(), 'approval_request_id' => (int) $request->getAttribute('approval_request_id'),
            'review_event_id' => (int) $review->getKey(), 'review_event_hash' => (string) $review->getAttribute('payload_hash'), 'native_event_id' => (int) $event->getKey(), 'native_event_hash' => (string) $event->getAttribute('payload_hash'),
            'native_source_hash' => $this->history->sourceHash($row), 'actor_id' => (int) $actor->getKey(), 'balance_evidence' => $balance, 'attendance_evidence' => $attendance];
    }

    /** @param array<string, mixed> $data */
    public function record(LeaveCancellationEvent $post, array $data): void
    {
        $receipt = new LeaveCancellationCompensation([...$data, 'post_event_id' => (int) $post->getKey(), 'post_event_hash' => (string) $post->getAttribute('payload_hash'), 'key_hash' => (string) $post->getAttribute('key_hash'), 'command_hash' => (string) $post->getAttribute('command_hash')]);
        $receipt->setAttribute('payload_hash', $this->hash->hash($this->evidence->data($receipt)));
        $receipt->save();
    }

    /** @return array<string, mixed> */
    private function balance(EmployeeLeaveBalance $balance, int $companyId): array
    {
        $data = ['company_id' => $companyId];
        foreach (['id', 'employee_id', 'leave_type_id', 'year'] as $field) {
            $data[$field] = (int) $balance->getAttribute($field);
        }
        foreach (['used_days', 'pending_days'] as $field) {
            $data[$field] = (string) $balance->getAttribute($field);
        }

        return $data;
    }
}
