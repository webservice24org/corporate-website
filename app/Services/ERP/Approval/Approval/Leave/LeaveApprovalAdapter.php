<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval\Leave;

use App\Models\Approval\ApprovalCommand;
use App\Models\Approval\ApprovalLeaveEffect;
use App\Models\Approval\ApprovalRequest;
use App\Models\Employee;
use App\Models\EmployeeLeaveRequest;
use App\Models\LeaveDecisionEvent;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalPayload;
use App\Services\ERP\Approval\ApprovalReasonAwareSourceAdapter;
use App\Services\ERP\Approval\ApprovalSourceSnapshot;
use App\Services\ERP\Approval\ApprovalWorkflowPolicy;
use App\Services\Leave\LeaveCompanyAccess;
use App\Services\Leave\LeaveDecisionEvidence;
use App\Services\Leave\NativeLeaveWorkflow;
use Illuminate\Auth\Access\AuthorizationException;

final class LeaveApprovalAdapter implements ApprovalReasonAwareSourceAdapter
{
    public function __construct(private readonly LeaveCompanyAccess $access, private readonly LeaveDecisionEvidence $native, private readonly LeaveApprovalActivation $activation, private readonly ApprovalPayload $hash, private readonly ApprovalWorkflowPolicy $policy) {}

    public function key(): string
    {
        return ApprovalWorkflowPolicy::SOURCE;
    }

    public function authorize(User $actor, int $companyId, int $sourceId, string $action): void
    {
        $this->access->authorize($actor, $companyId, 'erp.leave-requests.view');
        EmployeeLeaveRequest::query()->where('company_id', $companyId)->findOrFail($sourceId);
        if ($action === 'view') {
            return;
        }
        if (! in_array($action, ['submit', 'approve', 'reject', 'cancel'], true)) {
            throw new AuthorizationException('Return or amendment is unavailable for the leave pilot.');
        }
        $permission = $action === 'submit' ? 'create' : $action;
        $this->access->authorize($actor, $companyId, 'erp.leave-requests.'.$permission, true);
    }

    public function lock(User $actor, int $companyId, int $sourceId): ApprovalSourceSnapshot
    {
        $header = EmployeeLeaveRequest::query()->where('company_id', $companyId)->findOrFail($sourceId);
        $employee = Employee::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($header->getAttribute('employee_id'));
        LeaveType::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($header->getAttribute('leave_type_id'));
        $row = EmployeeLeaveRequest::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($sourceId);
        if ((int) $row->getAttribute('employee_id') !== (int) $employee->getKey() || (int) $row->getAttribute('leave_type_id') !== (int) $header->getAttribute('leave_type_id')) {
            $this->policy->fail('Leave source ownership changed.');
        }
        $this->native->verify($row);
        if ($row->getAttribute('created_by') === null || $row->getAttribute('last_edited_by') === null || $row->getAttribute('approval_activation_id') === null) {
            $this->policy->fail('Only newly marked leave with known maker/editor evidence can use shared approval.');
        }
        $event = $this->activation->recorded($companyId, (int) $row->getAttribute('approval_activation_id'));
        $maker = (int) $row->getAttribute('created_by');
        $editor = (int) $row->getAttribute('last_edited_by');
        $facts = ['total_days' => (string) $row->getAttribute('total_days'), 'department_id' => $employee->getAttribute('department_id') === null ? null : (int) $employee->getAttribute('department_id'), 'maker_id' => $maker, 'last_editor_id' => $editor, 'employee_user_id' => $employee->getAttribute('user_id') === null ? null : (int) $employee->getAttribute('user_id')];

        return new ApprovalSourceSnapshot($companyId, $this->key(), $sourceId, (int) $row->getAttribute('content_revision'), $row->getAttribute('start_date')->format('Y-m-d'), $maker, $editor,
            ['native_hash' => $this->native->sourceHash($row), 'activation_event_id' => (int) $event->getKey(), 'activation_hash' => (string) $event->getAttribute('payload_hash')], $facts);
    }

