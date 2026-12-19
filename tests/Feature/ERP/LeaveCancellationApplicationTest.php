<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\Approval\ApprovalRequest;
use App\Models\Approval\LeaveCancellationCompensation;
use App\Models\Approval\LeaveCancellationRequest;
use App\Models\AttendanceRecord;
use App\Models\AttendanceShift;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\EmployeeShiftAssignment;
use App\Models\User;
use App\Services\Attendance\AttendanceDayFinalizer;
use App\Services\ERP\Approval\ApprovalRequestEngine;
use App\Services\ERP\Approval\Leave\LeaveApprovalActivation;
use App\Services\ERP\Approval\Leave\LeaveCancellationApplication;
use App\Services\ERP\Approval\Leave\LeaveCancellationWorkflow;
use App\Services\Leave\NativeLeaveWorkflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ERP\LeaveCancellationTestCase;

final class LeaveCancellationApplicationTest extends LeaveCancellationTestCase
{
    /** @return array<string, mixed> */
    private function approvedProposal(): array
    {
        $pending = $this->action($this->proposal(), 'submit', $this->maker);

        return $this->action($pending, 'approve', $this->cancellationReviewer, 'Independently checked');
    }

    private function invalid(callable $operation): void
    {
        try { $operation(); $this->fail('Expected cancellation application validation failure.'); }
        catch (ValidationException $exception) { $this->assertNotEmpty($exception->errors()); }
    }

