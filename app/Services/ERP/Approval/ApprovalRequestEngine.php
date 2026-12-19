<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\Approval\ApprovalAction;
use App\Models\Approval\ApprovalActiveClaim;
use App\Models\Approval\ApprovalAssignment;
use App\Models\Approval\ApprovalCommand;
use App\Models\Approval\ApprovalRequest;
use App\Models\Approval\ApprovalRequestStep;
use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Same-connection transaction coordinator for allowlisted source adapters. */
final class ApprovalRequestEngine
{
    public function __construct(private readonly ApprovalAdapterRegistry $registry, private readonly ApprovalWorkflowResolver $resolver, private readonly ApprovalWorkflowPolicy $policy, private readonly ApprovalPayload $payload, private readonly ApprovalRequestEvidence $evidence, private readonly ApprovalWorkflowAccess $access) {}

    /** @return array<string, mixed> */
    public function submit(User $actor, int $companyId, string $sourceType, int $sourceId, int $sourceRevision, string $key, ?string $reason = null): array
    {
        $reason = $this->reason('submit', $reason);
        $keyHash = $this->key($key);
        $hash = $this->payload->hash(['actor' => (int) $actor->getKey(), 'company' => $companyId, 'source_type' => $sourceType, 'source_id' => $sourceId, 'source_revision' => $sourceRevision, 'action' => 'submit', 'reason' => $reason]);
        $adapter = $this->registry->get($sourceType);
        $adapter->authorize($actor, $companyId, $sourceId, 'view');

        return DB::transaction(function () use ($actor, $companyId, $sourceType, $sourceId, $sourceRevision, $reason, $keyHash, $hash, $adapter): array {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $adapter->authorize($actor, $companyId, $sourceId, 'view');
            $source = $adapter->lock($actor, $companyId, $sourceId);
            $this->identity($source, $companyId, $sourceType, $sourceId);
            $requests = ApprovalRequest::query()->where('company_id', $companyId)->where('source_type', $sourceType)->where('source_id', $sourceId)->select('id');
            $previous = ApprovalCommand::query()->where('company_id', $companyId)->whereIn('request_id', $requests)->where('key_hash', $keyHash)->limit(2)->get();
            if ($previous->count() > 1) {
                $this->policy->fail('Submission command identity is ambiguous.');
            }
            $command = $previous->first();
            if ($command !== null) {
                $request = ApprovalRequest::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($command->getAttribute('request_id'));

                return $this->replay($actor, $adapter, $request, $command, $hash);
            }
            // Existing incomplete history must never be repaired by a new submission key.
            $priorRequests = ApprovalRequest::query()->where('company_id', $companyId)->where('source_type', $sourceType)->where('source_id', $sourceId)->orderBy('id')->limit(101)->lockForUpdate()->get();
            if ($priorRequests->count() > 100) {
                $this->policy->fail('Submission history exceeds the review limit.');
            }
            foreach ($priorRequests as $prior) {
                $this->evidence->verify($prior);
                $this->nativeHistory($actor, $adapter, $prior);
                if ($prior->getAttribute('state') === 'pending') {
                    $this->policy->fail('An active approval request already exists.');
                }
            }
            $adapter->authorize($actor, $companyId, $sourceId, 'submit');
            $adapter->assertAction($actor, $source, 'submit');
            if ($source->revision !== $sourceRevision) {
                $this->policy->fail('Source revision changed. Reload before submission.');
            }
            $resolution = $this->resolver->resolveForLeaveSubmission($actor, $companyId, $source->businessDate, $source->facts);
            $cycle = $priorRequests->count() + 1;
            $time = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
            $binding = ['company_id' => $companyId, 'version_id' => $resolution['policy_snapshot']['version_id'], 'source_type' => $sourceType, 'source_id' => $sourceId, 'submission_cycle' => $cycle, 'source_revision' => $sourceRevision, 'source_hash' => $source->hash($this->payload), 'maker_id' => $source->makerId, 'last_editor_id' => $source->lastEditorId, 'submitted_by' => (int) $actor->getKey(), 'submitted_at' => $time];
            $policy = ['schema' => 'approval-capture.v1', 'binding' => $binding, 'resolution' => $resolution];
            $request = ApprovalRequest::query()->create([...$binding, 'policy_snapshot' => $policy, 'policy_hash' => $this->payload->hash($policy)]);
            foreach ($resolution['resolved_steps'] as $index => $resolved) {
                $step = ApprovalRequestStep::query()->create(['company_id' => $companyId, 'request_id' => $request->getKey(), 'sequence' => $resolved['sequence'], 'state' => $index === 0 ? 'pending' : 'waiting', 'policy_snapshot' => $resolved]);
                foreach ($resolved['user_ids'] as $userId) {
                    ApprovalAssignment::query()->create(['company_id' => $companyId, 'request_id' => $request->getKey(), 'request_step_id' => $step->getKey(), 'user_id' => $userId, 'permission' => $resolved['permission'], 'assigned_at' => $time]);
                }
            }
            ApprovalActiveClaim::query()->create(['company_id' => $companyId, 'source_type' => $sourceType, 'source_id' => $sourceId, 'request_id' => $request->getKey(), 'claimed_at' => $time]);
            $this->applyAdapter($adapter, $actor, $source, 'submit', (int) $request->getKey(), $keyHash, $hash, $reason);

            return $this->record($actor, $request->refresh(), 'submit', null, $keyHash, $hash, $reason, 'submit');
        });
    }