    public function assertAction(User $actor, ApprovalSourceSnapshot $source, string $action): void
    {
        $row = EmployeeLeaveRequest::query()->where('company_id', $source->companyId)->findOrFail($source->sourceId);
        if ($row->getAttribute('status') !== 'pending') {
            $this->policy->fail('Only pending leave can enter or advance shared approval.');
        }
        $event = $this->activation->recorded($source->companyId, (int) $row->getAttribute('approval_activation_id'));
        if ($action === 'submit') {
            if ((int) $actor->getKey() !== $source->makerId || (int) $row->getAttribute('state_revision') !== 1) {
                throw new AuthorizationException('Only the real maker may submit a new unchanged leave request.');
            }
            $this->activation->assertEnrollmentCurrent($event);
        } elseif ($action === 'cancel') {
            if ((int) $actor->getKey() !== $source->makerId) {
                throw new AuthorizationException('Only the maker may cancel pending shared leave.');
            }
        } elseif (in_array($action, ['approve', 'reject'], true)) {
            $this->activation->assertReviewersCurrent($event);
            $employee = Employee::query()->where('company_id', $source->companyId)->findOrFail($row->getAttribute('employee_id'));
            $type = LeaveType::query()->where('company_id', $source->companyId)->findOrFail($row->getAttribute('leave_type_id'));
            if ($employee->getAttribute('employment_status') !== 'active' || $type->getAttribute('status') !== 'active') {
                $this->policy->fail('Leave employee and type must remain active for review.');
            }
            app(NativeLeaveWorkflow::class)->attachment($row, (bool) $type->getAttribute('requires_attachment'));
        } else {
            $this->policy->fail('Unsupported leave approval action.');
        }
    }

    public function apply(User $actor, ApprovalSourceSnapshot $source, string $action, int $requestId, string $keyHash, string $commandHash): void
    {
        $this->applyWithReason($actor, $source, $action, $requestId, $keyHash, $commandHash, null);
    }

    public function applyWithReason(User $actor, ApprovalSourceSnapshot $source, string $action, int $requestId, string $keyHash, string $commandHash, ?string $reason): void
    {
        $row = EmployeeLeaveRequest::query()->where('company_id', $source->companyId)->findOrFail($source->sourceId);
        $request = ApprovalRequest::query()->where('company_id', $source->companyId)->where('source_type', $this->key())->where('source_id', $source->sourceId)->findOrFail($requestId);
        $activation = $this->activation->recorded($source->companyId, (int) $row->getAttribute('approval_activation_id'));
        $binding = $activation->getAttribute('binding_snapshot');
        if ((int) $request->getAttribute('version_id') !== $binding['version_id'] || ! hash_equals((string) $request->getAttribute('source_hash'), $source->hash($this->hash))) {
            $this->policy->fail('Resolved workflow does not match the explicitly activated version and source.');
        }
        if ($action !== 'submit') {
            $row = app(NativeLeaveWorkflow::class)->decideShared($actor, $source->sourceId, (int) $row->getAttribute('state_revision'), $action, $reason, $requestId);
        }
        $event = LeaveDecisionEvent::query()->where('company_id', $source->companyId)->where('leave_request_id', $source->sourceId)->where('state_revision', $row->getAttribute('state_revision'))->firstOrFail();
        $effect = new ApprovalLeaveEffect(['company_id' => $source->companyId, 'request_id' => $requestId, 'leave_request_id' => $source->sourceId, 'activation_event_id' => $activation->getKey(),
            'native_event_id' => $event->getKey(), 'actor_id' => $actor->getKey(), 'action' => $action, 'key_hash' => $keyHash, 'command_hash' => $commandHash,
            'native_event_hash' => $event->getAttribute('payload_hash'), 'native_source_hash' => $this->native->sourceHash($row)]);
        $effect->setAttribute('payload_hash', $this->hash->hash($this->effect($effect)));
        $effect->save();
    }

    /** @param array<string, mixed> $result */
    public function verifyReplay(User $actor, int $companyId, int $sourceId, array $result): void
    {
        $this->authorize($actor, $companyId, $sourceId, 'view');
        $row = EmployeeLeaveRequest::query()->where('company_id', $companyId)->findOrFail($sourceId);
        $request = ApprovalRequest::query()->where('company_id', $companyId)->where('source_type', $this->key())->where('source_id', $sourceId)->findOrFail($result['request_id']);
        app(LeaveApprovalNativeEvidence::class)->verify($row, $request);
        $command = ApprovalCommand::query()->where('company_id', $companyId)->where('request_id', $request->getKey())->where('key_hash', $result['command_key_hash'])->first();
        if ($command === null || ! hash_equals((string) $command->getAttribute('command_hash'), $result['command_hash']) || $this->hash->hash($command->getAttribute('result_snapshot')) !== $this->hash->hash($result)) {
            $this->policy->fail('Original leave operation result is missing or changed.');
        }
    }

    /** @return array<string, mixed> */
    private function effect(ApprovalLeaveEffect $effect): array
    {
        $data = [];
        foreach (['company_id', 'request_id', 'leave_request_id', 'activation_event_id', 'native_event_id', 'actor_id'] as $field) {
            $data[$field] = (int) $effect->getAttribute($field);
        }
        foreach (['action', 'key_hash', 'command_hash', 'native_event_hash', 'native_source_hash'] as $field) {
            $data[$field] = $effect->getAttribute($field);
        }

        return $data;
    }
}
