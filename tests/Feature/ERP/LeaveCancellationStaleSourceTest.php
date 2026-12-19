<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\Approval\LeaveCancellationRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ERP\LeaveCancellationTestCase;

final class LeaveCancellationStaleSourceTest extends LeaveCancellationTestCase
{
    public function test_draft_hides_submit_when_reviewer_loses_eligibility_but_requester_can_withdraw(): void
    {
        $draft = $this->proposal();
        $this->cancellationReviewer->revokePermissionTo('erp.leave-cancellations.approve');
        $before = $this->nativeState();

        $this->actingAs($this->maker)->get($this->url($draft['request_id']))->assertOk()->assertInertia(
            fn (Assert $page) => $page->component('ERP/Approval/LeaveCancellations/Show')
                ->where('sourceIssue', null)
                ->where('reviewerIssue', fn ($message): bool => is_string($message) && str_contains($message, 'no longer eligible'))
                ->where('canSubmit', false)
                ->where('canWithdraw', true)
                ->where('cancellation.revision', 1)
        );
        $this->postJson('/erp/leave-cancellations/'.$draft['request_id'], [
            'company_id' => $this->company->getKey(),
            'revision' => $draft['revision'],
            'action' => 'submit',
            'key' => 'c3-submit-guarded-key-001',
        ])->assertUnprocessable()->assertJsonValidationErrors('workflow');

        $this->assertDatabaseHas('leave_cancellation_requests', ['id' => $draft['request_id'], 'state' => 'draft', 'revision' => 1]);
        $this->assertDatabaseCount('leave_cancellation_events', 1);
        $this->assertDatabaseCount('leave_cancellation_claims', 1);
        $this->assertSame('withdrawn', $this->action($draft, 'withdraw', $this->maker, 'Select a different reviewer')['state']);
        $this->assertDatabaseCount('leave_cancellation_claims', 0);
        $this->assertDatabaseCount('leave_cancellation_compensations', 0);
        $this->assertSame($before, $this->nativeState());
    }

