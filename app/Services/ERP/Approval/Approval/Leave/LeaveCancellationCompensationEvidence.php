<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval\Leave;

use App\Models\Approval\ApprovalRequest;
use App\Models\Approval\LeaveCancellationCompensation;
use App\Models\Approval\LeaveCancellationEvent;
use App\Models\Approval\LeaveCancellationRequest;
use App\Models\EmployeeLeaveRequest;
use App\Models\LeaveDecisionEvent;
use App\Services\ERP\Approval\ApprovalPayload;
use App\Services\ERP\Approval\ApprovalWorkflowPolicy;
use App\Services\Leave\LeaveDecisionEvidence;

/** Does not call source adapters: safe for original approval replay verification. */
final class LeaveCancellationCompensationEvidence
{
    public function __construct(private readonly LeaveCancellationHistory $history, private readonly LeaveCancellationAttendanceEvidence $attendance, private readonly LeaveDecisionEvidence $native, private readonly ApprovalPayload $hash, private readonly ApprovalWorkflowPolicy $policy) {}

    public function verify(EmployeeLeaveRequest $leave, ApprovalRequest $approval): LeaveCancellationCompensation
    {
        $company = (int) $leave->getAttribute('company_id');
        $receipt = LeaveCancellationCompensation::query()->where('company_id', $company)->where('leave_request_id', $leave->getKey())->first();
        if ($receipt === null || ! hash_equals((string) $receipt->getAttribute('payload_hash'), $this->hash->hash($this->data($receipt)))) {
            $this->policy->fail('Cancellation compensation receipt is missing or changed.');
        }
        $request = LeaveCancellationRequest::query()->where('company_id', $company)->findOrFail($receipt->getAttribute('request_id'));
        $this->history->verify($request);
        $this->native->verify($leave);
        $source = $request->getAttribute('source_snapshot');
        $review = LeaveCancellationEvent::query()->where('company_id', $company)->where('request_id', $request->getKey())->findOrFail($receipt->getAttribute('review_event_id'));
        $post = LeaveCancellationEvent::query()->where('company_id', $company)->where('request_id', $request->getKey())->findOrFail($receipt->getAttribute('post_event_id'));
        $event = LeaveDecisionEvent::query()->where('company_id', $company)->where('leave_request_id', $leave->getKey())->findOrFail($receipt->getAttribute('native_event_id'));
        $original = LeaveDecisionEvent::query()->where('company_id', $company)->where('leave_request_id', $leave->getKey())->findOrFail($source['native_event_id']);
        if ($request->getAttribute('state') !== 'posted' || $leave->getAttribute('status') !== 'cancelled' || $approval->getAttribute('state') !== 'approved'
            || (int) $request->getAttribute('leave_request_id') !== (int) $leave->getKey() || (int) $request->getAttribute('approval_request_id') !== (int) $approval->getKey() || (int) $receipt->getAttribute('approval_request_id') !== (int) $approval->getKey()
            || $source['approval_policy_hash'] !== $approval->getAttribute('policy_hash') || $source['approval_source_hash'] !== $approval->getAttribute('source_hash')
            || $source['company_id'] !== $company || $source['leave_request_id'] !== (int) $leave->getKey() || $source['approval_request_id'] !== (int) $approval->getKey()
            || (int) $original->getAttribute('state_revision') !== $source['native_state_revision'] || $original->getAttribute('action') !== 'approve' || $original->getAttribute('payload_hash') !== $source['native_event_hash']
            || $review->getAttribute('action') !== 'approve' || $review->getAttribute('to_state') !== 'approved' || (int) $review->getAttribute('actor_id') !== (int) $request->getAttribute('reviewer_id')
            || $post->getAttribute('action') !== 'post' || $post->getAttribute('from_state') !== 'approved' || $post->getAttribute('to_state') !== 'posted' || (int) $post->getAttribute('revision') !== (int) $request->getAttribute('revision')
            || (int) $post->getAttribute('revision') !== (int) $review->getAttribute('revision') + 1
            || $event->getAttribute('action') !== 'cancel' || $event->getAttribute('from_state') !== 'approved' || $event->getAttribute('to_state') !== 'cancelled'
            || (int) $event->getAttribute('state_revision') !== $source['native_state_revision'] + 1 || (int) $leave->getAttribute('state_revision') !== (int) $event->getAttribute('state_revision')
            || (int) $receipt->getAttribute('actor_id') !== (int) $event->getAttribute('actor_id') || (int) $receipt->getAttribute('actor_id') !== (int) $post->getAttribute('actor_id')
            || (int) $leave->getAttribute('cancelled_by') !== (int) $receipt->getAttribute('actor_id') || $leave->getAttribute('cancellation_reason') !== $request->getAttribute('reason')
            || $receipt->getAttribute('review_event_hash') !== $review->getAttribute('payload_hash') || $receipt->getAttribute('post_event_hash') !== $post->getAttribute('payload_hash') || $receipt->getAttribute('native_event_hash') !== $event->getAttribute('payload_hash')
            || $receipt->getAttribute('key_hash') !== $post->getAttribute('key_hash') || $receipt->getAttribute('command_hash') !== $post->getAttribute('command_hash')
            || $receipt->getAttribute('native_source_hash') !== $source['native_source_hash'] || $receipt->getAttribute('native_source_hash') !== $this->native->sourceHash($leave)) {
            $this->policy->fail('Cancellation compensation disagrees with original approval, independent review or native evidence.');
        }
        $this->balance($leave, $source['total_days'], $receipt->getAttribute('balance_evidence'));
        $this->attendance->verify($leave, $receipt->getAttribute('attendance_evidence'));

        return $receipt;
    }

