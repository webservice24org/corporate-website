<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval\Leave;

use App\Models\Approval\LeaveCancellationRequest;
use App\Models\EmployeeLeaveRequest;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalPayload;
use App\Services\ERP\Approval\ApprovalWorkflowPolicy;
use App\Services\Leave\LeaveCompanyAccess;
use App\Services\Leave\LeaveDecisionEvidence;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class LeaveCancellationPostingGuard
{
    public function __construct(private readonly LeaveCancellationSource $sources, private readonly ApprovalPayload $hash, private readonly LeaveCancellationExecution $execution, private readonly LeaveCancellationHistory $history, private readonly LeaveCompanyAccess $access, private readonly LeaveDecisionEvidence $native, private readonly ApprovalWorkflowPolicy $policy) {}

    public function assert(User $actor, EmployeeLeaveRequest $leave, int $id, ?string $reason): void
    {
        $this->execution->assert($actor, $id, (int) $leave->getKey());
        $company = (int) $leave->getAttribute('company_id');
        $this->access->authorize($actor, $company, 'erp.leave-cancellations.view');
        $this->access->authorize($actor, $company, 'erp.leave-cancellations.post', true);
        $request = LeaveCancellationRequest::query()->where('company_id', $company)->where('leave_request_id', $leave->getKey())->lockForUpdate()->findOrFail($id);
        $this->history->verify($request);
        $source = $request->getAttribute('source_snapshot');
        $currentSource = $this->sources->capture($actor, $company, (int) $leave->getKey());
        $reviewer = $this->sources->reviewer($company, (int) $request->getAttribute('reviewer_id'), (int) $request->getAttribute('maker_id'), $source);
        if (! hash_equals((string) $request->getAttribute('source_hash'), $this->hash->hash($currentSource)) || ! hash_equals((string) $request->getAttribute('reviewer_hash'), $this->hash->hash($reviewer))) {
            $this->policy->fail('Cancellation source or reviewer authority changed before the native callback.');
        }

        if (! in_array((int) $actor->getKey(), [(int) $request->getAttribute('maker_id'), (int) $request->getAttribute('reviewer_id')], true)) {
            throw new AuthorizationException('Only a cancellation participant with application permission may post it.');
        }
        if ($request->getAttribute('state') !== 'approved' || $leave->getAttribute('status') !== 'approved'
            || $source['native_state_revision'] !== (int) $leave->getAttribute('state_revision') || $source['native_source_hash'] !== $this->native->sourceHash($leave)
            || $reason !== $request->getAttribute('reason') || ! DB::table('leave_cancellation_claims')->where('company_id', $company)->where('request_id', $id)->where('leave_request_id', $leave->getKey())->exists()) {
            $this->policy->fail('An approved unchanged cancellation proposal and active claim are required for the native callback.');
        }
    }
}
