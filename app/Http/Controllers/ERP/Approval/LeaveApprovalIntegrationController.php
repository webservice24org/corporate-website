<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\Approval;

use App\Http\Controllers\Controller;
use App\Models\EmployeeLeaveRequest;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalRequestEngine;
use App\Services\ERP\Approval\ApprovalWorkflowPolicy;
use App\Services\ERP\Approval\Leave\LeaveApprovalActivation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class LeaveApprovalIntegrationController extends Controller
{
    public function activate(Request $request, LeaveApprovalActivation $activation): RedirectResponse
    {
        $this->only($request, ['company_id', 'revision', 'pilot_revision', 'hash', 'reason']);
        $data = $request->validate(['company_id' => ['required', 'integer', 'min:1'], 'revision' => ['required', 'integer', 'min:0'], 'pilot_revision' => ['required', 'integer', 'min:1'], 'hash' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'], 'reason' => ['required', 'string', 'max:2000']]);
        $activation->enable($this->actor($request), (int) $data['company_id'], (int) $data['revision'], (int) $data['pilot_revision'], $data['hash'], $data['reason']);

        return redirect('/erp/approval-leave-pilot?company_id='.$data['company_id'])->with('success', 'Leave pilot activated for new requests.');
    }

    public function pause(Request $request, LeaveApprovalActivation $activation): RedirectResponse
    {
        $this->only($request, ['company_id', 'revision', 'reason']);
        $data = $request->validate(['company_id' => ['required', 'integer', 'min:1'], 'revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:2000']]);
        $activation->disable($this->actor($request), (int) $data['company_id'], (int) $data['revision'], $data['reason']);

        return redirect('/erp/approval-leave-pilot?company_id='.$data['company_id'])->with('success', 'New leave enrollment paused. Existing marked leave still requires shared approval.');
    }

    public function submit(Request $request, EmployeeLeaveRequest $leaveRequest, ApprovalRequestEngine $engine): RedirectResponse
    {
        $this->only($request, ['content_revision', 'key']);
        $data = $request->validate(['content_revision' => ['required', 'integer', 'min:1'], 'key' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{16,100}\z/']]);
        $engine->submit($this->actor($request), (int) $leaveRequest->getAttribute('company_id'), ApprovalWorkflowPolicy::SOURCE, (int) $leaveRequest->getKey(), (int) $data['content_revision'], $data['key']);

        return redirect('/erp/leave/requests/'.$leaveRequest->getKey())->with('success', 'Shared review submitted. Leave remains pending until the final approval step.');
    }

    /** @param list<string> $allowed */
    private function only(Request $request, array $allowed): void
    {
        if (array_diff(array_keys($request->except('_token')), $allowed) !== []) {
            throw ValidationException::withMessages(['workflow' => 'Unexpected leave integration fields.']);
        }
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
