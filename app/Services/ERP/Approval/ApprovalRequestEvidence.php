<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\Approval\ApprovalAction;
use App\Models\Approval\ApprovalActiveClaim;
use App\Models\Approval\ApprovalAssignment;
use App\Models\Approval\ApprovalCommand;
use App\Models\Approval\ApprovalRequest;
use App\Models\Approval\ApprovalRequestStep;

final class ApprovalRequestEvidence
{
    private readonly ApprovalTransitionEvidence $transitions;

    public function __construct(
        private readonly ApprovalPayload $payload,
        private readonly ApprovalWorkflowPolicy $policy,
    ) {
        $this->transitions = new ApprovalTransitionEvidence($this->payload, $this->policy);
    }

    /** @return array<string, mixed> */
    public function binding(ApprovalRequest $request): array
    {
        return ['company_id' => (int) $request->getAttribute('company_id'), 'version_id' => (int) $request->getAttribute('version_id'), 'source_type' => (string) $request->getAttribute('source_type'), 'source_id' => (int) $request->getAttribute('source_id'), 'submission_cycle' => (int) $request->getAttribute('submission_cycle'), 'source_revision' => (int) $request->getAttribute('source_revision'), 'source_hash' => (string) $request->getAttribute('source_hash'), 'maker_id' => (int) $request->getAttribute('maker_id'), 'last_editor_id' => (int) $request->getAttribute('last_editor_id'), 'submitted_by' => (int) $request->getAttribute('submitted_by'), 'submitted_at' => (string) $request->getRawOriginal('submitted_at')];
    }

    /** @return array<string, mixed> */
    public function state(ApprovalRequest $request): array
    {
        $steps = [];
        foreach (ApprovalRequestStep::query()->where('company_id', $request->getAttribute('company_id'))->where('request_id', $request->getKey())->orderBy('sequence')->get() as $step) {
            $steps[] = ['sequence' => (int) $step->getAttribute('sequence'), 'state' => (string) $step->getAttribute('state'), 'revision' => (int) $step->getAttribute('revision'), 'decided_at' => $step->getRawOriginal('decided_at')];
        }

        return ['state' => (string) $request->getAttribute('state'), 'revision' => (int) $request->getAttribute('revision'), 'completed_at' => $request->getRawOriginal('completed_at'), 'steps' => $steps];
    }

