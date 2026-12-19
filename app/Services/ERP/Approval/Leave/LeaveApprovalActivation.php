<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval\Leave;

use App\Models\Approval\ApprovalLeaveActivationEvent;
use App\Models\Approval\ApprovalLeavePilot;
use App\Models\Approval\ApprovalLeavePilotEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLeaveRequest;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalAdapterRegistry;
use App\Services\ERP\Approval\ApprovalLeavePilotService;
use App\Services\ERP\Approval\ApprovalPayload;
use App\Services\ERP\Approval\ApprovalWorkflowAccess;
use App\Services\ERP\Approval\ApprovalWorkflowPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class LeaveApprovalActivation
{
    public function __construct(private readonly ApprovalLeavePilotService $pilots, private readonly ApprovalWorkflowAccess $access, private readonly ApprovalPayload $hash, private readonly ApprovalWorkflowPolicy $policy) {}

    /** Internal reader: callers must authorize native/configuration company access first. */
    public function current(int $companyId): ?ApprovalLeaveActivationEvent
    {
        $head = DB::table('approval_leave_activation_heads')->where('company_id', $companyId)->first();
        $events = ApprovalLeaveActivationEvent::query()->where('company_id', $companyId)->orderBy('revision')->limit(101)->get();
        if ($head === null && $events->isEmpty()) {
            return null;
        }
        if ($head === null || $events->isEmpty() || $events->count() > 100 || $events->count() !== (int) $head->revision) {
            $this->policy->fail('Leave activation history is incomplete.');
        }
        $previous = null;
        foreach ($events as $index => $event) {
            if ((int) $event->getAttribute('revision') !== $index + 1 || $event->getAttribute('previous_hash') !== $previous
                || ! in_array($event->getAttribute('state'), ['enabled', 'disabled'], true)
                || ! hash_equals((string) $event->getAttribute('payload_hash'), $this->hash->hash($this->data($event)))
                || ! hash_equals((string) $event->getAttribute('binding_hash'), $this->hash->hash($event->getAttribute('binding_snapshot')))) {
                $this->policy->fail('Leave activation evidence changed.');
            }
            $previous = (string) $event->getAttribute('payload_hash');
        }
        $last = $events->last();
        if ((int) $head->event_id !== (int) $last->getKey() || $head->state !== $last->getAttribute('state')) {
            $this->policy->fail('Leave activation head differs from its history.');
        }

        return $last;
    }

    public function enable(User $actor, int $companyId, int $revision, int $pilotRevision, string $bindingHash, string $reason): ApprovalLeaveActivationEvent
    {
        $this->authorize($actor, $companyId);
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($actor, $companyId, $revision, $pilotRevision, $bindingHash, $reason): ApprovalLeaveActivationEvent {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $companyId);
            if (! app(ApprovalAdapterRegistry::class)->get(ApprovalWorkflowPolicy::SOURCE) instanceof LeaveApprovalAdapter) {
                $this->policy->fail('Install the native leave approval provider before activating.');
            }
            $prior = $this->current($companyId);
            if (($prior === null ? 0 : (int) $prior->getAttribute('revision')) !== $revision || $prior?->getAttribute('state') === 'enabled') {
                $this->policy->fail('Activation revision changed or the pilot is already active.');
            }
            $pilot = ApprovalLeavePilot::query()->where('company_id', $companyId)->where('source_type', ApprovalWorkflowPolicy::SOURCE)->lockForUpdate()->firstOrFail();
            $this->pilots->verify($pilot);
            if ((int) $actor->getKey() === (int) $pilot->getAttribute('updated_by')) {
                throw new AuthorizationException('A different user must activate the prepared leave pilot, including super-admins.');
            }
            if ($pilot->getAttribute('state') !== 'prepared' || (int) $pilot->getAttribute('revision') !== $pilotRevision || ! hash_equals((string) $pilot->getAttribute('binding_hash'), $bindingHash)) {
                $this->policy->fail('Pilot preparation changed. Review it again.');
            }
            $binding = $this->pilots->bindingForEnrollment($companyId, (int) $pilot->getAttribute('version_id'));
            if (! hash_equals($bindingHash, $this->hash->hash($binding))) {
                $this->policy->fail('Prepared workflow or reviewer bindings are stale.');
            }
            if (EmployeeLeaveRequest::query()->where('company_id', $companyId)->where('status', 'pending')->whereNull('approval_activation_id')->exists()) {
                $this->policy->fail('Resolve or cancel pending unmanaged leave before enabling this pilot. No historical adoption is automatic.');
            }

            return $this->append($actor, $companyId, $prior, 'enabled', (int) $pilot->getKey(), $pilotRevision, $binding, $reason);
        });
    }

    public function disable(User $actor, int $companyId, int $revision, string $reason): ApprovalLeaveActivationEvent
    {
        $this->authorize($actor, $companyId);
        $reason = $this->reason($reason);

        return DB::transaction(function () use ($actor, $companyId, $revision, $reason): ApprovalLeaveActivationEvent {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $companyId);
            $prior = $this->current($companyId);
            if ($prior === null || $prior->getAttribute('state') !== 'enabled' || (int) $prior->getAttribute('revision') !== $revision) {
                $this->policy->fail('Activation is paused or its revision changed.');
            }

            return $this->append($actor, $companyId, $prior, 'disabled', (int) $prior->getAttribute('pilot_id'), (int) $prior->getAttribute('pilot_revision'), $prior->getAttribute('binding_snapshot'), $reason);
        });
    }

    /** Internal native create/enrollment check; company lock and native authorization are required. */
    public function captureForNewLeave(int $companyId): ?ApprovalLeaveActivationEvent
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Leave capture requires a company transaction.');
        }
        $event = $this->current($companyId);
        if ($event === null || $event->getAttribute('state') === 'disabled') {
            return null;
        }
        $this->assertEnrollmentCurrent($event);

        return $event;
    }

    public function recorded(int $companyId, int $eventId): ApprovalLeaveActivationEvent
    {
        $this->current($companyId);
        $event = ApprovalLeaveActivationEvent::query()->where('company_id', $companyId)->findOrFail($eventId);
        if ($event->getAttribute('state') !== 'enabled') {
            $this->policy->fail('Leave does not reference an enabled activation event.');
        }
        $pilot = ApprovalLeavePilot::query()->where('company_id', $companyId)->findOrFail($event->getAttribute('pilot_id'));
        $this->pilots->verify($pilot);
        $preparation = ApprovalLeavePilotEvent::query()->where('company_id', $companyId)->where('pilot_id', $pilot->getKey())->where('revision', $event->getAttribute('pilot_revision'))->first();
        if ($preparation === null) {
            $this->policy->fail('Original pilot preparation evidence is missing.');
        }
        $captured = $preparation->getAttribute('payload');
        if ($preparation->getAttribute('action') !== 'prepare' || $captured['binding_hash'] !== $event->getAttribute('binding_hash')
            || $this->hash->hash($captured['binding_snapshot']) !== $this->hash->hash($event->getAttribute('binding_snapshot'))) {
            $this->policy->fail('Original preparation and activation bindings disagree.');
        }

        return $event;
    }

    public function assertEnrollmentCurrent(ApprovalLeaveActivationEvent $event): void
    {
        $companyId = (int) $event->getAttribute('company_id');
        $current = $this->current($companyId);
        if ($current === null || $current->getAttribute('state') !== 'enabled' || (int) $current->getKey() !== (int) $event->getKey()) {
            $this->policy->fail('New enrollment is paused or this leave belongs to an earlier activation. Cancel an unsubmitted leave before recreating it under the current pilot.');
        }
        $pilot = ApprovalLeavePilot::query()->where('company_id', $companyId)->findOrFail($event->getAttribute('pilot_id'));
        $this->pilots->verify($pilot);
        if ($pilot->getAttribute('state') !== 'prepared' || (int) $pilot->getAttribute('revision') !== (int) $event->getAttribute('pilot_revision')) {
            $this->policy->fail('Preparation was withdrawn or revised. Pause and review activation before enrolling more leave.');
        }
        $binding = $event->getAttribute('binding_snapshot');
        $now = $this->pilots->bindingForEnrollment($companyId, (int) $binding['version_id']);
        if (! hash_equals((string) $event->getAttribute('binding_hash'), $this->hash->hash($now))) {
            $this->policy->fail('Activated workflow or reviewer bindings changed. New leave enrollment is blocked.');
        }
    }

    /** Recheck captured reviewer identities for new review actions, independent of live definition toggles. */
    public function assertReviewersCurrent(ApprovalLeaveActivationEvent $event): void
    {
        $binding = $event->getAttribute('binding_snapshot');
        $companyId = (int) $event->getAttribute('company_id');
        foreach ($binding['reviewer_bindings'] as $reviewer) {
            $user = User::query()->findOrFail($reviewer['user_id']);
            $ids = [];
            foreach (Employee::query()->where('company_id', $companyId)->where('user_id', $reviewer['user_id'])->where('employment_status', 'active')->orderBy('id')->get(['id']) as $employee) {
                $ids[] = (int) $employee->getKey();
            }
            if ($ids !== $reviewer['employee_ids'] || ! $user->can('erp.leave-requests.view') || ! $user->can('erp.leave-requests.approve') || ! $user->can('erp.approval-inbox.view')
                || $user->can('erp.leave-requests.reject') !== $reviewer['can_reject_leave']) {
                $this->policy->fail('Captured reviewer bindings changed. Restore the bindings or have the maker cancel and recreate leave under a reviewed pilot. Assignments are never silently replaced.');
            }
        }
    }

    /** @param array<string, mixed> $binding */
    private function append(User $actor, int $companyId, ?ApprovalLeaveActivationEvent $prior, string $state, int $pilotId, int $pilotRevision, array $binding, string $reason): ApprovalLeaveActivationEvent
    {
        $revision = ($prior === null ? 0 : (int) $prior->getAttribute('revision')) + 1;
        if ($revision > 100) {
            $this->policy->fail('Activation history requires archival planning.');
        }
        $event = new ApprovalLeaveActivationEvent(['company_id' => $companyId, 'revision' => $revision, 'state' => $state, 'pilot_id' => $pilotId, 'pilot_revision' => $pilotRevision, 'binding_snapshot' => $binding, 'binding_hash' => $this->hash->hash($binding), 'actor_id' => $actor->getKey(), 'reason' => $reason, 'previous_hash' => $prior?->getAttribute('payload_hash'), 'occurred_at' => CarbonImmutable::now('UTC')]);
        $event->setAttribute('payload_hash', $this->hash->hash($this->data($event)));
        $event->save();
        DB::table('approval_leave_activation_heads')->updateOrInsert(['company_id' => $companyId], ['event_id' => $event->getKey(), 'revision' => $revision, 'state' => $state]);
        $this->current($companyId);

        return $event;
    }

    /** @return array<string, mixed> */
    private function data(ApprovalLeaveActivationEvent $event): array
    {
        $data = [];
        foreach (['company_id', 'revision', 'pilot_id', 'pilot_revision', 'actor_id'] as $field) {
            $data[$field] = (int) $event->getAttribute($field);
        }
        foreach (['state', 'binding_snapshot', 'binding_hash', 'reason', 'previous_hash'] as $field) {
            $data[$field] = $event->getAttribute($field);
        }
        $data['occurred_at'] = $event->getAttribute('occurred_at')->format('Y-m-d H:i:s');

        return $data;
    }

    private function authorize(User $actor, int $companyId): void
    {
        $this->access->authorize($actor, $companyId, 'erp.approval-workflows.view');
        $this->access->authorize($actor, $companyId, 'erp.approval-workflows.publish');
    }

    private function reason(string $reason): string
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 2000) {
            $this->policy->fail('Provide an activation reason of at most 2000 characters.');
        }

        return $reason;
    }
}
