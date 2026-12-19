<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval\Leave;

use App\Models\Approval\ApprovalRequest;
use App\Models\Approval\LeaveCancellationEvent;
use App\Models\Approval\LeaveCancellationRequest;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLeaveRequest;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalPayload;
use App\Services\ERP\Approval\ApprovalWorkflowPolicy;
use App\Services\Leave\LeaveCompanyAccess;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Company transaction coordinator for independent review and native cancellation application. */
final class LeaveCancellationWorkflow
{
    private const ACTIVE_STATES = ['draft', 'pending', 'approved'];

    private const SOURCE_ISSUE = 'The original approved leave changed or its evidence could not be verified. Review the original leave before starting another proposal.';

    private const REVIEWER_ISSUE = 'The selected reviewer is no longer eligible. Review their company membership, permissions and independence.';

    private const REVIEWER_CHANGED = 'The selected reviewer no longer matches the captured eligibility. Withdraw and recreate the proposal after reviewing the reviewer.';

    private const REVIEWER_CONFLICT = 'The selected reviewer is no longer independent of the current leave.';

    public function __construct(private readonly LeaveCancellationHistory $history, private readonly LeaveCancellationApplication $application, private readonly LeaveCancellationExecution $execution, private readonly LeaveCompanyAccess $access, private readonly LeaveCancellationSource $source, private readonly ApprovalPayload $hash, private readonly ApprovalWorkflowPolicy $policy) {}

    /** @return array<string, mixed> */
    public function create(User $actor, int $companyId, int $leaveId, int $nativeRevision, int $reviewerId, string $reason, string $key): array
    {
        $this->readSource($actor, $companyId, $leaveId);
        $reason = trim($reason); $this->reason($reason, true); $keyHash = $this->key($key);
        $commandHash = $this->createHash((int) $actor->getKey(), $companyId, $leaveId, $nativeRevision, $reviewerId, $reason);

        return DB::transaction(function () use ($actor, $companyId, $leaveId, $nativeRevision, $reviewerId, $reason, $keyHash, $commandHash): array {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $this->readSource($actor, $companyId, $leaveId);
            $prior = LeaveCancellationRequest::query()->where('company_id', $companyId)->where('leave_request_id', $leaveId)->orderBy('id')->limit(101)->lockForUpdate()->get();
            if ($prior->count() > 100) { $this->policy->fail('Cancellation source history requires archival planning.'); }
            foreach ($prior as $old) {
                $this->verify($old);
            }
            $existing = $prior->firstWhere('create_key_hash', $keyHash);
            if ($existing !== null) {
                $this->participant($actor, $existing);
                $event = LeaveCancellationEvent::query()->where('company_id', $companyId)->where('request_id', $existing->getKey())->where('revision', 1)->firstOrFail();

                return $this->replay($event, $commandHash);
            }
            $this->write($actor, $companyId, 'create');
            foreach ($prior as $old) {
                if (in_array($old->getAttribute('state'), self::ACTIVE_STATES, true)) {
                    $this->policy->fail('A cancellation request is already active for this leave.');
                }
            }
            $source = $this->source->capture($actor, $companyId, $leaveId);
            if ($source['native_state_revision'] !== $nativeRevision) { $this->policy->fail('Native leave revision changed. Reload its detail before requesting cancellation.'); }
            $reviewer = $this->source->reviewer($companyId, $reviewerId, (int) $actor->getKey(), $source);
            $row = LeaveCancellationRequest::query()->create(['company_id' => $companyId, 'leave_request_id' => $leaveId, 'approval_request_id' => $source['approval_request_id'], 'maker_id' => $actor->getKey(), 'reviewer_id' => $reviewerId,
                'reason' => $reason, 'source_snapshot' => $source, 'source_hash' => $this->hash->hash($source), 'reviewer_snapshot' => $reviewer, 'reviewer_hash' => $this->hash->hash($reviewer),
                'create_key_hash' => $keyHash, 'create_command_hash' => $commandHash, 'state' => 'draft', 'revision' => 1]);
            DB::table('leave_cancellation_claims')->insert(['company_id' => $companyId, 'leave_request_id' => $leaveId, 'request_id' => $row->getKey()]);

            return $this->record($actor, $row->refresh(), 'create', null, $keyHash, $commandHash, null);
        });
    }