    /** @return array<string, mixed> */
    public function act(User $actor, int $companyId, int $requestId, int $revision, string $action, string $key, ?string $reason = null): array
    {
        if (! in_array($action, ['approve', 'reject', 'return', 'cancel'], true)) {
            $this->policy->fail('Unsupported approval request action.');
        }
        $reason = $this->reason($action, $reason);
        $keyHash = $this->key($key);
        $hash = $this->payload->hash(['actor' => (int) $actor->getKey(), 'company' => $companyId, 'request' => $requestId, 'revision' => $revision, 'action' => $action, 'reason' => $reason]);
        $header = ApprovalRequest::query()->where('company_id', $companyId)->findOrFail($requestId);
        $adapter = $this->registry->get((string) $header->getAttribute('source_type'));
        $sourceId = (int) $header->getAttribute('source_id');
        $adapter->authorize($actor, $companyId, $sourceId, 'view');

        return DB::transaction(function () use ($actor, $companyId, $requestId, $revision, $action, $reason, $keyHash, $hash, $adapter, $sourceId): array {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $adapter->authorize($actor, $companyId, $sourceId, 'view');
            $source = $adapter->lock($actor, $companyId, $sourceId);
            $request = ApprovalRequest::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($requestId);
            $this->identity($source, $companyId, (string) $request->getAttribute('source_type'), (int) $request->getAttribute('source_id'));
            $policy = $this->evidence->verify($request);
            $this->nativeHistory($actor, $adapter, $request);
            $command = ApprovalCommand::query()->where('company_id', $companyId)->where('request_id', $requestId)->where('key_hash', $keyHash)->first();
            if ($command !== null) {
                return $this->replay($actor, $adapter, $request, $command, $hash);
            }
            if ($request->getAttribute('state') !== 'pending' || (int) $request->getAttribute('revision') !== $revision) {
                $this->policy->fail('Request is terminal or its revision changed.');
            }
            if (! hash_equals((string) $request->getAttribute('source_hash'), $source->hash($this->payload))) {
                $this->policy->fail('Source content changed. Existing review authority cannot be used.');
            }
            $adapter->authorize($actor, $companyId, $sourceId, $action);
            $adapter->assertAction($actor, $source, $action);
            $steps = ApprovalRequestStep::query()->where('company_id', $companyId)->where('request_id', $requestId)->orderBy('sequence')->lockForUpdate()->get();
            $pending = $steps->where('state', 'pending');
            if ($pending->count() !== 1) {
                $this->policy->fail('Exactly one active step is required.');
            }
            $step = $pending->first();
            if ($step === null) {
                $this->policy->fail('Active step is missing.');
            }
            $rule = $step->getAttribute('policy_snapshot');
            if ($action !== 'cancel') {
                $userId = (int) $actor->getKey();
                $excluded = [(int) $request->getAttribute('maker_id'), (int) $request->getAttribute('last_editor_id'), $policy['resolution']['facts']['employee_user_id']];
                if (! in_array($userId, $rule['user_ids'], true) || in_array($userId, $excluded, true) || ! $this->access->eligible($userId, $companyId, $rule['permission'])) {
                    throw new AuthorizationException('Only a currently eligible independent assigned reviewer may decide this step.');
                }
            }
            $time = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
            $target = match ($action) {
                'reject' => 'rejected', 'return' => 'returned', 'cancel' => 'cancelled', default => 'pending',
            };
            $nativeAction = $action;
            if ($action === 'approve') {
                $step->fill(['state' => 'approved', 'revision' => (int) $step->getAttribute('revision') + 1, 'decided_at' => $time])->save();
                $next = $steps->firstWhere('sequence', (int) $step->getAttribute('sequence') + 1);
                if ($next === null) {
                    $target = 'approved';
                } else {
                    $next->fill(['state' => 'pending', 'revision' => (int) $next->getAttribute('revision') + 1])->save();
                    $nativeAction = null;
                }
            } else {
                foreach ($steps as $candidate) {
                    if (in_array($candidate->getAttribute('state'), ['pending', 'waiting'], true)) {
                        $state = $candidate->getKey() === $step->getKey() ? $target : 'cancelled';
                        $candidate->fill(['state' => $state, 'revision' => (int) $candidate->getAttribute('revision') + 1, 'decided_at' => $time])->save();
                    }
                }
            }
            if ($nativeAction !== null) {
                $this->applyAdapter($adapter, $actor, $source, $nativeAction, $requestId, $keyHash, $hash, $reason);
            }
            $request->fill(['state' => $target, 'revision' => $revision + 1, 'completed_at' => $target === 'pending' ? null : $time])->save();
            if ($target !== 'pending') {
                ApprovalActiveClaim::query()->where('company_id', $companyId)->where('request_id', $requestId)->delete();
            }

            return $this->record($actor, $request->refresh(), $action, 'pending', $keyHash, $hash, $reason, $nativeAction);
        });
    }

