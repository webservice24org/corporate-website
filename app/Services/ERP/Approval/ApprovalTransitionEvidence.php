<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\Approval\ApprovalAction;
use DateTimeImmutable;

/** Rebuilds the expected decision state using the policy captured at submission. */
final class ApprovalTransitionEvidence
{
    public function __construct(
        private readonly ApprovalPayload $payload,
        private readonly ApprovalWorkflowPolicy $policy,
    ) {}

    /**
     * @param array<string, mixed> $binding
     * @param list<array{sequence: int, user_ids: list<int>}> $rules
     * @param iterable<ApprovalAction> $actions
     */
    public function verify(array $binding, ?int $employeeUserId, array $rules, iterable $actions): void
    {
        /** @var list<array{sequence: int, state: string, revision: int, decided_at: string|null}> $steps */
        $steps = [];
        foreach ($rules as $index => $rule) {
            $steps[] = [
                'sequence' => $rule['sequence'],
                'state' => $index === 0 ? 'pending' : 'waiting',
                'revision' => 1,
                'decided_at' => null,
            ];
        }

        $state = null;
        $completedAt = null;
        $active = 0;
        foreach ($actions as $event) {
            $action = (string) $event->getAttribute('action');
            $actor = (int) $event->getAttribute('actor_id');
            $revision = (int) $event->getAttribute('request_revision');
            $reason = $event->getAttribute('reason');
            $evidence = $event->getAttribute('evidence');
            if (($reason !== null && (! is_string($reason) || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 2000))
                || (in_array($action, ['reject', 'return', 'cancel'], true) && $reason === null)) {
                $this->policy->fail('Recorded approval reason does not match the command contract.');
            }
            if ($event->getAttribute('from_state') !== $state) {
                $this->policy->fail('Recorded approval action does not follow its previous state.');
            }

            $native = $action;
            if ($state === null) {
                if ($revision !== 1 || $action !== 'submit' || $actor !== $binding['submitted_by']) {
                    $this->policy->fail('Recorded submission does not match its captured submitter.');
                }
                $state = 'pending';
            } else {
                if ($state !== 'pending' || ! isset($steps[$active])) {
                    $this->policy->fail('Recorded approval action has no open review step.');
                }
                $this->reviewer($binding, $employeeUserId, $rules[$active], $action, $actor);
                $recorded = $evidence['state']['steps'][$active]['decided_at'] ?? null;
                if (! is_string($recorded)) {
                    $this->policy->fail('Recorded approval step decision time is missing.');
                }
                $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $recorded);
                if ($date === false || $date->format('Y-m-d H:i:s') !== $recorded) {
                    $this->policy->fail('Recorded approval decision time is invalid.');
                }
                // The engine captures the step decision before running the native transaction.
                // The action receipt has its own timestamp and may be recorded a second later.
                $steps[$active]['decided_at'] = $recorded;
                $steps[$active]['revision']++;
                if ($action === 'approve') {
                    $steps[$active]['state'] = 'approved';
                    $active++;
                    if (isset($steps[$active])) {
                        $steps[$active]['state'] = 'pending';
                        $steps[$active]['revision']++;
                        $native = null;
                    } else {
                        $state = 'approved';
                    }
                } else {
                    $state = match ($action) {
                        'reject' => 'rejected',
                        'return' => 'returned',
                        'cancel' => 'cancelled',
                        default => $this->policy->fail('Recorded approval action is unsupported.'),
                    };
                    $steps[$active]['state'] = $state;
                    for ($index = $active + 1; isset($steps[$index]); $index++) {
                        $steps[$index]['state'] = 'cancelled';
                        $steps[$index]['revision']++;
                        $steps[$index]['decided_at'] = $recorded;
                    }
                }
                $completedAt = $state === 'pending' ? null : $recorded;
            }
            $result = $evidence['result'];
            $expected = ['state' => $state, 'revision' => $revision, 'completed_at' => $completedAt, 'steps' => $steps];
            if ($event->getAttribute('to_state') !== $state || ($result['state'] ?? null) !== $state
                || ! array_key_exists('native_action', $result) || $result['native_action'] !== $native
                || ! hash_equals($this->payload->hash($expected), $this->payload->hash($evidence['state']))) {
                $this->policy->fail('Recorded approval outcome does not follow the captured review steps.');
            }

            $base = ['actor' => $actor, 'company' => $binding['company_id'], 'action' => $action, 'reason' => $reason];
            $input = $action === 'submit' ? [
                ...$base,
                'source_type' => $binding['source_type'],
                'source_id' => $binding['source_id'],
                'source_revision' => $binding['source_revision'],
            ] : [...$base, 'request' => (int) $event->getAttribute('request_id'), 'revision' => $revision - 1];
            if (! hash_equals($this->payload->hash($input), (string) $event->getAttribute('command_hash'))) {
                $this->policy->fail('Recorded approval command does not match its captured input.');
            }
        }
    }

    /**
     * @param array<string, mixed> $binding
     * @param array{sequence: int, user_ids: list<int>} $rule
     */
    private function reviewer(array $binding, ?int $employeeUserId, array $rule, string $action, int $actor): void
    {
        if ($action === 'cancel') {
            // Cancellation authority is checked by the source adapter; it is not a review assignment.
            return;
        }

        if (! in_array($action, ['approve', 'reject', 'return'], true) || ! in_array($actor, $rule['user_ids'], true)
            || in_array($actor, [$binding['maker_id'], $binding['last_editor_id'], $employeeUserId], true)) {
            $this->policy->fail('Recorded approval decision does not match its captured independent reviewer.');
        }
    }
}
