<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\Approval\LeaveCancellationEvent;
use App\Models\Approval\LeaveCancellationRequest;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\ERP\Approval\Leave\LeaveApprovalActivation;
use App\Services\ERP\Approval\Leave\LeaveCancellationWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ERP\LeaveCancellationTestCase;

final class LeaveCancellationReviewTest extends LeaveCancellationTestCase
{
    private function invalid(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected cancellation validation failure.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
    }

    public function test_guest_cannot_open_register_or_create(): void
    {
        $this->get('/erp/leave-cancellations')->assertRedirect('/login');
        $this->post('/erp/leave-cancellations', [])->assertRedirect('/login');
    }

    public function test_native_leave_permission_does_not_grant_cancellation_workspace(): void
    {
        $this->actingAs($this->nativeReviewer)->get('/erp/leave-cancellations?company_id='.$this->company->getKey())->assertForbidden();
    }

    public function test_super_admin_without_company_gets_selector_without_new_proposal(): void
    {
        $this->actingAs($this->maker)->get('/erp/leave-cancellations')->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/Approval/LeaveCancellations/Index')->where('company', null)->has('rows', 0));
        $this->assertDatabaseCount('leave_cancellation_requests', 0);
    }

    public function test_create_form_resolves_source_and_eligible_independent_reviewer(): void
    {
        $this->actingAs($this->maker)->get('/erp/leave-cancellations/create?company_id='.$this->company->getKey().'&leave_id='.$this->leave->getKey())->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/Approval/LeaveCancellations/Form')->where('source.native_revision', 2)->has('reviewers', 1)->where('reviewers.0.id', $this->cancellationReviewer->getKey())->missing('source.reason')->missing('source.attachment'));
    }

    public function test_draft_records_immutable_source_reviewer_and_original_justification(): void
    {
        $result = $this->proposal();
        $row = LeaveCancellationRequest::query()->findOrFail($result['request_id']);
        $this->assertSame('draft', $row->getAttribute('state'));
        $this->assertSame(2, $row->getAttribute('source_snapshot')['native_state_revision']);
        $this->assertSame((int) $this->cancellationReviewer->getKey(), $row->getAttribute('reviewer_snapshot')['user_id']);
        $this->assertStringNotContainsString('PRIVATE-ORIGINAL-LEAVE-REASON', json_encode($row->getAttribute('source_snapshot'), JSON_THROW_ON_ERROR));
        $this->assertDatabaseCount('leave_cancellation_claims', 1);
    }

