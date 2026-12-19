<?php

declare(strict_types=1);

namespace App\Services\Leave;

use App\Models\EmployeeLeaveRequest;
use App\Models\LeaveDecisionEvent;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalPayload;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class LeaveDecisionEvidence
{
    public function __construct(private readonly ApprovalPayload $hash) {}

    public function sourceHash(EmployeeLeaveRequest $row): string
    {
        $data = [];
        foreach (['company_id', 'employee_id', 'leave_type_id', 'created_by', 'last_edited_by', 'content_revision'] as $field) {
            $value = $row->getAttribute($field);
            $data[$field] = $value === null ? null : (int) $value;
        }
        foreach (['start_date', 'end_date'] as $field) {
            $data[$field] = $row->getAttribute($field)->format('Y-m-d');
        }
        foreach (['duration_type', 'half_day_period', 'total_days', 'reason', 'attachment', 'attachment_disk', 'attachment_hash'] as $field) {
            $data[$field] = $row->getAttribute($field);
        }

        // Preserve hashes of pre-pilot history when the new marker is null.
        if ($row->getAttribute('approval_activation_id') !== null) {
            $data['approval_activation_id'] = (int) $row->getAttribute('approval_activation_id');
        }

        return $this->hash->hash($data);
    }

    public function verify(EmployeeLeaveRequest $row): void
    {
        $events = LeaveDecisionEvent::query()->where('company_id', $row->getAttribute('company_id'))->where('leave_request_id', $row->getKey())->orderBy('state_revision')->limit(101)->get();
        if ($events->isEmpty()) {
            if ($row->getAttribute('created_by') === null && (int) $row->getAttribute('state_revision') === 1) {
                return;
            }
            $this->fail();
        }
        if ($events->count() > 100) {
            $this->fail();
        }
        $first = $events->first();
        $start = $row->getAttribute('created_by') === null ? 2 : 1;
        if ((int) $first->getAttribute('state_revision') !== $start || $events->count() !== (int) $row->getAttribute('state_revision') - $start + 1) {
            $this->fail();
        }
        $previous = null;
        $state = null;
        foreach ($events as $index => $event) {
            if ((int) $event->getAttribute('state_revision') !== $start + $index || $event->getAttribute('previous_hash') !== $previous
                || ! hash_equals((string) $event->getAttribute('payload_hash'), $this->hash->hash($this->data($event)))
                || ($index > 0 && $event->getAttribute('from_state') !== $state) || $event->getAttribute('source_hash') !== $this->sourceHash($row)) {
                $this->fail();
            }
            $previous = (string) $event->getAttribute('payload_hash');
            $state = $event->getAttribute('to_state');
        }
        $last = $events->last();
        if ($state !== $row->getAttribute('status') || $last->getAttribute('state_hash') !== $this->stateHash($row)) {
            $this->fail();
        }
    }

    public function record(User $actor, EmployeeLeaveRequest $row, string $action, ?string $from): void
    {
        $previous = LeaveDecisionEvent::query()->where('company_id', $row->getAttribute('company_id'))->where('leave_request_id', $row->getKey())->orderByDesc('state_revision')->first();
        $event = new LeaveDecisionEvent(['company_id' => $row->getAttribute('company_id'), 'leave_request_id' => $row->getKey(), 'state_revision' => $row->getAttribute('state_revision'), 'actor_id' => $actor->getKey(), 'action' => $action, 'from_state' => $from, 'to_state' => $row->getAttribute('status'), 'source_hash' => $this->sourceHash($row), 'state_hash' => $this->stateHash($row), 'previous_hash' => $previous?->getAttribute('payload_hash'), 'occurred_at' => CarbonImmutable::now('UTC')]);
        $event->setAttribute('payload_hash', $this->hash->hash($this->data($event)));
        $event->save();
        $this->verify($row);
    }

    /** @return array<string, mixed> */
    private function data(LeaveDecisionEvent $event): array
    {
        return ['company_id' => (int) $event->getAttribute('company_id'), 'leave_request_id' => (int) $event->getAttribute('leave_request_id'), 'state_revision' => (int) $event->getAttribute('state_revision'), 'actor_id' => (int) $event->getAttribute('actor_id'), 'action' => $event->getAttribute('action'), 'from_state' => $event->getAttribute('from_state'), 'to_state' => $event->getAttribute('to_state'), 'source_hash' => $event->getAttribute('source_hash'), 'state_hash' => $event->getAttribute('state_hash'), 'previous_hash' => $event->getAttribute('previous_hash'), 'occurred_at' => $event->getAttribute('occurred_at')->format('Y-m-d H:i:s')];
    }

    private function stateHash(EmployeeLeaveRequest $row): string
    {
        $data = ['status' => $row->getAttribute('status'), 'state_revision' => (int) $row->getAttribute('state_revision')];
        foreach (['approved_by', 'rejected_by', 'cancelled_by'] as $field) {
            $data[$field] = $row->getAttribute($field) === null ? null : (int) $row->getAttribute($field);
        }
        foreach (['approved_at', 'rejected_at', 'cancelled_at', 'rejection_reason', 'cancellation_reason'] as $field) {
            $data[$field] = $row->getRawOriginal($field);
        }

        return $this->hash->hash($data);
    }

    private function fail(): never
    {
        throw ValidationException::withMessages(['leave' => 'Leave content or decision history changed. Review evidence before proceeding.']);
    }
}