    /** Verifies current storage without re-resolving today's definitions/permissions.
     * @return array<string, mixed>
     */
    public function verify(ApprovalRequest $request): array
    {
        $policy = $request->getAttribute('policy_snapshot');
        if (! is_array($policy) || ($policy['schema'] ?? null) !== 'approval-capture.v1' || ! is_array($policy['binding'] ?? null) || ! is_array($policy['resolution'] ?? null)
            || ! hash_equals($this->payload->hash($policy), (string) $request->getAttribute('policy_hash'))
            || $this->payload->hash($policy['binding']) !== $this->payload->hash($this->binding($request))) {
            $this->policy->fail('Approval request snapshot evidence is missing or changed.');
        }
        $resolution = $policy['resolution'];
        $facts = $resolution['facts'] ?? null;
        if (! is_array($facts) || ! array_key_exists('employee_user_id', $facts)
            || ($facts['employee_user_id'] !== null && (! is_int($facts['employee_user_id']) || $facts['employee_user_id'] < 1))
            || ($facts['maker_id'] ?? null) !== $policy['binding']['maker_id']
            || ($facts['last_editor_id'] ?? null) !== $policy['binding']['last_editor_id']) {
            $this->policy->fail('Captured leave approval facts do not match the request.');
        }
        $expected = $resolution['resolved_steps'] ?? null;
        if (! is_array($expected) || ! array_is_list($expected) || $expected === [] || count($expected) > 10) {
            $this->policy->fail('Resolved review steps are missing.');
        }
        $transitionRules = [];
        foreach ($expected as $index => $rule) {
            if (! is_array($rule) || ($rule['sequence'] ?? null) !== $index + 1
                || ($rule['permission'] ?? null) !== 'erp.leave-requests.approve'
                || ! is_array($rule['user_ids'] ?? null)) {
                $this->policy->fail('Resolved review policy is malformed.');
            }
            $ids = $this->policy->ids($rule['user_ids']);
            if ($ids !== $rule['user_ids'] || array_intersect($ids, [$facts['maker_id'], $facts['last_editor_id'], $facts['employee_user_id']]) !== []) {
                $this->policy->fail('Resolved review policy is malformed.');
            }
            $transitionRules[] = ['sequence' => $index + 1, 'user_ids' => $ids];
        }
        $steps = ApprovalRequestStep::query()->where('company_id', $request->getAttribute('company_id'))->where('request_id', $request->getKey())->orderBy('sequence')->get();
        if ($steps->count() !== count($expected)) {
            $this->policy->fail('Approval step membership changed.');
        }
        foreach ($steps as $index => $step) {
            $stepPolicy = $step->getAttribute('policy_snapshot');
            if (! is_array($stepPolicy) || (int) $step->getAttribute('sequence') !== $index + 1 || $this->payload->hash($stepPolicy) !== $this->payload->hash($expected[$index])) {
                $this->policy->fail('Resolved step policy changed.');
            }
            $assignments = ApprovalAssignment::query()->where('company_id', $request->getAttribute('company_id'))->where('request_id', $request->getKey())->where('request_step_id', $step->getKey())->orderBy('user_id')->get();
            $ids = [];
            foreach ($assignments as $assignment) {
                if ($assignment->getAttribute('permission') !== $expected[$index]['permission']) {
                    $this->policy->fail('Assignment permission evidence changed.');
                }
                $ids[] = (int) $assignment->getAttribute('user_id');
            }
            if ($ids !== $expected[$index]['user_ids']) {
                $this->policy->fail('Assignment membership changed.');
            }
        }
        $actions = ApprovalAction::query()->where('company_id', $request->getAttribute('company_id'))->where('request_id', $request->getKey())->orderBy('sequence')->limit(101)->get();
        $commands = ApprovalCommand::query()->where('company_id', $request->getAttribute('company_id'))->where('request_id', $request->getKey())->limit(101)->get();
        if ($actions->isEmpty() || $actions->count() > 100 || $actions->count() !== (int) $request->getAttribute('revision') || $commands->count() !== $actions->count()) {
            $this->policy->fail('Approval history membership is incomplete.');
        }
        $previous = null;
        $last = null;
        foreach ($actions as $index => $action) {
            $data = $this->actionPayload($action);
            if ((int) $action->getAttribute('sequence') !== $index + 1 || (int) $action->getAttribute('request_revision') !== $index + 1
                || $action->getAttribute('previous_hash') !== $previous || ! hash_equals($this->payload->hash($data), (string) $action->getAttribute('payload_hash'))) {
                $this->policy->fail('Approval action chain changed.');
            }
            $evidence = $action->getAttribute('evidence');
            $command = $commands->firstWhere('key_hash', $action->getAttribute('command_key_hash'));
            if (! is_array($evidence) || ($evidence['policy_hash'] ?? null) !== $request->getAttribute('policy_hash') || ! isset($evidence['result'], $evidence['state'])
                || ! is_array($evidence['result']) || ! is_array($evidence['state'])
                || $command === null || ! is_array($command->getAttribute('result_snapshot')) || $command->getAttribute('command_hash') !== $action->getAttribute('command_hash') || (int) $command->getAttribute('actor_id') !== (int) $action->getAttribute('actor_id')
                || $this->payload->hash($command->getAttribute('result_snapshot')) !== $this->payload->hash($evidence['result'])) {
                $this->policy->fail('Approval command/result evidence is incomplete.');
            }
            if (($index === 0 && $action->getAttribute('action') !== 'submit') || ($index > 0 && $action->getAttribute('from_state') !== 'pending')
                || ($index > 0 && ($last['state']['state'] ?? null) !== 'pending')
                || $action->getAttribute('to_state') !== ($evidence['state']['state'] ?? null)
                || ($evidence['result']['request_id'] ?? null) !== (int) $request->getKey()
                || ($evidence['result']['revision'] ?? null) !== $index + 1
                || ($evidence['result']['action'] ?? null) !== $action->getAttribute('action')
                || ($evidence['result']['command_hash'] ?? null) !== $action->getAttribute('command_hash')
                || ($evidence['result']['command_key_hash'] ?? null) !== $action->getAttribute('command_key_hash')) {
                $this->policy->fail('Approval transition evidence disagrees.');
            }
            $previous = (string) $action->getAttribute('payload_hash');
            $last = $evidence;
        }
        $this->transitions->verify($policy['binding'], $facts['employee_user_id'], $transitionRules, $actions);
        if ($last === null || $this->payload->hash($last['state']) !== $this->payload->hash($this->state($request))) {
            $this->policy->fail('Current approval state differs from committed history.');
        }
        $claims = ApprovalActiveClaim::query()->where('company_id', $request->getAttribute('company_id'))->where('request_id', $request->getKey())->count();
        if ($claims !== ($request->getAttribute('state') === 'pending' ? 1 : 0)) {
            $this->policy->fail('Active approval claim evidence disagrees.');
        }

        return $policy;
    }

    /** @return array<string, mixed> */
    public function actionPayload(ApprovalAction $action): array
    {
        $data = [];
        foreach (['company_id', 'request_id', 'sequence', 'actor_id', 'request_revision'] as $field) {
            $data[$field] = (int) $action->getAttribute($field);
        }
        foreach (['action', 'from_state', 'to_state', 'command_key_hash', 'command_hash', 'previous_hash', 'reason', 'evidence'] as $field) {
            $data[$field] = $action->getAttribute($field);
        }
        $occurred = $action->getAttribute('occurred_at');
        if (! $occurred instanceof \DateTimeInterface) {
            $this->policy->fail('Approval action time is missing.');
        }
        $data['occurred_at'] = $occurred->format('Y-m-d H:i:s');

        return $data;
    }
}
