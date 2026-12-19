<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\Approval;

use App\Http\Controllers\Controller;
use App\Models\Approval\ApprovalAction;
use App\Models\Approval\ApprovalCommand;
use App\Models\Approval\ApprovalAssignment;
use App\Models\Approval\ApprovalRequest;
use App\Models\Approval\ApprovalRequestStep;
use App\Models\User;
use App\Models\EmployeeLeaveRequest;
use App\Services\ERP\Approval\ApprovalAdapterRegistry;
use App\Services\ERP\Approval\ApprovalRequestEngine;
use App\Services\ERP\Approval\ApprovalRequestEvidence;
use App\Services\ERP\Approval\ApprovalWorkflowAccess;
use App\Services\ERP\Approval\ApprovalWorkspaceContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;

final class ApprovalInboxController extends Controller
{
    public function __construct(private readonly ApprovalWorkspaceContext $context, private readonly ApprovalAdapterRegistry $registry, private readonly ApprovalRequestEvidence $evidence, private readonly ApprovalRequestEngine $engine, private readonly ApprovalWorkflowAccess $access) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $data = $request->validate(['company_id' => ['nullable', 'integer', 'min:1'], 'state' => ['nullable', 'in:pending,approved,rejected,returned,cancelled']]);
        $context = $this->context->resolve($actor, 'erp.approval-inbox.view', empty($data['company_id']) ? null : (int) $data['company_id']);
        $state = $data['state'] ?? 'pending'; $rows = []; $pagination = null;
        if ($context['company'] !== null) {
            $companyId = $context['company']['id'];
            $assigned = ApprovalAssignment::query()->where('company_id', $companyId)->where('user_id', $actor->getKey())->select('request_id');
            $page = ApprovalRequest::query()->where('company_id', $companyId)->whereIn('id', $assigned)->where('state', $state)->orderByDesc('id')->simplePaginate(20)->withQueryString();
            foreach ($page->items() as $row) {
                try {
                    $this->registry->get((string) $row->getAttribute('source_type'))->authorize($actor, $companyId, (int) $row->getAttribute('source_id'), 'view');
                    $rows[] = ['id' => (int) $row->getKey(), 'source_type' => (string) $row->getAttribute('source_type'), 'source_id' => (int) $row->getAttribute('source_id'), 'state' => (string) $row->getAttribute('state'), 'revision' => (int) $row->getAttribute('revision'), 'submitted_at' => \Carbon\CarbonImmutable::parse((string) $row->getRawOriginal('submitted_at'), 'UTC')->format(DATE_ATOM)];
                } catch (AuthorizationException|ModelNotFoundException|\Illuminate\Database\RecordNotFoundException|LogicException) {
                    // Never disclose a source after access loss or before its adapter is installed.
                }
            }
            $pagination = ['previous' => $page->previousPageUrl(), 'next' => $page->nextPageUrl(), 'page' => $page->currentPage()];
        }