    public function test_application_releases_exact_used_balance_and_preserves_original_approval(): void
    {
        $original = (array) DB::table('approval_requests')->where('id', $this->originalApprovalId)->first();
        $posted = $this->action($this->approvedProposal(), 'post', $this->maker, 'Apply reviewed proposal');
        $this->assertSame('posted', $posted['state']);
        $this->assertSame('cancelled', $this->leave->refresh()->getAttribute('status'));
        $this->assertSame(3, $this->leave->getAttribute('state_revision'));
        $this->assertSame('Travel cancelled; request leave cancellation', $this->leave->getAttribute('cancellation_reason'));
        $this->assertSame($original, (array) DB::table('approval_requests')->where('id', $this->originalApprovalId)->first());
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'used_days' => 0, 'pending_days' => 0]);
        $this->assertDatabaseCount('leave_cancellation_compensations', 1); $this->assertDatabaseCount('leave_cancellation_claims', 0);
        $this->assertDatabaseCount('approval_leave_effects', 2); $this->assertDatabaseCount('leave_decision_events', 3);
    }

    public function test_independent_reviewer_needs_separate_post_permission(): void
    {
        $approved = $this->approvedProposal(); $this->expectException(AuthorizationException::class);
        $this->action($approved, 'post', $this->cancellationReviewer);
    }

    public function test_selected_reviewer_can_post_after_explicit_post_grant(): void
    {
        $approved = $this->approvedProposal(); $this->cancellationReviewer->givePermissionTo('erp.leave-cancellations.post');
        $this->assertSame('posted', $this->action($approved, 'post', $this->cancellationReviewer)['state']);
    }

    public function test_unassigned_super_admin_cannot_apply_another_proposal(): void
    {
        $approved = $this->approvedProposal(); $other = User::factory()->create(); $other->assignRole('super-admin');
        $this->expectException(AuthorizationException::class); $this->action($approved, 'post', $other);
    }

    public function test_draft_or_pending_proposal_cannot_be_applied(): void
    {
        $draft = $this->proposal(); $this->invalid(fn () => $this->action($draft, 'post', $this->maker));
        $pending = $this->action($draft, 'submit', $this->maker); $this->invalid(fn () => $this->action($pending, 'post', $this->maker));
        $this->assertDatabaseCount('leave_cancellation_compensations', 0);
    }

    public function test_withdrawn_approved_proposal_cannot_be_applied(): void
    {
        $withdrawn = $this->action($this->approvedProposal(), 'withdraw', $this->maker, 'No longer needed');
        $this->invalid(fn () => $this->action($withdrawn, 'post', $this->maker));
        $this->assertSame('approved', $this->leave->refresh()->getAttribute('status'));
    }

    public function test_posted_request_cannot_be_withdrawn_or_posted_under_another_key(): void
    {
        $posted = $this->action($this->approvedProposal(), 'post', $this->maker);
        $this->invalid(fn () => $this->action($posted, 'withdraw', $this->maker, 'Too late'));
        $this->invalid(fn () => $this->action($posted, 'post', $this->maker, null, 'c2-second-post-key-0001'));
        $this->assertDatabaseCount('leave_cancellation_compensations', 1);
    }

    public function test_stale_revision_does_not_reverse_native_leave(): void
    {
        $approved = $this->approvedProposal(); $stale = [...$approved, 'revision' => 2];
        $this->invalid(fn () => $this->action($stale, 'post', $this->maker));
        $this->assertSame('approved', $this->leave->refresh()->getAttribute('status'));
    }

    public function test_application_note_does_not_replace_independently_approved_justification(): void
    {
        $this->action($this->approvedProposal(), 'post', $this->maker, 'Execution note only');
        $this->assertSame('Travel cancelled; request leave cancellation', $this->leave->refresh()->getAttribute('cancellation_reason'));
        $this->assertDatabaseHas('leave_cancellation_events', ['action' => 'post', 'decision_reason' => 'Execution note only']);
    }

    public function test_same_post_command_replays_without_new_native_balance_or_attendance_writes(): void
    {
        $approved = $this->approvedProposal(); $posted = $this->action($approved, 'post', $this->maker, 'Applied'); $before = $this->nativeState();
        $this->assertSame($posted, $this->action($approved, 'post', $this->maker, 'Applied'));
        $this->assertSame($before, $this->nativeState()); $this->assertDatabaseCount('leave_cancellation_events', 4);
    }

    public function test_changed_post_input_cannot_reuse_committed_key(): void
    {
        $approved = $this->approvedProposal(); $this->action($approved, 'post', $this->maker, 'First');
        $this->invalid(fn () => $this->action($approved, 'post', $this->maker, 'Different'));
    }

    public function test_creation_and_review_commands_replay_original_results_after_application(): void
    {
        $draft = $this->proposal(); $pending = $this->action($draft, 'submit', $this->maker);
        $approved = $this->action($pending, 'approve', $this->cancellationReviewer, 'Reviewed'); $this->action($approved, 'post', $this->maker);
        $this->assertSame($draft, $this->proposal());
        $this->assertSame($approved, $this->action($pending, 'approve', $this->cancellationReviewer, 'Reviewed'));
    }

    public function test_original_submission_and_approval_replay_after_compensating_cancellation(): void
    {
        $this->action($this->approvedProposal(), 'post', $this->maker);
        $engine = app(ApprovalRequestEngine::class);
        $submitted = $engine->submit($this->maker, (int) $this->company->getKey(), 'hrm.leave_request', (int) $this->leave->getKey(), 1, 'c1-original-submit-0001');
        $approved = $engine->act($this->nativeReviewer, (int) $this->company->getKey(), $this->originalApprovalId, 1, 'approve', 'c1-original-approve-0001');
        $this->assertSame('pending', $submitted['state']); $this->assertSame('approved', $approved['state']);
        $this->assertDatabaseCount('approval_commands', 2); $this->assertDatabaseCount('approval_leave_effects', 2);
    }

    public function test_replay_survives_pause_and_lost_action_permission_with_view_access(): void
    {
        $approved = $this->approvedProposal(); $this->cancellationReviewer->givePermissionTo('erp.leave-cancellations.post');
        $posted = $this->action($approved, 'post', $this->cancellationReviewer);
        app(LeaveApprovalActivation::class)->disable($this->nativeReviewer, (int) $this->company->getKey(), 1, 'Pause new leave');
        $this->cancellationReviewer->revokePermissionTo(['erp.leave-cancellations.post', 'erp.leave-cancellations.approve', 'erp.leave-requests.cancel']);
        $this->assertSame($posted, $this->action($approved, 'post', $this->cancellationReviewer));
    }

    public function test_lost_native_view_access_blocks_application_replay(): void
    {
        $approved = $this->approvedProposal(); $this->cancellationReviewer->givePermissionTo('erp.leave-cancellations.post');
        $this->action($approved, 'post', $this->cancellationReviewer); $this->cancellationReviewer->revokePermissionTo('erp.leave-requests.view');
        $this->expectException(AuthorizationException::class); $this->action($approved, 'post', $this->cancellationReviewer);
    }

    public function test_lost_selected_reviewer_binding_blocks_new_application(): void
    {
        $approved = $this->approvedProposal(); $this->cancellationReviewer->revokePermissionTo('erp.leave-cancellations.reject');
        $this->invalid(fn () => $this->action($approved, 'post', $this->maker));
        $this->assertSame('approved', $this->leave->refresh()->getAttribute('status'));
    }

    public function test_source_drift_blocks_application_without_repair(): void
    {
        $approved = $this->approvedProposal(); DB::table('employee_leave_requests')->where('id', $this->leave->getKey())->update(['reason' => 'Changed without evidence']);
        $this->invalid(fn () => $this->action($approved, 'post', $this->maker)); $this->assertDatabaseCount('leave_cancellation_compensations', 0);
    }

    public function test_missing_receipt_is_not_recreated_by_post_or_original_approval_retry(): void
    {
        $approved = $this->approvedProposal(); $this->action($approved, 'post', $this->maker); DB::table('leave_cancellation_compensations')->delete();
        $this->invalid(fn () => $this->action($approved, 'post', $this->maker));
        $this->invalid(fn () => app(ApprovalRequestEngine::class)->submit($this->maker, (int) $this->company->getKey(), 'hrm.leave_request', (int) $this->leave->getKey(), 1, 'c1-original-submit-0001'));
        $this->assertDatabaseCount('leave_cancellation_compensations', 0);
    }

    public function test_corrupt_receipt_blocks_replay_without_second_compensation(): void
    {
        $approved = $this->approvedProposal(); $this->action($approved, 'post', $this->maker);
        DB::table('leave_cancellation_compensations')->update(['command_hash' => str_repeat('0', 64)]);
        $this->invalid(fn () => $this->action($approved, 'post', $this->maker)); $this->assertDatabaseCount('leave_decision_events', 3);
    }

    public function test_native_cancellation_event_tampering_blocks_original_history_reads(): void
    {
        $this->action($this->approvedProposal(), 'post', $this->maker);
        DB::table('leave_decision_events')->where('action', 'cancel')->update(['payload_hash' => str_repeat('0', 64)]);
        $this->invalid(fn () => app(ApprovalRequestEngine::class)->act($this->nativeReviewer, (int) $this->company->getKey(), $this->originalApprovalId, 1, 'approve', 'c1-original-approve-0001'));
    }

    public function test_restored_terminal_claim_is_rejected_instead_of_silently_removed(): void
    {
        $approved = $this->approvedProposal(); $this->action($approved, 'post', $this->maker);
        DB::table('leave_cancellation_claims')->insert(['company_id' => $this->company->getKey(), 'leave_request_id' => $this->leave->getKey(), 'request_id' => $approved['request_id']]);
        $this->invalid(fn () => $this->action($approved, 'post', $this->maker)); $this->assertDatabaseCount('leave_cancellation_claims', 1);
    }

    public function test_finalizer_failure_rolls_back_native_balance_attendance_and_application_history(): void
    {
        $approved = $this->approvedProposal(); $before = $this->nativeState();
        $this->mock(AttendanceDayFinalizer::class, function ($mock): void { $mock->shouldReceive('finalizeEmployee')->once()->andThrow(new \RuntimeException('Cancellation finalizer failed')); });
        try { $this->action($approved, 'post', $this->maker); $this->fail('Expected finalizer failure.'); }
        catch (\RuntimeException $exception) { $this->assertSame('Cancellation finalizer failed', $exception->getMessage()); }
        $this->assertSame($before, $this->nativeState()); $this->assertDatabaseCount('leave_cancellation_events', 3); $this->assertDatabaseCount('leave_cancellation_claims', 1); $this->assertDatabaseCount('leave_cancellation_compensations', 0);
        $this->app->forgetInstance(AttendanceDayFinalizer::class);
        $this->assertSame('posted', $this->action($approved, 'post', $this->maker)['state']);
    }

    public function test_outer_rollback_removes_complete_application_and_all_native_changes(): void
    {
        $approved = $this->approvedProposal(); $before = $this->nativeState();
        try { DB::transaction(function () use ($approved): void { $this->action($approved, 'post', $this->maker); throw new \LogicException('Rollback compensation'); }); }
        catch (\LogicException $exception) { $this->assertSame('Rollback compensation', $exception->getMessage()); }
        $this->assertSame($before, $this->nativeState()); $this->assertDatabaseCount('leave_cancellation_compensations', 0); $this->assertDatabaseCount('leave_cancellation_events', 3);
    }

    public function test_manual_attendance_is_preserved_exactly(): void
    {
        $record = AttendanceRecord::query()->where('employee_id', $this->employee->getKey())->firstOrFail(); $record->update(['is_manual' => true, 'notes' => 'PRIVATE-MANUAL-NOTE']);
        $before = $record->refresh()->getRawOriginal(); $this->action($this->approvedProposal(), 'post', $this->maker);
        $this->assertSame($before, $record->refresh()->getRawOriginal());
        $receipt = LeaveCancellationCompensation::query()->firstOrFail();
        $this->assertStringNotContainsString('PRIVATE-MANUAL-NOTE', json_encode($receipt->getAttribute('attendance_evidence'), JSON_THROW_ON_ERROR));
    }

    public function test_biometric_attendance_is_preserved_exactly(): void
    {
        $record = AttendanceRecord::query()->where('employee_id', $this->employee->getKey())->firstOrFail(); $record->update(['punch_count' => 1, 'check_in_at' => '2026-10-01 03:00:00']);
        $before = $record->refresh()->getRawOriginal(); $this->action($this->approvedProposal(), 'post', $this->maker);
        $this->assertSame($before, $record->refresh()->getRawOriginal());
    }

    public function test_linked_raw_punch_is_preserved_even_when_counter_is_zero(): void
    {
        $record = AttendanceRecord::query()->where('employee_id', $this->employee->getKey())->firstOrFail();
        $id = DB::table('attendance_raw_punches')->insertGetId(['company_id' => $this->company->getKey(), 'employee_id' => $this->employee->getKey(), 'punched_at' => '2026-10-01 03:00:00', 'source' => 'manual']);
        DB::table('attendance_record_punches')->insert(['attendance_record_id' => $record->getKey(), 'raw_punch_id' => $id]);
        $before = $record->refresh()->getRawOriginal(); $this->action($this->approvedProposal(), 'post', $this->maker);
        $this->assertSame($before, $record->refresh()->getRawOriginal()); $this->assertDatabaseHas('attendance_record_punches', ['raw_punch_id' => $id]);
    }

    public function test_other_employee_attendance_is_not_finalized_or_modified(): void
    {
        $employee = Employee::query()->where('user_id', $this->nativeReviewer->getKey())->firstOrFail();
        $record = AttendanceRecord::query()->create(['company_id' => $this->company->getKey(), 'employee_id' => $employee->getKey(), 'attendance_date' => '2026-10-01', 'attendance_status' => 'absent', 'source' => 'finalizer']);
        $before = $record->refresh()->getRawOriginal(); $this->action($this->approvedProposal(), 'post', $this->maker);
        $this->assertSame($before, $record->refresh()->getRawOriginal());
    }

    public function test_past_attendance_is_refinalized_for_only_the_source_employee(): void
    {
        $shift = AttendanceShift::query()->create(['company_id' => $this->company->getKey(), 'name' => 'Day', 'code' => 'C2-D', 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'working_days' => ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun']]);
        EmployeeShiftAssignment::query()->create(['employee_id' => $this->employee->getKey(), 'shift_id' => $shift->getKey(), 'effective_from' => '2026-01-01', 'status' => 'active']);
        $this->action($this->approvedProposal(), 'post', $this->maker);
        $this->assertDatabaseHas('attendance_records', ['employee_id' => $this->employee->getKey(), 'attendance_date' => '2026-10-01', 'attendance_status' => 'absent']);
        $this->assertDatabaseHas('attendance_finalization_runs', ['employees_checked' => 1, 'status' => 'employee_completed']);
    }

    public function test_half_day_reversal_preserves_other_approved_used_days(): void
    {
        $half = $this->newLeave('2026-10-02', true, true); $firstId = $this->leave->getKey(); $this->leave = $half;
        $this->action($this->approvedProposal(), 'post', $this->maker);
        $receipt = LeaveCancellationCompensation::query()->firstOrFail(); $balance = $receipt->getAttribute('balance_evidence');
        $this->assertSame('1.50', $balance['before']['used_days']); $this->assertSame('1.00', $balance['after']['used_days']);
        $this->assertDatabaseHas('employee_leave_requests', ['id' => $firstId, 'status' => 'approved']);
    }

    public function test_pending_reservation_is_not_released_by_another_leave_cancellation(): void
    {
        $this->newLeave('2026-10-02', false, false); $this->action($this->approvedProposal(), 'post', $this->maker);
        $balance = LeaveCancellationCompensation::query()->firstOrFail()->getAttribute('balance_evidence');
        $this->assertSame('1.00', $balance['before']['pending_days']); $this->assertSame('1.00', $balance['after']['pending_days']);
    }

    public function test_later_balance_and_manual_attendance_changes_do_not_reinterpret_receipt(): void
    {
        $approved = $this->approvedProposal(); $posted = $this->action($approved, 'post', $this->maker);
        $this->newLeave('2026-10-02', false, true);
        AttendanceRecord::query()->updateOrCreate(['company_id' => $this->company->getKey(), 'employee_id' => $this->employee->getKey(), 'attendance_date' => '2026-10-01'], ['attendance_status' => 'present', 'source' => 'manual', 'is_manual' => true]);
        $this->assertSame($posted, $this->action($approved, 'post', $this->maker));
        $this->assertDatabaseHas('employee_leave_balances', ['employee_id' => $this->employee->getKey(), 'used_days' => 1]);
        $this->assertDatabaseHas('attendance_records', ['employee_id' => $this->employee->getKey(), 'attendance_date' => '2026-10-01', 'attendance_status' => 'present']);
    }

    public function test_direct_native_and_application_callbacks_require_coordinator_permit(): void
    {
        $approved = $this->approvedProposal();
        try { app(LeaveCancellationApplication::class)->apply($this->maker, LeaveCancellationRequest::query()->findOrFail($approved['request_id'])); $this->fail('Expected application permit guard.'); }
        catch (AuthorizationException) { $this->assertSame('approved', $this->leave->refresh()->getAttribute('status')); }
        $this->expectException(AuthorizationException::class);
        app(NativeLeaveWorkflow::class)->cancelApprovedShared($this->maker, (int) $this->leave->getKey(), 2, $approved['request_id'], 'Travel cancelled; request leave cancellation');
    }

    public function test_http_post_and_historical_screens_show_verified_application(): void
    {
        $approved = $this->approvedProposal();
        $data = ['company_id' => $this->company->getKey(), 'revision' => $approved['revision'], 'action' => 'post', 'key' => 'c2-http-apply-key-0001', 'reason' => 'Apply'];
        $this->actingAs($this->maker)->post('/erp/leave-cancellations/'.$approved['request_id'], $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($this->maker)->post('/erp/leave-cancellations/'.$approved['request_id'], $data)->assertSessionHasNoErrors();
        $this->actingAs($this->maker)->get($this->url($approved['request_id']))->assertOk()->assertInertia(fn (Assert $page) => $page->where('cancellation.state', 'posted')->where('canPost', false)->where('sourceIssue', null)->where('application.released_days', '1.00')->missing('application.balance_evidence')->missing('application.attendance_evidence'));
        $this->actingAs($this->nativeReviewer)->get('/erp/approvals/'.$this->originalApprovalId.'?company_id='.$this->company->getKey())->assertOk()->assertInertia(fn (Assert $page) => $page->where('approval.state', 'approved')->where('nativeState', 'cancelled'));
    }

    public function test_compensation_model_is_append_only_and_no_notification_or_accounting_effects_are_created(): void
    {
        $this->action($this->approvedProposal(), 'post', $this->maker);
        $this->assertDatabaseCount('business_notification_deliveries', 0); $this->assertDatabaseCount('journal_entries', 0);
        $this->expectException(\LogicException::class); LeaveCancellationCompensation::query()->firstOrFail()->delete();
    }

    public function test_receipt_failure_after_native_changes_rolls_back_the_complete_batch(): void
    {
        $approved = $this->approvedProposal(); $before = $this->nativeState();
        LeaveCancellationCompensation::creating(static function (): void { throw new \RuntimeException('Receipt write failed'); });
        try {
            try { $this->action($approved, 'post', $this->maker); $this->fail('Expected receipt failure.'); }
            catch (\RuntimeException $exception) { $this->assertSame('Receipt write failed', $exception->getMessage()); }
        } finally {
            LeaveCancellationCompensation::getEventDispatcher()->forget('eloquent.creating: '.LeaveCancellationCompensation::class);
        }
        $this->assertSame($before, $this->nativeState()); $this->assertDatabaseCount('leave_cancellation_events', 3); $this->assertDatabaseCount('leave_cancellation_compensations', 0); $this->assertDatabaseCount('leave_cancellation_claims', 1);
        $this->assertSame('posted', $this->action($approved, 'post', $this->maker)['state']);
    }

    public function test_receipt_balance_arithmetic_is_checked_even_with_a_recomputed_outer_hash(): void
    {
        $approved = $this->approvedProposal(); $this->action($approved, 'post', $this->maker);
        $receipt = LeaveCancellationCompensation::query()->firstOrFail(); $proof = $receipt->getAttribute('balance_evidence'); $proof['after']['used_days'] = '999.00';
        $receipt->setAttribute('balance_evidence', $proof);
        $hash = app(\App\Services\ERP\Approval\ApprovalPayload::class)->hash(app(\App\Services\ERP\Approval\Leave\LeaveCancellationCompensationEvidence::class)->data($receipt));
        DB::table('leave_cancellation_compensations')->where('id', $receipt->getKey())->update(['balance_evidence' => json_encode($proof, JSON_THROW_ON_ERROR), 'payload_hash' => $hash]);
        $this->invalid(fn () => $this->action($approved, 'post', $this->maker));
    }

    public function test_protected_attendance_fingerprint_mismatch_is_checked_beyond_outer_hash(): void
    {
        AttendanceRecord::query()->where('employee_id', $this->employee->getKey())->update(['is_manual' => true]);
        $approved = $this->approvedProposal(); $this->action($approved, 'post', $this->maker);
        $receipt = LeaveCancellationCompensation::query()->firstOrFail(); $proof = $receipt->getAttribute('attendance_evidence'); $proof['after']['rows'][0]['fingerprint'] = str_repeat('0', 64);
        $receipt->setAttribute('attendance_evidence', $proof);
        $hash = app(\App\Services\ERP\Approval\ApprovalPayload::class)->hash(app(\App\Services\ERP\Approval\Leave\LeaveCancellationCompensationEvidence::class)->data($receipt));
        DB::table('leave_cancellation_compensations')->where('id', $receipt->getKey())->update(['attendance_evidence' => json_encode($proof, JSON_THROW_ON_ERROR), 'payload_hash' => $hash]);
        $this->invalid(fn () => $this->action($approved, 'post', $this->maker));
    }

    private function newLeave(string $day, bool $half, bool $approve): \App\Models\EmployeeLeaveRequest
    {
        $row = app(NativeLeaveWorkflow::class)->create($this->maker, ['employee_id' => $this->employee->getKey(), 'leave_type_id' => $this->leave->getAttribute('leave_type_id'), 'start_date' => $day, 'end_date' => $day, 'duration_type' => $half ? 'half_day' : 'full_day', 'half_day_period' => $half ? 'first_half' : null, 'reason' => 'Other leave']);
        if ($approve) {
            $engine = app(ApprovalRequestEngine::class);
            $submitted = $engine->submit($this->maker, (int) $this->company->getKey(), 'hrm.leave_request', (int) $row->getKey(), 1, 'c2-other-submit-'.$row->getKey().'0001');
            $engine->act($this->nativeReviewer, (int) $this->company->getKey(), $submitted['request_id'], 1, 'approve', 'c2-other-approve-'.$row->getKey().'0001');
        }

        return $row->refresh();
    }
}
