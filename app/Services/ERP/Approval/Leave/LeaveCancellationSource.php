<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval\Leave;

use App\Models\Approval\ApprovalCommand;
use App\Models\Approval\ApprovalRequest;
use App\Models\Employee;
use App\Models\EmployeeLeaveRequest;
use App\Models\LeaveDecisionEvent;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalPayload;
use App\Services\ERP\Approval\ApprovalRequestEvidence;
use App\Services\ERP\Approval\ApprovalWorkflowPolicy;
use App\Services\Leave\LeaveCompanyAccess;
use App\Services\Leave\LeaveDecisionEvidence;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class LeaveCancellationSource
{
    public function __construct(private readonly LeaveCompanyAccess $access, private readonly LeaveApprovalAdapter $adapter, private readonly ApprovalRequestEvidence $shared, private readonly LeaveDecisionEvidence $native, private readonly ApprovalPayload $hash, private readonly ApprovalWorkflowPolicy $policy) {}

    /** Internal reader. Caller must hold the company transaction. @return array<string, mixed> */
    public function capture(User $actor, int $companyId, int $leaveId): array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Cancellation source capture requires the company transaction.');
        }
        $this->access->authorize($actor, $companyId, 'erp.leave-requests.view');
        $locked = $this->adapter->lock($actor, $companyId, $leaveId);
        $row = EmployeeLeaveRequest::query()->where('company_id', $companyId)->findOrFail($leaveId);
        if ($row->getAttribute('status') !== 'approved') {
            $this->policy->fail('Only approved shared leave can have a post-approval cancellation request.');
        }
        $requests = ApprovalRequest::query()->where('company_id', $companyId)->where('source_type', 'hrm.leave_request')->where('source_id', $leaveId)->where('state', 'approved')->limit(2)->lockForUpdate()->get();
        if ($requests->count() !== 1) {
            $this->policy->fail('Exactly one verified original shared approval is required.');
        }
        $request = $requests->first();
        $this->shared->verify($request);
        foreach (ApprovalCommand::query()->where('company_id', $companyId)->where('request_id', $request->getKey())->get() as $command) {
            $this->adapter->verifyReplay($actor, $companyId, $leaveId, $command->getAttribute('result_snapshot'));
        }
        if (! hash_equals((string) $request->getAttribute('source_hash'), $locked->hash($this->hash))) {
            $this->policy->fail('Approved leave facts changed. A dedicated stale-source review is required.');
        }
        $event = LeaveDecisionEvent::query()->where('company_id', $companyId)->where('leave_request_id', $leaveId)->where('state_revision', $row->getAttribute('state_revision'))->firstOrFail();
        if ($event->getAttribute('action') !== 'approve' || $event->getAttribute('to_state') !== 'approved') {
            $this->policy->fail('Original native approval evidence is missing.');
        }

        return ['schema' => 'leave-cancellation-source.v1', 'company_id' => $companyId, 'leave_request_id' => $leaveId, 'approval_request_id' => (int) $request->getKey(),
            'approval_policy_hash' => (string) $request->getAttribute('policy_hash'), 'approval_source_hash' => (string) $request->getAttribute('source_hash'),
            'native_source_hash' => $this->native->sourceHash($row), 'native_state_revision' => (int) $row->getAttribute('state_revision'),
            'native_event_id' => (int) $event->getKey(), 'native_event_hash' => (string) $event->getAttribute('payload_hash'),
            'employee_id' => (int) $row->getAttribute('employee_id'), 'employee_user_id' => $locked->facts['employee_user_id'], 'department_id' => $locked->facts['department_id'],
            'leave_maker_id' => $locked->makerId, 'leave_editor_id' => $locked->lastEditorId, 'total_days' => (string) $row->getAttribute('total_days')];
    }

    /** @param array<string, mixed> $source @return array<string, mixed> */
    public function reviewer(int $companyId, int $reviewerId, int $makerId, array $source): array
    {
        $excluded = [$makerId, $source['leave_maker_id'], $source['leave_editor_id'], $source['employee_user_id']];
        if (in_array($reviewerId, $excluded, true)) {
            throw new AuthorizationException('The cancellation requester, original leave maker/editor and employee cannot review this cancellation, including super-admins.');
        }
        $user = User::query()->findOrFail($reviewerId);
        $employees = Employee::query()->where('company_id', $companyId)->where('user_id', $reviewerId)->where('employment_status', 'active')->orderBy('id')->get(['id']);
        if ($employees->isEmpty() || ! $user->can('erp.leave-requests.view') || ! $user->can('erp.leave-requests.cancel')
            || ! $user->can('erp.leave-cancellations.view') || ! $user->can('erp.leave-cancellations.approve')) {
            $this->policy->fail('Select an active independent company employee with native leave view/cancel and cancellation view/approve permission.');
        }
        $ids = [];
        foreach ($employees as $employee) {
            $ids[] = (int) $employee->getKey();
        }

        return ['user_id' => $reviewerId, 'employee_ids' => $ids, 'can_view_native' => true, 'can_cancel_native' => true, 'can_view_cancellation' => true, 'can_approve_cancellation' => true, 'can_reject_cancellation' => $user->can('erp.leave-cancellations.reject')];
    }
}