    public function test_full_review_does_not_change_original_approval_balance_or_attendance(): void
    {
        $before = $this->nativeState();
        $draft = $this->proposal();
        $pending = $this->action($draft, 'submit', $this->maker);
        $approved = $this->action($pending, 'approve', $this->cancellationReviewer, 'Reviewed cancellation justification');
        $this->assertSame('approved', $approved['state']);
        $this->assertSame($before, $this->nativeState());
        $this->assertDatabaseHas('attendance_records', ['employee_id' => $this->employee->getKey(), 'attendance_status' => 'leave']);
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'used_days' => 1]);
        $this->assertDatabaseCount('leave_cancellation_claims', 1);
    }

    public function test_requester_cannot_select_self_even_as_super_admin(): void
    {
        $this->expectException(AuthorizationException::class);
        app(LeaveCancellationWorkflow::class)->create($this->maker, (int) $this->company->getKey(), (int) $this->leave->getKey(), 2, (int) $this->maker->getKey(), 'Self-selected', 'c1-self-select-key-001');
    }

    public function test_original_leave_employee_cannot_be_selected_as_reviewer(): void
    {
        $this->expectException(AuthorizationException::class);
        app(LeaveCancellationWorkflow::class)->create($this->maker, (int) $this->company->getKey(), (int) $this->leave->getKey(), 2, (int) $this->employeeUser->getKey(), 'Employee selection', 'c1-employee-select-001');
    }

    public function test_original_leave_maker_cannot_review_another_persons_proposal(): void
    {
        $requester = $this->staff('REQUESTER');
        $requester->givePermissionTo(['erp.leave-cancellations.view', 'erp.leave-cancellations.create']);
        $this->expectException(AuthorizationException::class);
        app(LeaveCancellationWorkflow::class)->create($requester, (int) $this->company->getKey(), (int) $this->leave->getKey(), 2, (int) $this->maker->getKey(), 'Maker selected', 'c1-original-maker-001');
    }

    public function test_unselected_viewer_cannot_read_private_proposal_or_approve(): void
    {
        $draft = $this->proposal();
        $other = $this->staff('OTHER');
        $other->givePermissionTo(['erp.leave-cancellations.view', 'erp.leave-cancellations.approve']);
        $this->actingAs($other)->get($this->url($draft['request_id']))->assertForbidden();
        $this->actingAs($other)->get('/erp/leave-cancellations?company_id='.$this->company->getKey())->assertInertia(fn (Assert $page) => $page->has('rows', 0));
    }

    public function test_only_requester_may_submit_the_draft(): void
    {
        $draft = $this->proposal();
        $this->cancellationReviewer->givePermissionTo('erp.leave-cancellations.submit');
        $this->expectException(AuthorizationException::class);
        $this->action($draft, 'submit', $this->cancellationReviewer);
    }

    public function test_requester_cannot_self_approve_pending_proposal(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $this->expectException(AuthorizationException::class);
        $this->action($pending, 'approve', $this->maker);
    }

    public function test_rejection_closes_claim_without_changing_native_leave(): void
    {
        $before = $this->nativeState();
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $this->assertSame('rejected', $this->action($pending, 'reject', $this->cancellationReviewer, 'Keep original approved leave')['state']);
        $this->assertDatabaseCount('leave_cancellation_claims', 0);
        $this->assertSame($before, $this->nativeState());
    }

    public function test_requester_can_withdraw_approved_unapplied_proposal(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $approved = $this->action($pending, 'approve', $this->cancellationReviewer);
        $this->assertSame('withdrawn', $this->action($approved, 'withdraw', $this->maker, 'No longer required')['state']);
        $this->assertSame('approved', $this->leave->refresh()->getAttribute('status'));
        $this->assertDatabaseCount('leave_cancellation_claims', 0);
    }

    public function test_active_claim_blocks_duplicate_proposal_under_another_key(): void
    {
        $this->proposal();
        $this->invalid(fn () => $this->proposal(null, 'c1-second-create-key-001'));
        $this->assertDatabaseCount('leave_cancellation_requests', 1);
    }

    public function test_new_proposal_after_withdrawal_retains_prior_history(): void
    {
        $this->action($this->proposal(), 'withdraw', $this->maker, 'Replace justification');
        $this->proposal(null, 'c1-recreate-command-0002');
        $this->assertDatabaseCount('leave_cancellation_requests', 2);
        $this->assertDatabaseCount('leave_cancellation_events', 3);
    }

    public function test_same_creation_command_replays_original_draft_after_review(): void
    {
        $draft = $this->proposal();
        $pending = $this->action($draft, 'submit', $this->maker);
        $this->action($pending, 'approve', $this->cancellationReviewer);
        $this->assertSame($draft, $this->proposal());
        $this->assertDatabaseCount('leave_cancellation_events', 3);
    }

    public function test_same_approval_command_replays_without_another_review_event(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $approved = $this->action($pending, 'approve', $this->cancellationReviewer, 'Reviewed');
        $this->assertSame($approved, $this->action($pending, 'approve', $this->cancellationReviewer, 'Reviewed'));
        $this->assertDatabaseCount('leave_cancellation_events', 3);
    }

    public function test_changed_command_cannot_reuse_an_existing_key(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $this->action($pending, 'approve', $this->cancellationReviewer, 'First reason');
        $this->invalid(fn () => $this->action($pending, 'approve', $this->cancellationReviewer, 'Changed reason'));
    }

    public function test_stale_revision_is_rejected_without_new_history(): void
    {
        $draft = $this->proposal();
        $this->action($draft, 'submit', $this->maker);
        $this->invalid(fn () => $this->action($draft, 'withdraw', $this->maker, 'Stale withdrawal'));
        $this->assertDatabaseCount('leave_cancellation_events', 2);
    }

    public function test_stale_native_revision_is_rejected_before_creation(): void
    {
        $data = [...$this->input(), 'native_revision' => 1];
        $this->actingAs($this->maker)->post('/erp/leave-cancellations', $data)->assertSessionHasErrors('workflow');
        $this->assertDatabaseCount('leave_cancellation_requests', 0);
    }

    public function test_reviewer_permission_drift_blocks_approval_but_requester_can_withdraw(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $this->cancellationReviewer->revokePermissionTo('erp.leave-cancellations.reject');
        $this->invalid(fn () => $this->action($pending, 'approve', $this->cancellationReviewer));
        $this->assertSame('withdrawn', $this->action($pending, 'withdraw', $this->maker, 'Reviewer changed')['state']);
    }

    public function test_reviewer_employee_membership_loss_blocks_review(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        Employee::query()->where('user_id', $this->cancellationReviewer->getKey())->update(['employment_status' => 'inactive']);
        $this->expectException(AuthorizationException::class);
        $this->action($pending, 'approve', $this->cancellationReviewer);
    }

    public function test_source_tampering_blocks_new_approval_but_proposal_can_be_withdrawn(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        DB::table('employee_leave_requests')->where('id', $this->leave->getKey())->update(['reason' => 'Changed outside domain']);
        $this->invalid(fn () => $this->action($pending, 'approve', $this->cancellationReviewer));
        $this->assertSame('withdrawn', $this->action($pending, 'withdraw', $this->maker, 'Source requires investigation')['state']);
    }

    public function test_readable_committed_review_replays_after_source_drift_without_effects(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $approved = $this->action($pending, 'approve', $this->cancellationReviewer);
        DB::table('employee_leave_requests')->where('id', $this->leave->getKey())->update(['reason' => 'Later source issue']);
        $this->assertSame($approved, $this->action($pending, 'approve', $this->cancellationReviewer));
        $this->assertDatabaseCount('leave_cancellation_events', 3);
    }

    public function test_lost_review_permission_allows_read_only_replay_with_view_access(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $approved = $this->action($pending, 'approve', $this->cancellationReviewer);
        $this->cancellationReviewer->revokePermissionTo(['erp.leave-cancellations.approve', 'erp.leave-requests.cancel']);
        $this->assertSame($approved, $this->action($pending, 'approve', $this->cancellationReviewer));
    }

    public function test_lost_native_view_permission_blocks_replay(): void
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);
        $this->action($pending, 'approve', $this->cancellationReviewer);
        $this->cancellationReviewer->revokePermissionTo('erp.leave-requests.view');
        $this->expectException(AuthorizationException::class);
        $this->action($pending, 'approve', $this->cancellationReviewer);
    }

    public function test_missing_cancellation_history_is_not_reconstructed(): void
    {
        $draft = $this->proposal();
        DB::table('leave_cancellation_events')->delete();
        $this->invalid(fn () => $this->proposal());
        $this->invalid(fn () => $this->action($draft, 'withdraw', $this->maker, 'Attempt'));
        $this->assertDatabaseCount('leave_cancellation_events', 0);
    }

    public function test_missing_active_claim_is_not_recreated_on_retry(): void
    {
        $this->proposal();
        DB::table('leave_cancellation_claims')->delete();
        $this->invalid(fn () => $this->proposal());
        $this->assertDatabaseCount('leave_cancellation_claims', 0);
    }

    public function test_raw_header_or_event_changes_are_detected(): void
    {
        $draft = $this->proposal();
        DB::table('leave_cancellation_requests')->where('id', $draft['request_id'])->update(['reason' => 'Rewritten justification']);
        $this->invalid(fn () => $this->proposal());
    }

    public function test_original_native_shared_link_damage_blocks_creation(): void
    {
        DB::table('approval_leave_effects')->delete();
        $this->invalid(fn () => $this->proposal());
        $this->assertDatabaseCount('leave_cancellation_requests', 0);
    }

    public function test_foreign_company_staff_cannot_create_or_read_request(): void
    {
        $draft = $this->proposal();
        $foreign = Company::query()->create(['code' => 'C1-FOREIGN', 'name' => 'Foreign', 'status' => 'active']);
        $user = User::factory()->create();
        $user->givePermissionTo(['erp.leave-cancellations.view', 'erp.leave-cancellations.create', 'erp.leave-requests.view', 'erp.leave-requests.cancel']);
        Employee::query()->create(['company_id' => $foreign->getKey(), 'user_id' => $user->getKey(), 'employee_number' => 'C1-FOREIGN', 'first_name' => 'Foreign', 'last_name' => 'User', 'employment_status' => 'active']);
        $this->actingAs($user)->get($this->url($draft['request_id']))->assertForbidden();
        $this->actingAs($user)->post('/erp/leave-cancellations', $this->input())->assertForbidden();
    }

    public function test_detail_and_register_hide_bound_private_source_payloads(): void
    {
        $draft = $this->proposal();
        $this->actingAs($this->maker)->get($this->url($draft['request_id']))->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/Approval/LeaveCancellations/Show')->where('canSubmit', true)->where('canPost', false)->where('sourceIssue', null)->missing('cancellation.source_snapshot')->missing('cancellation.reviewer_snapshot'));
        $this->actingAs($this->maker)->get('/erp/leave-cancellations?company_id='.$this->company->getKey())->assertInertia(fn (Assert $page) => $page->has('rows', 1)->missing('rows.0.reason'));
    }

    public function test_http_create_and_review_replays_with_stable_keys(): void
    {
        $this->actingAs($this->maker)->post('/erp/leave-cancellations', $this->input())->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->maker)->post('/erp/leave-cancellations', $this->input())->assertSessionHasNoErrors();
        $row = LeaveCancellationRequest::query()->firstOrFail();
        $data = ['company_id' => $this->company->getKey(), 'revision' => 1, 'action' => 'submit', 'key' => 'c1-http-submit-key-001', 'reason' => null];
        $this->actingAs($this->maker)->post('/erp/leave-cancellations/'.$row->getKey(), $data)->assertSessionHasNoErrors();
        $this->actingAs($this->maker)->post('/erp/leave-cancellations/'.$row->getKey(), $data)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('leave_cancellation_events', 2);
    }

    public function test_posting_and_forged_approval_fields_are_rejected(): void
    {
        $this->actingAs($this->maker)->post('/erp/leave-cancellations', [...$this->input(), 'approved_by' => $this->cancellationReviewer->getKey()])->assertSessionHasErrors('workflow');
        $draft = $this->proposal();
        $this->invalid(fn () => $this->action($draft, 'post', $this->maker));
        $this->assertSame('approved', $this->leave->refresh()->getAttribute('status'));
    }

    public function test_cancellation_binding_models_and_events_reject_rewrites(): void
    {
        $draft = $this->proposal();
        $row = LeaveCancellationRequest::query()->findOrFail($draft['request_id']);
        try {
            $row->update(['reviewer_id' => $this->nativeReviewer->getKey()]);
            $this->fail('Expected immutable reviewer.');
        } catch (\LogicException) {
            $this->assertDatabaseCount('leave_cancellation_requests', 1);
        }
        $this->expectException(\LogicException::class);
        LeaveCancellationEvent::query()->firstOrFail()->delete();
    }

    public function test_outer_rollback_removes_proposal_event_and_claim_without_native_changes(): void
    {
        $before = $this->nativeState();
        try {
            DB::transaction(function (): void {
                $this->proposal();
                throw new \LogicException('Rollback review');
            });
        } catch (\LogicException $exception) {
            $this->assertSame('Rollback review', $exception->getMessage());
        }
        $this->assertDatabaseCount('leave_cancellation_requests', 0);
        $this->assertDatabaseCount('leave_cancellation_events', 0);
        $this->assertDatabaseCount('leave_cancellation_claims', 0);
        $this->assertSame($before, $this->nativeState());
    }

    public function test_paused_new_enrollment_does_not_block_review_of_existing_approved_leave(): void
    {
        app(LeaveApprovalActivation::class)->disable($this->nativeReviewer, (int) $this->company->getKey(), 1, 'Pause new enrollment');
        $this->assertSame('draft', $this->proposal()['state']);
    }
}