    public function test_new_reject_permission_blocks_approval_but_allows_independent_rejection(): void
    {
        $reviewer = $this->cancellationReviewer;
        $reviewer->revokePermissionTo('erp.leave-cancellations.reject');
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $reviewer->givePermissionTo('erp.leave-cancellations.reject');
        $before = $this->nativeState();

        $this->actingAs($reviewer)->get($this->url($pending['request_id']))->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('sourceIssue', null)
                ->where('reviewerIssue', fn ($message): bool => is_string($message) && str_contains($message, 'captured eligibility'))
                ->where('canApprove', false)
                ->where('canReject', true)
                ->where('canWithdraw', false)
        );
        $this->rejectWrite(fn () => $this->action($pending, 'approve', $reviewer), 'captured eligibility');
        $result = $this->action($pending, 'reject', $reviewer, 'Do not proceed on these bindings');
        $this->assertSame('rejected', $result['state']);
        $this->assertSame($result, $this->action($pending, 'reject', $reviewer, 'Do not proceed on these bindings'));
        $this->assertDatabaseCount('leave_cancellation_events', 3);
        $this->assertDatabaseCount('leave_cancellation_claims', 0);
        $this->assertDatabaseCount('leave_cancellation_compensations', 0);
        $this->assertSame($before, $this->nativeState());
    }

    public function test_stale_form_revision_cannot_reapply_after_requester_withdraws(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $approved = $this->action($pending, 'approve', $this->cancellationReviewer);
        $this->actingAs($this->maker)->get($this->url($approved['request_id']))->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('canPost', true)->where('cancellation.revision', 3)
        );

        $before = $this->nativeState();
        $this->action($approved, 'withdraw', $this->maker, 'Do not cancel');
        $this->rejectWrite(fn () => $this->action($approved, 'post', $this->maker), 'revision changed');
        $this->assertDatabaseCount('leave_cancellation_events', 4);
        $this->assertDatabaseCount('leave_cancellation_claims', 0);
        $this->assertDatabaseCount('leave_cancellation_compensations', 0);
        $this->assertSame($before, $this->nativeState());
    }

    public function test_changed_employee_binding_blocks_post_and_preserves_cancellation_approval_replay(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $approved = $this->action($pending, 'approve', $this->cancellationReviewer);
        $replacement = User::factory()->create();
        DB::table('employees')->where('id', $this->employee->getKey())->update(['user_id' => $replacement->getKey()]);
        $before = $this->nativeState();

        $this->actingAs($this->maker)->get($this->url($approved['request_id']))->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('sourceIssue', fn ($message): bool => is_string($message) && str_contains($message, 'original approved leave'))
                ->where('canPost', false)
                ->where('canWithdraw', true)
                ->where('application', null)
                ->missing('cancellation.source_snapshot')
                ->missing('cancellation.reviewer_snapshot')
        );
        $this->rejectWrite(fn () => $this->action($approved, 'post', $this->maker), 'original approved leave');
        $this->assertSame($approved, $this->action($pending, 'approve', $this->cancellationReviewer));
        $this->assertDatabaseCount('leave_cancellation_events', 3);

        $this->assertSame('withdrawn', $this->action($approved, 'withdraw', $this->maker, 'Employee binding changed')['state']);
        $this->assertSame($approved, $this->action($pending, 'approve', $this->cancellationReviewer));
        $this->rejectWrite(fn () => $this->action($pending, 'approve', $this->cancellationReviewer, 'Different input'), 'different cancellation input');
        $this->actingAs($this->maker)->get($this->url($approved['request_id']))->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('cancellation.state', 'withdrawn')->where('sourceIssue', null)
                ->where('reviewerIssue', null)->where('canPost', false)->has('events', 4)
        );
        $this->assertSame($before, $this->nativeState());
        $this->assertDatabaseCount('leave_cancellation_claims', 0);
        $this->assertDatabaseCount('leave_cancellation_compensations', 0);
    }

    public function test_missing_original_effect_blocks_review_without_repair_and_can_be_closed(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        DB::table('approval_leave_effects')->where('request_id', $this->originalApprovalId)->where('action', 'approve')->delete();
        $before = $this->nativeState();

        $this->actingAs($this->cancellationReviewer)->get($this->url($pending['request_id']))->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('sourceIssue', fn ($message): bool => is_string($message) && str_contains($message, 'evidence could not be verified'))
                ->where('canApprove', false)
                ->where('canReject', true)
                ->where('canPost', false)
        );
        $this->rejectWrite(fn () => $this->action($pending, 'approve', $this->cancellationReviewer), 'evidence could not be verified');
        $this->assertSame('rejected', $this->action($pending, 'reject', $this->cancellationReviewer, 'Original approval evidence requires investigation')['state']);
        $this->assertDatabaseCount('approval_leave_effects', 1);
        $this->assertDatabaseCount('leave_cancellation_claims', 0);
        $this->assertSame($before, $this->nativeState());
    }

    public function test_current_source_editor_cannot_reject_the_cancellation_proposal(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        DB::table('employee_leave_requests')->where('id', $this->leave->getKey())->update([
            'last_edited_by' => $this->cancellationReviewer->getKey(),
        ]);
        $before = $this->nativeState();

        $this->actingAs($this->cancellationReviewer)->get($this->url($pending['request_id']))->assertOk()->assertInertia(
            fn (Assert $page) => $page->where('canApprove', false)->where('canReject', false)
                ->where('reviewerIssue', fn ($message): bool => is_string($message) && str_contains($message, 'independence'))
        );
        $this->postJson('/erp/leave-cancellations/'.$pending['request_id'], [
            'company_id' => $this->company->getKey(),
            'revision' => $pending['revision'],
            'action' => 'reject',
            'key' => 'c3-recused-reviewer-key-001',
            'reason' => 'Conflict',
        ])->assertForbidden();
        $this->assertSame('withdrawn', $this->action($pending, 'withdraw', $this->maker, 'Reviewer conflict')['state']);
        $this->assertSame($before, $this->nativeState());
        $this->assertDatabaseCount('leave_cancellation_claims', 0);
    }

    public function test_damaged_proposal_history_is_not_a_stale_source_that_can_be_withdrawn(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        DB::table('leave_cancellation_events')->where('request_id', $pending['request_id'])->where('revision', 2)
            ->update(['payload_hash' => str_repeat('0', 64)]);
        $before = $this->nativeState();

        $this->rejectWrite(fn () => $this->action($pending, 'withdraw', $this->maker, 'Try closing the proposal'), 'transition or command evidence');
        $this->assertDatabaseHas('leave_cancellation_requests', ['id' => $pending['request_id'], 'state' => 'pending', 'revision' => 2]);
        $this->assertDatabaseCount('leave_cancellation_claims', 1);
        $this->assertDatabaseCount('leave_cancellation_events', 2);
        $this->assertDatabaseCount('leave_cancellation_compensations', 0);
        $this->assertSame($before, $this->nativeState());
    }

    public function test_withdrawal_allows_a_new_proposal_with_new_reviewer_bindings_and_one_application(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $approved = $this->action($pending, 'approve', $this->cancellationReviewer);
        $this->cancellationReviewer->revokePermissionTo('erp.leave-cancellations.reject');
        $reviewerHash = LeaveCancellationRequest::query()->findOrFail($approved['request_id'])->getAttribute('reviewer_hash');
        $before = $this->nativeState();

        $this->rejectWrite(fn () => $this->action($approved, 'post', $this->maker), 'captured eligibility');
        $this->action($approved, 'withdraw', $this->maker, 'Recreate with current reviewer rights');
        $next = $this->proposal(key: 'c3-replacement-proposal-001');
        $newPending = $this->action($next, 'submit', $this->maker);
        $newApproved = $this->action($newPending, 'approve', $this->cancellationReviewer);
        $this->assertNotSame($reviewerHash, LeaveCancellationRequest::query()->findOrFail($next['request_id'])->getAttribute('reviewer_hash'));
        $this->assertSame($before, $this->nativeState());

        $posted = $this->action($newApproved, 'post', $this->maker);
        $this->assertSame('posted', $posted['state']);
        $this->assertSame($posted, $this->action($newApproved, 'post', $this->maker));
        $this->assertDatabaseHas('leave_cancellation_requests', ['id' => $approved['request_id'], 'state' => 'withdrawn']);
        $this->assertDatabaseHas('leave_cancellation_compensations', ['request_id' => $next['request_id']]);
        $this->assertDatabaseCount('leave_cancellation_compensations', 1);
        $this->assertDatabaseCount('leave_cancellation_claims', 0);
        $this->assertDatabaseHas('approval_requests', ['id' => $this->originalApprovalId, 'state' => 'approved']);
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'used_days' => 0, 'pending_days' => 0]);
    }

    private function rejectWrite(callable $write, string $message): void
    {
        try {
            $write();
            $this->fail('Expected the cancellation command to fail validation.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString($message, implode(' ', $exception->errors()['workflow'] ?? []));
        }
    }
}
