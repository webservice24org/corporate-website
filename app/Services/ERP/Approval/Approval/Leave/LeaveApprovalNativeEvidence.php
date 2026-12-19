<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval\Leave;

use App\Models\Approval\ApprovalCommand;
use App\Models\Approval\ApprovalLeaveEffect;
use App\Models\Approval\ApprovalRequest;
use App\Models\Approval\LeaveCancellationCompensation;
use App\Models\EmployeeLeaveRequest;
use App\Models\LeaveDecisionEvent;
use App\Services\ERP\Approval\ApprovalPayload;
use App\Services\ERP\Approval\ApprovalRequestEvidence;
use App\Services\ERP\Approval\ApprovalWorkflowPolicy;
use App\Services\Leave\LeaveDecisionEvidence;

/** Current native history plus original approval and optional compensating cancellation. */
final class LeaveApprovalNativeEvidence
{
    public function __construct(private readonly LeaveDecisionEvidence $native, private readonly ApprovalRequestEvidence $shared, private readonly LeaveApprovalActivation $activation, private readonly LeaveCancellationCompensationEvidence $compensation, private readonly ApprovalPayload $hash, private readonly ApprovalWorkflowPolicy $policy) {}

    public function verify(EmployeeLeaveRequest $row, ApprovalRequest $request): void
    {
        $companyId = (int) $row->getAttribute('company_id');
        $sourceId = (int) $row->getKey();
        if ((int) $request->getAttribute('company_id') !== $companyId || (int) $request->getAttribute('source_id') !== $sourceId || $request->getAttribute('source_type') !== 'hrm.leave_request') {
            $this->policy->fail('Original leave approval identity changed.');
        }
        $this->native->verify($row);
        $this->shared->verify($request);
        $this->activation->recorded($companyId, (int) $row->getAttribute('approval_activation_id'));
        $effects = ApprovalLeaveEffect::query()->where('company_id', $companyId)->where('request_id', $request->getKey())->orderBy('id')->get();
        $events = LeaveDecisionEvent::query()->where('company_id', $companyId)->where('leave_request_id', $sourceId)->get();
        $receipts = LeaveCancellationCompensation::query()->where('company_id', $companyId)->where('leave_request_id', $sourceId)->count();
        $receipt = null;
        if ($request->getAttribute('state') === 'approved' && $row->getAttribute('status') === 'cancelled') {
            if ($effects->count() !== 2 || $receipts !== 1) {
                $this->policy->fail('Cancelled shared approval lacks its complete compensation membership.');
            }
            $receipt = $this->compensation->verify($row, $request);
        } elseif ($row->getAttribute('status') !== $request->getAttribute('state') || $receipts !== 0) {
            $this->policy->fail('Native leave state differs from its original approval without valid compensation.');
        }
        if ($effects->isEmpty() || $effects->count() > 2 || $events->count() !== $effects->count() + ($receipt === null ? 0 : 1)) {
            $this->policy->fail('Native leave event/effect membership is incomplete.');
        }
        $commands = ApprovalCommand::query()->where('company_id', $companyId)->where('request_id', $request->getKey())->get();
        $eventIds = [];
        foreach ($effects as $effect) {
            $event = $events->firstWhere('id', $effect->getAttribute('native_event_id'));
            $command = $commands->firstWhere('key_hash', $effect->getAttribute('key_hash'));
            if ($event === null || $command === null) {
                $this->policy->fail('Original native event or approval command is missing.');
            }
            $result = $command->getAttribute('result_snapshot');
            if ((int) $effect->getAttribute('leave_request_id') !== $sourceId || (int) $effect->getAttribute('activation_event_id') !== (int) $row->getAttribute('approval_activation_id')
                || ! hash_equals((string) $effect->getAttribute('payload_hash'), $this->hash->hash($this->effect($effect)))
                || $effect->getAttribute('native_event_hash') !== $event->getAttribute('payload_hash') || $effect->getAttribute('native_source_hash') !== $this->native->sourceHash($row)
                || (int) $effect->getAttribute('actor_id') !== (int) $command->getAttribute('actor_id') || (int) $effect->getAttribute('actor_id') !== (int) $event->getAttribute('actor_id')
                || $effect->getAttribute('command_hash') !== $command->getAttribute('command_hash') || ($result['native_action'] ?? null) !== $effect->getAttribute('action')
                || $event->getAttribute('action') !== ($effect->getAttribute('action') === 'submit' ? 'create' : $effect->getAttribute('action'))) {
                $this->policy->fail('Original native/shared leave evidence changed.');
            }
            $eventIds[] = (int) $event->getKey();
        }
        if ($receipt !== null) {
            $eventIds[] = (int) $receipt->getAttribute('native_event_id');
        }
        sort($eventIds, SORT_NUMERIC);
        $actual = [];
        foreach ($events as $event) {
            $actual[] = (int) $event->getKey();
        }
        sort($actual, SORT_NUMERIC);
        if ($actual !== $eventIds) {
            $this->policy->fail('A native leave history member has no unique operation proof.');
        }
        foreach ($commands as $command) {
            $result = $command->getAttribute('result_snapshot');
            if (! is_array($result) || ! array_key_exists('native_action', $result)) {
                $this->policy->fail('Original approval command outcome is malformed.');
            }
            $effect = $effects->firstWhere('key_hash', $command->getAttribute('key_hash'));
            if (($result['native_action'] === null && $effect !== null) || ($result['native_action'] !== null && ($effect === null || $effect->getAttribute('action') !== $result['native_action']))) {
                $this->policy->fail('Original leave operation outcome has missing or unexpected native effects.');
            }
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
