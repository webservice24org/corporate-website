<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\Approval\ApprovalDefinition;
use App\Models\Approval\ApprovalLeavePilot;
use App\Models\Approval\ApprovalLeavePilotEvent;
use App\Models\Approval\ApprovalVersion;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Stages evidence only. No activation state, engine binding or native interception. */
final class ApprovalLeavePilotService
{
    public function __construct(
        private readonly ApprovalWorkflowAccess $access,
        private readonly ApprovalWorkflowPublication $publication,
        private readonly ApprovalConfigurationHistory $configuration,
        private readonly ApprovalPayload $hash,
        private readonly ApprovalWorkflowPolicy $policy,
    ) {}

    /** @return array<string, mixed> */
    public function preview(User $actor, int $companyId, int $versionId): array
    {
        $this->access->authorize($actor, $companyId, 'erp.approval-workflows.view');

        return DB::transaction(function () use ($actor, $companyId, $versionId): array {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $this->access->authorize($actor, $companyId, 'erp.approval-workflows.view');

            return $this->binding($companyId, $versionId);
        });
    }

    public function prepare(User $actor, int $companyId, int $versionId, int $revision, string $expectedHash, string $reason): ApprovalLeavePilot
    {
        $this->access->authorize($actor, $companyId, 'erp.approval-workflows.view');
        $this->access->authorize($actor, $companyId, 'erp.approval-workflows.manage');
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($actor, $companyId, $versionId, $revision, $expectedHash, $reason): ApprovalLeavePilot {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $this->access->authorize($actor, $companyId, 'erp.approval-workflows.view');
            $this->access->authorize($actor, $companyId, 'erp.approval-workflows.manage');
            $pilot = ApprovalLeavePilot::query()->where('company_id', $companyId)->where('source_type', ApprovalWorkflowPolicy::SOURCE)->lockForUpdate()->first();
            if ($pilot !== null) {
                $this->verify($pilot);
            }
            if ($revision !== ($pilot === null ? 0 : (int) $pilot->getAttribute('revision'))) {
                $this->policy->fail('Pilot revision changed. Reload before preparing.');
            }
            $binding = $this->binding($companyId, $versionId);
            $actualHash = $this->hash->hash($binding);
            if (! hash_equals($actualHash, $expectedHash)) {
                $this->policy->fail('Workflow or reviewer bindings changed. Open a fresh preview before preparing.');
            }
            $pilot ??= new ApprovalLeavePilot(['company_id' => $companyId, 'source_type' => ApprovalWorkflowPolicy::SOURCE]);
            $pilot->fill(['version_id' => $versionId, 'state' => 'prepared', 'revision' => $revision + 1, 'binding_snapshot' => $binding, 'binding_hash' => $actualHash, 'updated_by' => $actor->getKey()]);
            $pilot->save();
            $this->record($actor, $pilot->refresh(), 'prepare', $reason);

            return $pilot;
        });
    }

    public function withdraw(User $actor, int $companyId, int $revision, string $reason): ApprovalLeavePilot
    {
        $this->access->authorize($actor, $companyId, 'erp.approval-workflows.view');
        $this->access->authorize($actor, $companyId, 'erp.approval-workflows.manage');
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($actor, $companyId, $revision, $reason): ApprovalLeavePilot {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $this->access->authorize($actor, $companyId, 'erp.approval-workflows.view');
            $this->access->authorize($actor, $companyId, 'erp.approval-workflows.manage');
            $pilot = ApprovalLeavePilot::query()->where('company_id', $companyId)->where('source_type', ApprovalWorkflowPolicy::SOURCE)->lockForUpdate()->firstOrFail();
            $this->verify($pilot);
            if ((int) $pilot->getAttribute('revision') !== $revision || $pilot->getAttribute('state') !== 'prepared') {
                $this->policy->fail('Pilot is already withdrawn or its revision changed.');
            }
            // Withdrawal must remain possible after a workflow/reviewer loses eligibility.
            $pilot->fill(['state' => 'withdrawn', 'revision' => $revision + 1, 'updated_by' => $actor->getKey()])->save();
            $this->record($actor, $pilot->refresh(), 'withdraw', $reason);

            return $pilot;
        });
    }

    /** Authorized callers only; verifies stored history without claiming current readiness. */
    public function verify(ApprovalLeavePilot $pilot): void
    {
        $rows = ApprovalLeavePilotEvent::query()->where('company_id', $pilot->getAttribute('company_id'))->where('pilot_id', $pilot->getKey())->orderBy('revision')->limit(201)->get();
        if ($rows->isEmpty() || $rows->count() > 200 || $rows->count() !== (int) $pilot->getAttribute('revision')) {
            $this->policy->fail('Pilot preparation history is missing or incomplete. No history will be recreated.');
        }
        $previous = null;
        foreach ($rows as $index => $event) {
            $payload = $event->getAttribute('payload');
            if ((int) $event->getAttribute('revision') !== $index + 1 || $event->getAttribute('previous_hash') !== $previous
                || ! hash_equals((string) $event->getAttribute('payload_hash'), $this->hash->hash($this->event($event)))
                || ! is_array($payload) || ($payload['state'] ?? null) !== ($event->getAttribute('action') === 'prepare' ? 'prepared' : 'withdrawn')
                || ! in_array($event->getAttribute('action'), ['prepare', 'withdraw'], true)) {
                $this->policy->fail('Pilot preparation history changed.');
            }
            $previous = (string) $event->getAttribute('payload_hash');
        }
        $last = $rows->last();
        if ($this->hash->hash($last->getAttribute('payload')) !== $this->hash->hash($this->header($pilot))
            || ! hash_equals((string) $pilot->getAttribute('binding_hash'), $this->hash->hash($pilot->getAttribute('binding_snapshot')))) {
            $this->policy->fail('Pilot header or captured bindings differ from their evidence.');
        }
    }

    /** @param array<string, mixed> $binding */
    public function fingerprint(array $binding): string
    {
        return $this->hash->hash($binding);
    }

    /** Internal enrollment check. Caller must authorize native company access and hold its company lock.
     * @return array<string, mixed>
     */
    public function bindingForEnrollment(int $companyId, int $versionId): array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Enrollment binding checks require a company transaction.');
        }

        return $this->binding($companyId, $versionId);
    }

    /** Called under company lock. @return array<string, mixed> */
    private function binding(int $companyId, int $versionId): array
    {
        $version = ApprovalVersion::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($versionId);
        $definition = ApprovalDefinition::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($version->getAttribute('definition_id'));
        $this->configuration->verify($definition);
        if ($definition->getAttribute('enabled') !== true) {
            $this->policy->fail('Enable the workflow definition before preparing its pilot.');
        }
        $snapshot = $this->publication->verified($version);
        $ids = [];
        foreach ($snapshot['steps'] as $step) {
            foreach ($step['user_ids'] as $id) {
                $ids[$id] = $id;
            }
        }
        sort($ids, SORT_NUMERIC);
        $reviewers = [];
        foreach ($ids as $id) {
            $user = User::query()->findOrFail($id);
            $employees = Employee::query()->where('company_id', $companyId)->where('user_id', $id)->where('employment_status', 'active')->orderBy('id')->lockForUpdate()->get(['id']);
            if ($employees->isEmpty() || ! $user->can('erp.leave-requests.approve') || ! $user->can('erp.leave-requests.view') || ! $user->can('erp.approval-inbox.view')) {
                $this->policy->fail('Every pilot reviewer needs active company employment, native leave view/approve and approval inbox permission.');
            }
            $employeeIds = [];
            foreach ($employees as $employee) {
                $employeeIds[] = (int) $employee->getKey();
            }
            $reviewers[] = ['user_id' => $id, 'employee_ids' => $employeeIds, 'can_view_leave' => true, 'can_approve_leave' => true, 'can_view_inbox' => true, 'can_reject_leave' => $user->can('erp.leave-requests.reject')];
        }

        return ['schema' => 'approval-leave-pilot-preparation.v1', 'company_id' => $companyId, 'source_type' => ApprovalWorkflowPolicy::SOURCE,
            'definition_id' => (int) $definition->getKey(), 'definition_revision' => (int) $definition->getAttribute('revision'),
            'version_id' => $versionId, 'version_hash' => (string) $version->getAttribute('payload_hash'),
            'published_by' => (int) $version->getAttribute('published_by'), 'published_at' => $version->getRawOriginal('published_at'),
            'policy' => $snapshot, 'reviewer_bindings' => $reviewers, 'activation_available' => false];
    }

    private function record(User $actor, ApprovalLeavePilot $pilot, string $action, string $reason): void
    {
        if ((int) $pilot->getAttribute('revision') > 200) {
            $this->policy->fail('Pilot review history requires archival planning.');
        }
        $previous = ApprovalLeavePilotEvent::query()->where('company_id', $pilot->getAttribute('company_id'))->where('pilot_id', $pilot->getKey())->orderByDesc('revision')->first();
        $event = new ApprovalLeavePilotEvent(['company_id' => $pilot->getAttribute('company_id'), 'pilot_id' => $pilot->getKey(), 'revision' => $pilot->getAttribute('revision'),
            'actor_id' => $actor->getKey(), 'action' => $action, 'reason' => $reason, 'payload' => $this->header($pilot),
            'previous_hash' => $previous?->getAttribute('payload_hash'), 'occurred_at' => CarbonImmutable::now('UTC')]);
        $event->setAttribute('payload_hash', $this->hash->hash($this->event($event)));
        $event->save();
        $this->verify($pilot);
    }

    /** @return array<string, mixed> */
    private function header(ApprovalLeavePilot $pilot): array
    {
        return ['company_id' => (int) $pilot->getAttribute('company_id'), 'pilot_id' => (int) $pilot->getKey(), 'source_type' => $pilot->getAttribute('source_type'),
            'version_id' => (int) $pilot->getAttribute('version_id'), 'state' => $pilot->getAttribute('state'), 'revision' => (int) $pilot->getAttribute('revision'),
            'binding_snapshot' => $pilot->getAttribute('binding_snapshot'), 'binding_hash' => $pilot->getAttribute('binding_hash'), 'updated_by' => (int) $pilot->getAttribute('updated_by')];
    }

    /** @return array<string, mixed> */
    private function event(ApprovalLeavePilotEvent $event): array
    {
        return ['company_id' => (int) $event->getAttribute('company_id'), 'pilot_id' => (int) $event->getAttribute('pilot_id'), 'revision' => (int) $event->getAttribute('revision'),
            'actor_id' => (int) $event->getAttribute('actor_id'), 'action' => $event->getAttribute('action'), 'reason' => $event->getAttribute('reason'),
            'payload' => $event->getAttribute('payload'), 'previous_hash' => $event->getAttribute('previous_hash'), 'occurred_at' => $event->getAttribute('occurred_at')->format('Y-m-d H:i:s')];
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 2000) {
            $this->policy->fail('Provide a preparation reason of at most 2000 characters.');
        }

        return $reason;
    }
}
