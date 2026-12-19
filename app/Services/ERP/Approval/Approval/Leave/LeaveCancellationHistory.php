<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval\Leave;

use App\Models\Approval\LeaveCancellationEvent;
use App\Models\Approval\LeaveCancellationRequest;
use App\Services\ERP\Approval\ApprovalPayload;
use App\Services\ERP\Approval\ApprovalWorkflowPolicy;
use Illuminate\Support\Facades\DB;

/** Pure proposal history verification. Does not call source adapters or native writes. */
final class LeaveCancellationHistory
{
    public function __construct(private readonly ApprovalPayload $hash, private readonly ApprovalWorkflowPolicy $policy) {}

    public function verify(LeaveCancellationRequest $row): void
    {
        $events = LeaveCancellationEvent::query()->where('company_id', $row->getAttribute('company_id'))->where('request_id', $row->getKey())->orderBy('revision')->limit(101)->get();
        if ($events->isEmpty() || $events->count() > 100 || $events->count() !== (int) $row->getAttribute('revision')) {
            $this->policy->fail('Cancellation history is missing or incomplete. It will not be recreated.');
        }
        if (! hash_equals((string) $row->getAttribute('source_hash'), $this->hash->hash($row->getAttribute('source_snapshot')))
            || ! hash_equals((string) $row->getAttribute('reviewer_hash'), $this->hash->hash($row->getAttribute('reviewer_snapshot')))) {
            $this->policy->fail('Cancellation source/reviewer snapshot changed.');
        }
        $bindingHash = $this->hash->hash($this->binding($row));
        $previous = null;
        $state = null;
        foreach ($events as $index => $event) {
            $action = (string) $event->getAttribute('action');
            $result = $event->getAttribute('result_snapshot');
            $expectedState = $index === 0 ? 'draft' : $this->target((string) $state, $action);
            $source = $row->getAttribute('source_snapshot');
            $eventActor = (int) $event->getAttribute('actor_id');
            $makerAction = in_array($action, ['create', 'submit', 'withdraw'], true);
            $posting = $action === 'post';
            if (($makerAction && $eventActor !== (int) $row->getAttribute('maker_id'))
                || ($posting && ! in_array($eventActor, [(int) $row->getAttribute('maker_id'), (int) $row->getAttribute('reviewer_id')], true))
                || (! $makerAction && ! $posting && ($eventActor !== (int) $row->getAttribute('reviewer_id') || in_array($eventActor, [(int) $row->getAttribute('maker_id'), $source['leave_maker_id'], $source['leave_editor_id'], $source['employee_user_id']], true)))) {
                $this->policy->fail('Cancellation actor evidence violates the captured independence rules.');
            }
            $expectedCommand = $index === 0
                ? $this->createHash((int) $event->getAttribute('actor_id'), (int) $row->getAttribute('company_id'), (int) $row->getAttribute('leave_request_id'), $source['native_state_revision'], (int) $row->getAttribute('reviewer_id'), (string) $row->getAttribute('reason'))
                : $this->actionHash((int) $event->getAttribute('actor_id'), (int) $row->getAttribute('company_id'), (int) $row->getKey(), $index, $action, $event->getAttribute('decision_reason'));
            if ((int) $event->getAttribute('revision') !== $index + 1 || $event->getAttribute('previous_hash') !== $previous || $event->getAttribute('binding_hash') !== $bindingHash
                || $event->getAttribute('from_state') !== $state || $event->getAttribute('to_state') !== $expectedState
                || ! hash_equals((string) $event->getAttribute('payload_hash'), $this->hash->hash($this->eventData($event)))
                || ! hash_equals((string) $event->getAttribute('command_hash'), $expectedCommand)
                || ! is_array($result) || ($result['request_id'] ?? null) !== (int) $row->getKey() || ($result['revision'] ?? null) !== $index + 1
                || ($result['state'] ?? null) !== $expectedState || ($result['action'] ?? null) !== $action
                || ($index === 0 && ($action !== 'create' || $event->getAttribute('key_hash') !== $row->getAttribute('create_key_hash') || $event->getAttribute('command_hash') !== $row->getAttribute('create_command_hash')))) {
                $this->policy->fail('Cancellation transition or command evidence changed.');
            }
            $previous = (string) $event->getAttribute('payload_hash');
            $state = $expectedState;
        }
        $claims = DB::table('leave_cancellation_claims')->where('company_id', $row->getAttribute('company_id'))->where('request_id', $row->getKey())->where('leave_request_id', $row->getAttribute('leave_request_id'))->count();
        $compensations = DB::table('leave_cancellation_compensations')->where('company_id', $row->getAttribute('company_id'))->where('request_id', $row->getKey())->count();
        if ($compensations !== ($state === 'posted' ? 1 : 0)) {
            $this->policy->fail('Cancellation application membership is incomplete.');
        }
        if ($state !== $row->getAttribute('state') || $claims !== (in_array($state, ['draft', 'pending', 'approved'], true) ? 1 : 0)) {
            $this->policy->fail('Cancellation state or active claim differs from its history.');
        }
    }

    private function target(string $from, string $action): string
    {
        if ($action === 'post' && $from === 'approved') {
            return 'posted';
        }
        if ($action === 'submit' && $from === 'draft') {
            return 'pending';
        }
        if ($action === 'approve' && $from === 'pending') {
            return 'approved';
        }
        if ($action === 'reject' && $from === 'pending') {
            return 'rejected';
        }
        if ($action === 'withdraw' && in_array($from, ['draft', 'pending', 'approved'], true)) {
            return 'withdrawn';
        }
        $this->policy->fail('This cancellation review transition is not allowed.');
    }

    /** @return array<string, mixed> */
    private function binding(LeaveCancellationRequest $row): array
    {
        $data = [];
        foreach (['company_id', 'id', 'leave_request_id', 'approval_request_id', 'maker_id', 'reviewer_id'] as $field) {
            $data[$field] = (int) $row->getAttribute($field);
        }
        foreach (['reason', 'source_snapshot', 'source_hash', 'reviewer_snapshot', 'reviewer_hash', 'create_key_hash', 'create_command_hash'] as $field) {
            $data[$field] = $row->getAttribute($field);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function eventData(LeaveCancellationEvent $event): array
    {
        $data = [];
        foreach (['company_id', 'request_id', 'revision', 'actor_id'] as $field) {
            $data[$field] = (int) $event->getAttribute($field);
        }
        foreach (['action', 'from_state', 'to_state', 'decision_reason', 'key_hash', 'command_hash', 'binding_hash', 'result_snapshot', 'previous_hash'] as $field) {
            $data[$field] = $event->getAttribute($field);
        }
        $data['occurred_at'] = $event->getAttribute('occurred_at')->format('Y-m-d H:i:s');

        return $data;
    }

    private function createHash(int $actor, int $company, int $leaveId, int $nativeRevision, int $reviewer, string $reason): string
    {
        return $this->hash->hash(['actor' => $actor, 'company' => $company, 'leave_id' => $leaveId, 'native_revision' => $nativeRevision, 'reviewer' => $reviewer, 'reason' => $reason, 'action' => 'create']);
    }

    private function actionHash(int $actor, int $company, int $id, int $revision, string $action, ?string $reason): string
    {
        return $this->hash->hash(['actor' => $actor, 'company' => $company, 'request' => $id, 'revision' => $revision, 'action' => $action, 'reason' => $reason]);
    }
}
