<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\Approval;

use App\Http\Controllers\Controller;
use App\Models\Approval\ApprovalDefinition;
use App\Models\Approval\ApprovalLeavePilot;
use App\Models\Approval\ApprovalLeavePilotEvent;
use App\Models\Approval\ApprovalVersion;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalLeavePilotService;
use App\Services\ERP\Approval\ApprovalWorkflowPolicy;
use App\Services\ERP\Approval\ApprovalWorkspaceContext;
use App\Services\ERP\Approval\Leave\LeaveApprovalActivation;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class ApprovalLeavePilotController extends Controller
{
    public function __construct(private readonly ApprovalWorkspaceContext $context, private readonly ApprovalLeavePilotService $pilots) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $data = $request->validate(['company_id' => ['nullable', 'integer', 'min:1'], 'version_id' => ['nullable', 'integer', 'min:1']]);
        $context = $this->context->resolve($actor, 'erp.approval-workflows.view', empty($data['company_id']) ? null : (int) $data['company_id']);
        $activation = null;
        $activationProblem = null;
        $versions = [];
        $pilot = null;
        $preview = null;
        $problem = null;
        $history = [];
        $status = 'not_prepared';
        $versionId = empty($data['version_id']) ? null : (int) $data['version_id'];
        if ($context['company'] !== null) {
            $companyId = $context['company']['id'];
            try {
                $active = app(LeaveApprovalActivation::class)->current($companyId);
                $activation = ['state' => $active === null ? 'disabled' : $active->getAttribute('state'), 'revision' => $active === null ? 0 : (int) $active->getAttribute('revision')];
            } catch (ValidationException $exception) {
                $activationProblem = $this->message($exception);
            }
            foreach (ApprovalVersion::query()->where('company_id', $companyId)->where('state', 'published')->whereIn('definition_id', ApprovalDefinition::query()->where('company_id', $companyId)->where('source_type', ApprovalWorkflowPolicy::SOURCE)->where('enabled', true)->select('id'))->orderByDesc('id')->limit(100)->get() as $version) {
                $versions[] = ['id' => (int) $version->getKey(), 'number' => (int) $version->getAttribute('version_number'), 'definition_id' => (int) $version->getAttribute('definition_id'), 'from' => $version->getAttribute('effective_from')->format('Y-m-d'), 'until' => $version->getAttribute('effective_until')?->format('Y-m-d')];
            }
            $row = ApprovalLeavePilot::query()->where('company_id', $companyId)->where('source_type', ApprovalWorkflowPolicy::SOURCE)->first();
            if ($row !== null) {
                $versionId ??= (int) $row->getAttribute('version_id');
                $pilot = ['id' => (int) $row->getKey(), 'version_id' => (int) $row->getAttribute('version_id'), 'state' => (string) $row->getAttribute('state'), 'revision' => (int) $row->getAttribute('revision'), 'history_verified' => false, 'prepared_by' => (int) $row->getAttribute('updated_by'), 'binding_hash' => (string) $row->getAttribute('binding_hash')];
                try {
                    $this->pilots->verify($row);
                    $pilot['history_verified'] = true;
                    $status = $row->getAttribute('state') === 'withdrawn' ? 'withdrawn' : 'stale';
                    if ($row->getAttribute('state') === 'prepared') {
                        $current = $this->pilots->preview($actor, $companyId, (int) $row->getAttribute('version_id'));
                        $status = hash_equals((string) $row->getAttribute('binding_hash'), $this->pilots->fingerprint($current)) ? 'prepared_current' : 'stale';
                    }
                } catch (ValidationException $exception) {
                    $status = $pilot['history_verified'] ? 'stale' : 'evidence_invalid';
                    $problem = $this->message($exception);
                }
                foreach (ApprovalLeavePilotEvent::query()->where('company_id', $companyId)->where('pilot_id', $row->getKey())->orderByDesc('revision')->limit(20)->get() as $event) {
                    $history[] = ['revision' => (int) $event->getAttribute('revision'), 'action' => (string) $event->getAttribute('action'), 'actor_id' => (int) $event->getAttribute('actor_id'), 'reason' => (string) $event->getAttribute('reason'), 'occurred_at' => CarbonImmutable::parse((string) $event->getRawOriginal('occurred_at'), 'UTC')->format(DATE_ATOM)];
                }
            }
            if ($versionId !== null) {
                try {
                    $binding = $this->pilots->preview($actor, $companyId, $versionId);
                    $policy = $binding['policy'];
                    $preview = ['version_id' => $versionId, 'hash' => $this->pilots->fingerprint($binding), 'step_count' => count($policy['steps']), 'reviewer_count' => count($binding['reviewer_bindings']), 'from' => $policy['effective_from'], 'until' => $policy['effective_until']];
                } catch (ValidationException $exception) {
                    $problem = $this->message($exception);
                }
            }
        }

        return Inertia::render('ERP/Approval/LeavePilot/Index', [...$context, 'versions' => $versions, 'selectedVersionId' => $versionId, 'pilot' => $pilot, 'preview' => $preview, 'problem' => $problem, 'history' => $history, 'status' => $status, 'canManage' => $actor->can('erp.approval-workflows.manage'), 'activationAvailable' => false, 'activation' => $activation, 'activationProblem' => $activationProblem, 'canPublish' => $actor->can('erp.approval-workflows.publish'), 'independentActivator' => $pilot !== null && $pilot['prepared_by'] !== (int) $actor->getKey()]);
    }

    public function prepare(Request $request): RedirectResponse
    {
        $this->only($request, ['company_id', 'version_id', 'revision', 'hash', 'reason']);
        $data = $request->validate(['company_id' => ['required', 'integer', 'min:1'], 'version_id' => ['required', 'integer', 'min:1'], 'revision' => ['required', 'integer', 'min:0'], 'hash' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'], 'reason' => ['required', 'string', 'max:2000']]);
        $this->pilots->prepare($this->actor($request), (int) $data['company_id'], (int) $data['version_id'], (int) $data['revision'], $data['hash'], $data['reason']);

        return redirect('/erp/approval-leave-pilot?company_id='.$data['company_id'].'&version_id='.$data['version_id'])->with('success', 'Pilot evidence prepared. Native leave processing remains unchanged.');
    }

    public function withdraw(Request $request): RedirectResponse
    {
        $this->only($request, ['company_id', 'revision', 'reason']);
        $data = $request->validate(['company_id' => ['required', 'integer', 'min:1'], 'revision' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:2000']]);
        $this->pilots->withdraw($this->actor($request), (int) $data['company_id'], (int) $data['revision'], $data['reason']);

        return redirect('/erp/approval-leave-pilot?company_id='.$data['company_id'])->with('success', 'Pilot preparation withdrawn.');
    }

    /** @param list<string> $allowed */
    private function only(Request $request, array $allowed): void
    {
        if (array_diff(array_keys($request->except('_token')), $allowed) !== []) {
            throw ValidationException::withMessages(['workflow' => 'Unexpected pilot fields. Activation cannot be requested here.']);
        }
    }

    private function message(ValidationException $exception): string
    {
        return implode(' ', array_merge(...array_values($exception->errors())));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