    private function applyAdapter(ApprovalSourceAdapter $adapter, User $actor, ApprovalSourceSnapshot $source, string $action, int $requestId, string $keyHash, string $commandHash, ?string $reason): void
    {
        if ($adapter instanceof ApprovalReasonAwareSourceAdapter) {
            $adapter->applyWithReason($actor, $source, $action, $requestId, $keyHash, $commandHash, $reason);
        } else {
            $adapter->apply($actor, $source, $action, $requestId, $keyHash, $commandHash);
        }
    }

    /** @return array<string, mixed> */
    private function record(User $actor, ApprovalRequest $request, string $action, ?string $from, string $keyHash, string $commandHash, ?string $reason, ?string $nativeAction): array
    {
        $company = (int) $request->getAttribute('company_id');
        $prior = ApprovalAction::query()->where('company_id', $company)->where('request_id', $request->getKey())->orderByDesc('sequence')->first();
        $result = ['request_id' => (int) $request->getKey(), 'state' => (string) $request->getAttribute('state'), 'revision' => (int) $request->getAttribute('revision'), 'action' => $action, 'native_action' => $nativeAction, 'command_key_hash' => $keyHash, 'command_hash' => $commandHash];
        $row = new ApprovalAction(['company_id' => $company, 'request_id' => $request->getKey(), 'sequence' => (int) $request->getAttribute('revision'), 'actor_id' => $actor->getKey(), 'action' => $action, 'from_state' => $from, 'to_state' => $request->getAttribute('state'), 'request_revision' => (int) $request->getAttribute('revision'), 'command_key_hash' => $keyHash, 'command_hash' => $commandHash, 'previous_hash' => $prior?->getAttribute('payload_hash'), 'reason' => $reason, 'occurred_at' => CarbonImmutable::now('UTC'), 'evidence' => ['policy_hash' => $request->getAttribute('policy_hash'), 'state' => $this->evidence->state($request), 'result' => $result]]);
        $row->setAttribute('payload_hash', $this->payload->hash($this->evidence->actionPayload($row)));
        $row->save();
        ApprovalCommand::query()->create(['company_id' => $company, 'request_id' => $request->getKey(), 'actor_id' => $actor->getKey(), 'key_hash' => $keyHash, 'command_hash' => $commandHash, 'result_snapshot' => $result, 'occurred_at' => CarbonImmutable::now('UTC')]);
        $this->evidence->verify($request);
        $this->nativeHistory($actor, $this->registry->get((string) $request->getAttribute('source_type')), $request);

        return $result;
    }

    /** @return array<string, mixed> */
    private function replay(User $actor, ApprovalSourceAdapter $adapter, ApprovalRequest $request, ApprovalCommand $command, string $hash): array
    {
        $this->evidence->verify($request);
        $this->nativeHistory($actor, $adapter, $request);
        if (! hash_equals((string) $command->getAttribute('command_hash'), $hash)) {
            $this->policy->fail('This idempotency key was used for a different command.');
        }
        $result = $command->getAttribute('result_snapshot');
        $adapter->verifyReplay($actor, (int) $request->getAttribute('company_id'), (int) $request->getAttribute('source_id'), $result);

        return $result;
    }

    private function identity(ApprovalSourceSnapshot $source, int $company, string $type, int $id): void
    {
        if ($source->companyId !== $company || $source->sourceType !== $type || $source->sourceId !== $id || $source->revision < 1 || $source->makerId < 1 || $source->lastEditorId < 1
            || ($source->facts['maker_id'] ?? null) !== $source->makerId || ($source->facts['last_editor_id'] ?? null) !== $source->lastEditorId) {
            $this->policy->fail('Locked source identity and facts disagree.');
        }
    }

    private function nativeHistory(User $actor, ApprovalSourceAdapter $adapter, ApprovalRequest $request): void
    {
        foreach (ApprovalCommand::query()->where('company_id', $request->getAttribute('company_id'))->where('request_id', $request->getKey())->get() as $command) {
            $result = $command->getAttribute('result_snapshot');
            if (! is_array($result)) {
                $this->policy->fail('Native approval command evidence is malformed.');
            }
            $adapter->verifyReplay($actor, (int) $request->getAttribute('company_id'), (int) $request->getAttribute('source_id'), $result);
        }
    }

    private function key(string $key): string
    {
        if (! preg_match('/\A[A-Za-z0-9_-]{16,100}\z/', $key)) {
            $this->policy->fail('Use a unique 16–100 character command key.');
        }

        return hash('sha256', $key);
    }

    private function reason(string $action, ?string $reason): ?string
    {
        $reason = $reason === null ? null : trim($reason);
        if (($reason !== null && mb_strlen($reason) > 2000) || (in_array($action, ['reject', 'return', 'cancel'], true) && ($reason === null || $reason === ''))) {
            $this->policy->fail('Provide a reason of at most 2000 characters for this action.');
        }

        return $reason === '' ? null : $reason;
    }
}
