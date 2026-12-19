<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval\Leave;

use App\Models\Approval\ApprovalActiveClaim;
use App\Models\Approval\ApprovalAssignment;
use App\Models\Approval\ApprovalLeaveEffect;
use App\Models\Approval\ApprovalRequest;
use App\Models\Approval\ApprovalRequestStep;
use App\Models\EmployeeLeaveRequest;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalWorkflowAccess;
use App\Services\ERP\Approval\ApprovalWorkflowPolicy;
use Illuminate\Auth\Access\AuthorizationException;

/** Validates the engine's transitional step state before the native final callback. */
final class LeaveSharedDecisionGuard
{
    public function __construct(private readonly ApprovalWorkflowAccess $access, private readonly ApprovalWorkflowPolicy $policy) {}

    public function assert(User $actor, EmployeeLeaveRequest $row, int $requestId, string $action): void
    {
        $companyId = (int) $row->getAttribute('company_id');
        $request = ApprovalRequest::query()->where('company_id', $companyId)->where('source_type', ApprovalWorkflowPolicy::SOURCE)->where('source_id', $row->getKey())->findOrFail($requestId);
        $submission = ApprovalLeaveEffect::query()->where('company_id', $companyId)->where('request_id', $requestId)->where('action', 'submit')->first();
        if ($row->getAttribute('approval_activation_id') === null || $request->getAttribute('state') !== 'pending' || $submission === null
            || (int) $submission->getAttribute('leave_request_id') !== (int) $row->getKey()
            || ! ApprovalActiveClaim::query()->where('company_id', $companyId)->where('request_id', $requestId)->where('source_type', ApprovalWorkflowPolicy::SOURCE)->where('source_id', $row->getKey())->exists()) {
            $this->policy->fail('A valid active shared leave claim and submission proof are required.');
        }
        $steps = ApprovalRequestStep::query()->where('company_id', $companyId)->where('request_id', $requestId)->orderBy('sequence')->get();
        if ($steps->isEmpty()) {
            $this->policy->fail('Shared leave review steps are missing.');
        }
        if ($action === 'cancel') {
            if ((int) $actor->getKey() !== (int) $request->getAttribute('maker_id') || $steps->contains('state', 'pending') || $steps->contains('state', 'waiting') || ! $steps->contains('state', 'cancelled')) {
                throw new AuthorizationException('Only the maker may cancel this pending shared leave.');
            }

            return;
        }
        if (! in_array($action, ['approve', 'reject'], true)) {
            $this->policy->fail('Leave return/amendment is not supported by this pilot.');
        }
        $step = $action === 'approve' ? $steps->last() : $steps->firstWhere('state', 'rejected');
        if ($step === null || ($action === 'approve' && $steps->where('state', 'approved')->count() !== $steps->count())
            || ! ApprovalAssignment::query()->where('company_id', $companyId)->where('request_id', $requestId)->where('request_step_id', $step->getKey())->where('user_id', $actor->getKey())->exists()
            || ! $this->access->eligible((int) $actor->getKey(), $companyId, 'erp.leave-requests.approve')) {
            throw new AuthorizationException('Native leave callbacks require the completed assigned shared review step.');
        }
    }
}
