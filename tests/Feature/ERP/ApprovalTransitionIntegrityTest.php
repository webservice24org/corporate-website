<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\Approval\ApprovalAction;
use App\Models\Approval\ApprovalRequest;
use App\Services\ERP\Approval\ApprovalPayload;
use App\Services\ERP\Approval\ApprovalRequestEngine;
use App\Services\ERP\Approval\ApprovalRequestEvidence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ERP\LeaveCancellationTestCase;

final class ApprovalTransitionIntegrityTest extends LeaveCancellationTestCase
{
    public function test_original_decision_remains_readable_after_reviewer_loses_action_permission(): void
    {
        $this->nativeReviewer->revokePermissionTo('erp.leave-requests.approve');
        $before = $this->nativeState();

        $this->actingAs($this->nativeReviewer)->get($this->inboxUrl())->assertOk()->assertInertia(
            fn (Assert $page) => $page->component('ERP/Approval/Inbox/Show')
                ->where('approval.state', 'approved')
                ->where('canApprove', false)
                ->missing('approval.policy_snapshot')
                ->missing('events.0.evidence')
        );
        $result = app(ApprovalRequestEngine::class)->act($this->nativeReviewer, (int) $this->company->getKey(), $this->originalApprovalId, 1, 'approve', 'c1-original-approve-0001');
        $this->assertSame('approved', $result['state']);
        $this->assertSame($before, $this->nativeState());
    }

    public function test_stored_command_outcome_must_match_the_transition(): void
    {
        $action = $this->decision();
        $evidence = $action->getAttribute('evidence');
        $evidence['result']['state'] = 'pending';
        $this->storeTransitionFixture($action, $evidence);
        $before = $this->nativeState();

        $this->expectWorkflowIssue(fn () => $this->verifyRequest(), 'outcome does not follow');
        $this->assertSame($before, $this->nativeState());
    }

    public function test_recorded_decision_requires_the_original_independent_assignment(): void
    {
        $action = $this->decision();
        $action->setAttribute('actor_id', $this->maker->getKey());
        $this->storeTransitionFixture($action, $action->getAttribute('evidence'));

        $this->expectWorkflowIssue(fn () => $this->verifyRequest(), 'captured independent reviewer');
    }

    public function test_stored_step_revision_must_follow_the_approved_sequence(): void
    {
        $action = $this->decision();
        $evidence = $action->getAttribute('evidence');
        $evidence['state']['steps'][0]['revision'] = 3;
        $this->storeTransitionFixture($action, $evidence);
        DB::table('approval_request_steps')->where('request_id', $this->originalApprovalId)->update(['revision' => 3]);

        $this->expectWorkflowIssue(fn () => $this->verifyRequest(), 'outcome does not follow');
    }

    public function test_recorded_reason_must_match_the_original_command_input(): void
    {
        $action = $this->decision();
        $action->setAttribute('reason', 'A reason recorded after the decision');
        $this->storeTransitionFixture($action, $action->getAttribute('evidence'));

        $this->expectWorkflowIssue(fn () => $this->verifyRequest(), 'command does not match');
    }

    public function test_inconsistent_shared_evidence_blocks_new_cancellation_and_original_replay(): void
    {
        $action = $this->decision();
        $evidence = $action->getAttribute('evidence');
        $evidence['result']['native_action'] = null;
        $this->storeTransitionFixture($action, $evidence);
        $before = $this->nativeState();

        $this->expectWorkflowIssue(fn () => $this->proposal(), 'outcome does not follow');
        $this->expectWorkflowIssue(
            fn () => app(ApprovalRequestEngine::class)->act($this->nativeReviewer, (int) $this->company->getKey(), $this->originalApprovalId, 1, 'approve', 'c1-original-approve-0001'),
            'outcome does not follow',
        );
        $this->assertDatabaseCount('leave_cancellation_requests', 0);
        $this->assertDatabaseCount('leave_cancellation_compensations', 0);
        $this->assertSame($before, $this->nativeState());
    }

    private function inboxUrl(): string
    {
        return '/erp/approvals/'.$this->originalApprovalId.'?company_id='.$this->company->getKey();
    }

    private function decision(): ApprovalAction
    {
        return ApprovalAction::query()->where('company_id', $this->company->getKey())
            ->where('request_id', $this->originalApprovalId)->where('sequence', 2)->firstOrFail();
    }

    private function verifyRequest(): void
    {
        app(ApprovalRequestEvidence::class)->verify(ApprovalRequest::query()->where('company_id', $this->company->getKey())->findOrFail($this->originalApprovalId));
    }

    /**
     * Fixture-only consistency change. The stored digest and command receipt
     * agree, so the test exercises the transition rules beyond the checksum.
     *
     * @param array<string, mixed> $evidence
     */
    private function storeTransitionFixture(ApprovalAction $action, array $evidence): void
    {
        $action->setAttribute('evidence', $evidence);
        $digest = app(ApprovalPayload::class)->hash(app(ApprovalRequestEvidence::class)->actionPayload($action));
        DB::table('approval_actions')->where('id', $action->getKey())->update([
            'actor_id' => $action->getAttribute('actor_id'),
            'reason' => $action->getAttribute('reason'),
            'evidence' => json_encode($evidence, JSON_THROW_ON_ERROR),
            'payload_hash' => $digest,
        ]);
        DB::table('approval_commands')->where('company_id', $this->company->getKey())
            ->where('request_id', $this->originalApprovalId)->where('key_hash', $action->getAttribute('command_key_hash'))->update([
                'actor_id' => $action->getAttribute('actor_id'),
                'result_snapshot' => json_encode($evidence['result'], JSON_THROW_ON_ERROR),
            ]);
    }

    private function expectWorkflowIssue(callable $operation, string $message): void
    {
        try {
            $operation();
            $this->fail('Expected the inconsistent recorded approval to be blocked.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($message, implode(' ', $exception->errors()['workflow'] ?? []));
        }
    }
}