        return Inertia::render('ERP/Approval/Inbox/Index', [...$context, 'rows' => $rows, 'state' => $state, 'pagination' => $pagination]);
    }

    public function show(Request $request, int $approvalRequest): Response
    {
        [$actor, $companyId, $row] = $this->visible($request, $approvalRequest);
        $policy = $this->evidence->verify($row);
        $adapter = $this->registry->get((string) $row->getAttribute('source_type'));
        foreach (ApprovalCommand::query()->where('company_id', $companyId)->where('request_id', $approvalRequest)->get() as $command) {
            $adapter->verifyReplay($actor, $companyId, (int) $row->getAttribute('source_id'), $command->getAttribute('result_snapshot'));
        }
        $steps = []; $pendingUsers = []; $permission = 'erp.leave-requests.approve';
        foreach (ApprovalRequestStep::query()->where('company_id', $companyId)->where('request_id', $approvalRequest)->orderBy('sequence')->get() as $step) {
            $rule = $step->getAttribute('policy_snapshot');
            $steps[] = ['sequence' => (int) $step->getAttribute('sequence'), 'state' => (string) $step->getAttribute('state'), 'user_ids' => $rule['user_ids']];
            if ($step->getAttribute('state') === 'pending') { $pendingUsers = $rule['user_ids']; $permission = $rule['permission']; }
        }
        $userId = (int) $actor->getKey();
        $excluded = [(int) $row->getAttribute('maker_id'), (int) $row->getAttribute('last_editor_id'), $policy['resolution']['facts']['employee_user_id']];
        $eligible = $row->getAttribute('state') === 'pending' && in_array($userId, $pendingUsers, true) && ! in_array($userId, $excluded, true) && $this->access->eligible($userId, $companyId, $permission);
        $canApprove = $eligible && $this->allowed($actor, $row, 'approve');
        $canReject = $eligible && $this->allowed($actor, $row, 'reject');
        $canCancel = $row->getAttribute('state') === 'pending' && in_array($userId, [(int) $row->getAttribute('maker_id'), (int) $row->getAttribute('submitted_by')], true) && $this->allowed($actor, $row, 'cancel');
        $events = [];
        foreach (ApprovalAction::query()->where('company_id', $companyId)->where('request_id', $approvalRequest)->orderBy('sequence')->get() as $action) {
            $events[] = ['sequence' => (int) $action->getAttribute('sequence'), 'action' => (string) $action->getAttribute('action'), 'actor_id' => (int) $action->getAttribute('actor_id'), 'reason' => $action->getAttribute('reason'), 'occurred_at' => \Carbon\CarbonImmutable::parse((string) $action->getRawOriginal('occurred_at'), 'UTC')->format(DATE_ATOM)];
        }
        $context = $this->context->resolve($actor, 'erp.approval-inbox.view', $companyId);

        return Inertia::render('ERP/Approval/Inbox/Show', [...$context, 'approval' => ['id' => $approvalRequest, 'source_type' => $row->getAttribute('source_type'), 'source_id' => (int) $row->getAttribute('source_id'), 'state' => $row->getAttribute('state'), 'revision' => (int) $row->getAttribute('revision'), 'source_revision' => (int) $row->getAttribute('source_revision'), 'version_number' => $policy['resolution']['policy_snapshot']['version_number']], 'steps' => $steps, 'events' => $events, 'canApprove' => $canApprove, 'canReject' => $canReject, 'canCancel' => $canCancel, 'nativeState' => $row->getAttribute('source_type') === 'hrm.leave_request' ? EmployeeLeaveRequest::query()->where('company_id', $companyId)->find($row->getAttribute('source_id'))?->getAttribute('status') : null]);
    }

    public function act(Request $request, int $approvalRequest): RedirectResponse
    {
        [$actor, $companyId] = $this->visible($request, $approvalRequest);
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'action' => ['required', 'in:approve,reject,cancel'], 'key' => ['required', 'string', 'regex:/\A[A-Za-z0-9_-]{16,100}\z/'], 'reason' => ['nullable', 'string', 'max:2000']]);
        $this->engine->act($actor, $companyId, $approvalRequest, (int) $data['revision'], $data['action'], $data['key'], $data['reason'] ?? null);

        return back()->with('success', 'Approval action recorded.');
    }

    /** @return array{User, int, ApprovalRequest} */
    private function visible(Request $request, int $id): array
    {
        $actor = $this->actor($request);
        $data = $request->validate(['company_id' => ['required', 'integer', 'min:1']]);
        $companyId = (int) $data['company_id'];
        $this->access->authorize($actor, $companyId, 'erp.approval-inbox.view');
        $row = ApprovalRequest::query()->where('company_id', $companyId)->findOrFail($id);
        $participant = in_array((int) $actor->getKey(), [(int) $row->getAttribute('maker_id'), (int) $row->getAttribute('submitted_by')], true)
            || ApprovalAssignment::query()->where('company_id', $companyId)->where('request_id', $id)->where('user_id', $actor->getKey())->exists();
        abort_unless($participant, 404);
        try { $adapter = $this->registry->get((string) $row->getAttribute('source_type')); } catch (LogicException) { abort(409, 'The source approval adapter is not installed.'); }
        $adapter->authorize($actor, $companyId, (int) $row->getAttribute('source_id'), 'view');

        return [$actor, $companyId, $row];
    }

    private function allowed(User $actor, ApprovalRequest $row, string $action): bool
    {
        try { $this->registry->get((string) $row->getAttribute('source_type'))->authorize($actor, (int) $row->getAttribute('company_id'), (int) $row->getAttribute('source_id'), $action); return true; }
        catch (AuthorizationException|ModelNotFoundException|\Illuminate\Database\RecordNotFoundException|LogicException) { return false; }
    }

    private function actor(Request $request): User
    {
        $actor = $request->user(); abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