    /** @return array<string, mixed> */
    public function act(User $actor, int $companyId, int $id, int $revision, string $action, string $key, ?string $reason = null): array
    {
        if (! in_array($action, ['submit', 'approve', 'reject', 'withdraw', 'post'], true)) {
            $this->policy->fail('Unsupported cancellation review/application action.');
        }
        $this->authorizeRead($actor, $companyId);
        $reason = $this->reason($reason, in_array($action, ['reject', 'withdraw'], true));
        $keyHash = $this->key($key);
        $commandHash = $this->actionHash((int) $actor->getKey(), $companyId, $id, $revision, $action, $reason);

        return DB::transaction(function () use ($actor, $companyId, $id, $revision, $action, $keyHash, $commandHash, $reason): array {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $current = $this->lockedRequest($actor, $companyId, $id);
            $event = LeaveCancellationEvent::query()->where('company_id', $companyId)->where('request_id', $id)->where('key_hash', $keyHash)->first();
            if ($event !== null) {
                return $this->replay($event, $commandHash);
            }

            // A replay is historical. Only new commands require current write authority and bindings.
            $this->write($actor, $companyId, $action);
            $from = (string) $current->getAttribute('state');
            if ((int) $current->getAttribute('revision') !== $revision) {
                $this->policy->fail('Cancellation revision changed. Reload before deciding.');
            }
            $target = $this->target($from, $action);
            $this->assertActionParticipant($actor, $current, $action);

            if (in_array($action, ['submit', 'approve', 'post'], true)) {
                $this->requireCurrentSource($actor, $current);
                $this->currentReviewer($current);
            } elseif ($action === 'reject') {
                // Rejection closes a pending proposal only; verify current authority, not the old binding hash.
                $this->eligibleReviewer($current);
            }

            $receiptData = $action === 'post'
                ? $this->execution->run($actor, $id, (int) $current->getAttribute('leave_request_id'), fn (): array => $this->application->apply($actor, $current))
                : null;
            $current->fill(['state' => $target, 'revision' => $revision + 1])->save();
            if (in_array($target, ['rejected', 'withdrawn', 'posted'], true)) {
                DB::table('leave_cancellation_claims')->where('company_id', $companyId)->where('request_id', $id)->delete();
            }

            return $this->record($actor, $current->refresh(), $action, $from, $keyHash, $commandHash, $reason, $receiptData);
        });
    }

    public function read(User $actor, int $companyId, int $id): LeaveCancellationRequest
    {
        $row = $this->visibleRequest($actor, $companyId, $id);
        $this->verify($row);

        return $row;
    }