    /** @return array<string, mixed> */
    public function data(LeaveCancellationCompensation $receipt): array
    {
        $data = [];
        foreach (['company_id', 'request_id', 'leave_request_id', 'approval_request_id', 'review_event_id', 'post_event_id', 'native_event_id', 'actor_id'] as $field) {
            $data[$field] = (int) $receipt->getAttribute($field);
        }
        foreach (['review_event_hash', 'post_event_hash', 'native_event_hash', 'native_source_hash', 'key_hash', 'command_hash', 'balance_evidence', 'attendance_evidence'] as $field) {
            $data[$field] = $receipt->getAttribute($field);
        }

        return $data;
    }

    /** @param array<string, mixed> $proof */
    public function balance(EmployeeLeaveRequest $leave, string $days, array $proof): void
    {
        $before = $proof['before'] ?? null;
        $after = $proof['after'] ?? null;
        if (! is_array($before) || ! is_array($after)) {
            $this->policy->fail('Cancellation balance observations are missing.');
        }
        foreach ([$before, $after] as $capture) {
            foreach (['used_days', 'pending_days'] as $field) {
                if (! is_string($capture[$field] ?? null) || ! preg_match('/\A\d{1,12}\.\d{2}\z/', $capture[$field])) {
                    $this->policy->fail('Cancellation balance evidence must use unsigned exact decimal strings.');
                }
            }
            if (($capture['company_id'] ?? null) !== (int) $leave->getAttribute('company_id') || ($capture['employee_id'] ?? null) !== (int) $leave->getAttribute('employee_id') || ($capture['leave_type_id'] ?? null) !== (int) $leave->getAttribute('leave_type_id') || ($capture['year'] ?? null) !== (int) $leave->getAttribute('start_date')->format('Y')) {
                $this->policy->fail('Cancellation balance identity differs from its source.');
            }
        }
        if (! preg_match('/\A\d{1,12}\.\d{2}\z/', $days) || bccomp($days, '0', 2) <= 0 || bccomp($before['used_days'], $days, 2) < 0
            || ($before['id'] ?? null) !== ($after['id'] ?? null) || ! is_int($before['id'] ?? null) || $before['id'] < 1
            || bccomp(bcsub($before['used_days'], $days, 2), $after['used_days'], 2) !== 0 || $before['pending_days'] !== $after['pending_days']) {
            $this->policy->fail('Cancellation balance compensation does not release exactly the approved days.');
        }
    }
}