    /**
     * Read one authorized revision and its advisory actions under the same company lock used by writes.
     *
     * @return array{row: LeaveCancellationRequest, sourceIssue: string|null, reviewerIssue: string|null, canSubmit: bool, canWithdraw: bool, canApprove: bool, canReject: bool, canPost: bool}
     */
    public function inspect(User $actor, int $companyId, int $id): array
    {
        $this->authorizeRead($actor, $companyId);

        return DB::transaction(function () use ($actor, $companyId, $id): array {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $row = $this->lockedRequest($actor, $companyId, $id);
            $state = (string) $row->getAttribute('state');
            $status = [
                'row' => $row,
                'sourceIssue' => null,
                'reviewerIssue' => null,
                'canSubmit' => false,
                'canWithdraw' => false,
                'canApprove' => false,
                'canReject' => false,
                'canPost' => false,
            ];
            if (! in_array($state, self::ACTIVE_STATES, true)) {
                return $status;
            }

            try {
                $this->requireCurrentSource($actor, $row);
            } catch (ValidationException) {
                $status['sourceIssue'] = self::SOURCE_ISSUE;
            }

            $reviewerEligible = false;
            try {
                $reviewer = $this->eligibleReviewer($row);
                $reviewerEligible = true;
                if (! $this->matchesReviewer($row, $reviewer)) {
                    $status['reviewerIssue'] = self::REVIEWER_CHANGED;
                }
            } catch (AuthorizationException|ValidationException) {
                $status['reviewerIssue'] = self::REVIEWER_ISSUE;
            }

            $ready = $status['sourceIssue'] === null && $status['reviewerIssue'] === null;
            $isMaker = (int) $actor->getKey() === (int) $row->getAttribute('maker_id');
            $isReviewer = (int) $actor->getKey() === (int) $row->getAttribute('reviewer_id');
            $status['canSubmit'] = $ready && $state === 'draft' && $isMaker && $this->allowsWrite($actor, $companyId, 'submit');
            $status['canWithdraw'] = $isMaker && $this->allowsWrite($actor, $companyId, 'withdraw');
            $status['canApprove'] = $ready && $state === 'pending' && $isReviewer && $this->allowsWrite($actor, $companyId, 'approve');
            $status['canReject'] = $reviewerEligible && $state === 'pending' && $isReviewer && $this->allowsWrite($actor, $companyId, 'reject');
            $status['canPost'] = $ready && $state === 'approved' && $this->allowsWrite($actor, $companyId, 'post');

            return $status;
        });
    }

    /** Authorized internal callers only. No current source or eligibility is inferred here. */
    public function verify(LeaveCancellationRequest $row): void
    {
        $this->history->verify($row);
        if ($row->getAttribute('state') === 'posted') {
            $native = EmployeeLeaveRequest::query()->where('company_id', $row->getAttribute('company_id'))->findOrFail($row->getAttribute('leave_request_id'));
            $approval = ApprovalRequest::query()->where('company_id', $row->getAttribute('company_id'))->findOrFail($row->getAttribute('approval_request_id'));
            app(LeaveApprovalNativeEvidence::class)->verify($native, $approval);
        }
    }

    public function assertPostingAuthority(User $actor, LeaveCancellationRequest $row): void
    {
        $this->participant($actor, $row);
        $this->write($actor, (int) $row->getAttribute('company_id'), 'post');
        if ($row->getAttribute('state') !== 'approved') { $this->policy->fail('Only an independently approved unapplied cancellation can be posted.'); }
        $this->currentReviewer($row);
    }

    /** @return array<string, mixed> */
    public function currentSource(User $actor, LeaveCancellationRequest $row): array
    {
        $companyId = (int) $row->getAttribute('company_id');
        $id = (int) $row->getKey();
        $this->authorizeRead($actor, $companyId);

        return DB::transaction(function () use ($actor, $companyId, $id): array {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();

            return $this->requireCurrentSource($actor, $this->lockedRequest($actor, $companyId, $id));
        });
    }

    public function assertReviewer(User $actor, LeaveCancellationRequest $row, bool $exactBindings = true): void
    {
        $this->assertActionParticipant($actor, $row, 'approve');
        if ($exactBindings) {
            $this->currentReviewer($row);
        } else {
            $this->eligibleReviewer($row);
        }
    }

    /** @return array<string, mixed> */
    private function requireCurrentSource(User $actor, LeaveCancellationRequest $row): array
    {
        try {
            $source = $this->source->capture($actor, (int) $row->getAttribute('company_id'), (int) $row->getAttribute('leave_request_id'));
        } catch (ModelNotFoundException|ValidationException) {
            $this->policy->fail(self::SOURCE_ISSUE);
        }

        if (! hash_equals((string) $row->getAttribute('source_hash'), $this->hash->hash($source))) {
            $this->policy->fail(self::SOURCE_ISSUE);
        }

        return $source;
    }

    /** @return array<string, mixed> */
    private function eligibleReviewer(LeaveCancellationRequest $row): array
    {
        $companyId = (int) $row->getAttribute('company_id');
        $reviewerId = (int) $row->getAttribute('reviewer_id');

        try {
            $native = EmployeeLeaveRequest::query()->where('company_id', $companyId)->findOrFail($row->getAttribute('leave_request_id'));
            $employee = Employee::query()->where('company_id', $companyId)->findOrFail($native->getAttribute('employee_id'));
        } catch (ModelNotFoundException) {
            $this->policy->fail(self::REVIEWER_ISSUE);
        }

        if (in_array($reviewerId, [(int) $employee->getAttribute('user_id'), (int) $native->getAttribute('created_by'), (int) $native->getAttribute('last_edited_by')], true)) {
            throw new AuthorizationException(self::REVIEWER_CONFLICT);
        }

        try {
            return $this->source->reviewer($companyId, $reviewerId, (int) $row->getAttribute('maker_id'), $row->getAttribute('source_snapshot'));
        } catch (ModelNotFoundException|ValidationException) {
            $this->policy->fail(self::REVIEWER_ISSUE);
        }
    }

    private function currentReviewer(LeaveCancellationRequest $row): void
    {
        if (! $this->matchesReviewer($row, $this->eligibleReviewer($row))) {
            $this->policy->fail(self::REVIEWER_CHANGED);
        }
    }

    /** @param array<string, mixed> $reviewer */
    private function matchesReviewer(LeaveCancellationRequest $row, array $reviewer): bool
    {
        return hash_equals((string) $row->getAttribute('reviewer_hash'), $this->hash->hash($reviewer));
    }

    private function lockedRequest(User $actor, int $companyId, int $id): LeaveCancellationRequest
    {
        $row = $this->visibleRequest($actor, $companyId, $id, lock: true);
        $this->verify($row);

        return $row;
    }

    private function visibleRequest(User $actor, int $companyId, int $id, bool $lock = false): LeaveCancellationRequest
    {
        $this->authorizeRead($actor, $companyId);
        $query = LeaveCancellationRequest::query()->where('company_id', $companyId);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->findOrFail($id);
        $this->participant($actor, $row);
        EmployeeLeaveRequest::query()->where('company_id', $companyId)->findOrFail($row->getAttribute('leave_request_id'));

        return $row;
    }

    private function readSource(User $actor, int $companyId, int $leaveId): void
    {
        $this->authorizeRead($actor, $companyId);
        EmployeeLeaveRequest::query()->where('company_id', $companyId)->findOrFail($leaveId);
    }

    private function authorizeRead(User $actor, int $companyId): void
    {
        $this->access->authorize($actor, $companyId, 'erp.leave-cancellations.view');
        $this->access->authorize($actor, $companyId, 'erp.leave-requests.view');
    }

    private function write(User $actor, int $companyId, string $action): void
    {
        $this->access->authorize($actor, $companyId, 'erp.leave-cancellations.'.$action, true);
        $this->access->authorize($actor, $companyId, 'erp.leave-requests.cancel', true);
    }

    private function allowsWrite(User $actor, int $companyId, string $action): bool
    {
        try {
            $this->write($actor, $companyId, $action);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    private function assertActionParticipant(User $actor, LeaveCancellationRequest $row, string $action): void
    {
        $actorId = (int) $actor->getKey();
        if (in_array($action, ['submit', 'withdraw'], true) && $actorId !== (int) $row->getAttribute('maker_id')) {
            throw new AuthorizationException('Only the requester may submit or withdraw this cancellation proposal.');
        }
        if (in_array($action, ['approve', 'reject'], true) && $actorId !== (int) $row->getAttribute('reviewer_id')) {
            throw new AuthorizationException('Only the selected independent reviewer may decide this cancellation proposal.');
        }
    }

    private function participant(User $actor, LeaveCancellationRequest $row): void
    {
        if (! in_array((int) $actor->getKey(), [(int) $row->getAttribute('maker_id'), (int) $row->getAttribute('reviewer_id')], true)) { throw new AuthorizationException('Cancellation request access is limited to its requester and selected reviewer.'); }
    }

    private function target(string $from, string $action): string
    {
        if ($action === 'post' && $from === 'approved') { return 'posted'; }
        if ($action === 'submit' && $from === 'draft') { return 'pending'; }
        if ($action === 'approve' && $from === 'pending') { return 'approved'; }
        if ($action === 'reject' && $from === 'pending') { return 'rejected'; }
        if ($action === 'withdraw' && in_array($from, self::ACTIVE_STATES, true)) { return 'withdrawn'; }
        $this->policy->fail('This cancellation review transition is not allowed.');
    }

    /** @return array<string, mixed> */
    private function record(User $actor, LeaveCancellationRequest $row, string $action, ?string $from, string $keyHash, string $commandHash, ?string $reason, ?array $receiptData = null): array
    {
        $prior = LeaveCancellationEvent::query()->where('company_id', $row->getAttribute('company_id'))->where('request_id', $row->getKey())->orderByDesc('revision')->first();
        $result = ['request_id' => (int) $row->getKey(), 'state' => (string) $row->getAttribute('state'), 'revision' => (int) $row->getAttribute('revision'), 'action' => $action];
        $event = new LeaveCancellationEvent(['company_id' => $row->getAttribute('company_id'), 'request_id' => $row->getKey(), 'revision' => $row->getAttribute('revision'), 'actor_id' => $actor->getKey(), 'action' => $action, 'from_state' => $from, 'to_state' => $row->getAttribute('state'), 'decision_reason' => $reason,
            'key_hash' => $keyHash, 'command_hash' => $commandHash, 'binding_hash' => $this->hash->hash($this->binding($row)), 'result_snapshot' => $result, 'previous_hash' => $prior?->getAttribute('payload_hash'), 'occurred_at' => CarbonImmutable::now('UTC')]);
        $event->setAttribute('payload_hash', $this->hash->hash($this->eventData($event))); $event->save();
        if ($receiptData !== null) { $this->application->record($event, $receiptData); }
        $this->verify($row);

        return $result;
    }

    /** @return array<string, mixed> */
    private function replay(LeaveCancellationEvent $event, string $commandHash): array
    {
        if (! hash_equals((string) $event->getAttribute('command_hash'), $commandHash)) { $this->policy->fail('This command key belongs to different cancellation input.'); }

        return $event->getAttribute('result_snapshot');
    }

    /** @return array<string, mixed> */
    private function binding(LeaveCancellationRequest $row): array
    {
        $data = [];
        foreach (['company_id', 'id', 'leave_request_id', 'approval_request_id', 'maker_id', 'reviewer_id'] as $field) { $data[$field] = (int) $row->getAttribute($field); }
        foreach (['reason', 'source_snapshot', 'source_hash', 'reviewer_snapshot', 'reviewer_hash', 'create_key_hash', 'create_command_hash'] as $field) { $data[$field] = $row->getAttribute($field); }

        return $data;
    }

    /** @return array<string, mixed> */
    private function eventData(LeaveCancellationEvent $event): array
    {
        $data = [];
        foreach (['company_id', 'request_id', 'revision', 'actor_id'] as $field) { $data[$field] = (int) $event->getAttribute($field); }
        foreach (['action', 'from_state', 'to_state', 'decision_reason', 'key_hash', 'command_hash', 'binding_hash', 'result_snapshot', 'previous_hash'] as $field) { $data[$field] = $event->getAttribute($field); }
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

    private function key(string $key): string
    {
        if (! preg_match('/\A[A-Za-z0-9_-]{16,100}\z/', $key)) { $this->policy->fail('Use a unique 16–100 character cancellation command key.'); }

        return hash('sha256', $key);
    }

    private function reason(?string $reason, bool $required): ?string
    {
        $reason = $reason === null ? null : trim($reason);
        if (($required && ($reason === null || $reason === '')) || ($reason !== null && mb_strlen($reason) > 2000)) { $this->policy->fail('Provide a reason of at most 2000 characters.'); }

        return $reason === '' ? null : $reason;
    }
}
