<?php

declare(strict_types=1);

namespace App\Services\Leave;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\EmployeeLeaveRequest;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\ERP\Approval\Leave\LeaveApprovalActivation;
use App\Services\ERP\Approval\Leave\LeaveSharedDecisionGuard;
use App\Services\ERP\Approval\Leave\LeaveCancellationPostingGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class NativeLeaveWorkflow
{
    public function __construct(private readonly LeaveCompanyAccess $access, private readonly LeaveDayCalculator $days, private readonly LeaveBalanceService $balances, private readonly LeaveAttendanceReconciler $attendance, private readonly LeaveDecisionEvidence $evidence) {}

    /** @param array<string, mixed> $input */
    public function create(User $actor, array $input, ?UploadedFile $file = null): EmployeeLeaveRequest
    {
        if (array_diff(array_keys($input), ['employee_id', 'leave_type_id', 'start_date', 'end_date', 'duration_type', 'half_day_period', 'reason']) !== []) { $this->fail('Unexpected leave fields.'); }
        $data = Validator::make($input, ['employee_id' => ['required', 'integer', 'min:1'], 'leave_type_id' => ['required', 'integer', 'min:1'], 'start_date' => ['required', 'date_format:Y-m-d'], 'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'], 'duration_type' => ['required', Rule::in(['full_day', 'half_day'])], 'half_day_period' => ['nullable', Rule::requiredIf(($input['duration_type'] ?? null) === 'half_day'), Rule::in(['first_half', 'second_half'])], 'reason' => ['nullable', 'string', 'max:3000']])->validate();
        Validator::make(['attachment' => $file], ['attachment' => ['nullable', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png,webp']])->validate();
        $employee = Employee::query()->findOrFail((int) $data['employee_id']);
        $companyId = (int) $employee->getAttribute('company_id');
        $this->access->authorize($actor, $companyId, 'erp.leave-requests.create', true);
        $this->range($data['start_date'], $data['end_date'], $data['duration_type']);
        $stored = null;
        try {
            return DB::transaction(function () use ($actor, $data, $file, $companyId, &$stored): EmployeeLeaveRequest {
                Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
                $this->access->authorize($actor, $companyId, 'erp.leave-requests.create', true);
                $activation = app(LeaveApprovalActivation::class)->captureForNewLeave($companyId);
                $employee = Employee::query()->where('company_id', $companyId)->where('employment_status', 'active')->lockForUpdate()->findOrFail((int) $data['employee_id']);
                $type = LeaveType::query()->where('company_id', $companyId)->where('status', 'active')->lockForUpdate()->findOrFail((int) $data['leave_type_id']);
                if (($data['duration_type'] === 'half_day' && ! $type->getAttribute('allow_half_day')) || ($type->getAttribute('requires_attachment') && $file === null)) { $this->fail('Half-day or attachment requirements are not satisfied.'); }
                if (EmployeeLeaveRequest::query()->where('company_id', $companyId)->where('employee_id', $employee->getKey())->whereIn('status', ['pending', 'approved'])->whereDate('start_date', '<=', $data['end_date'])->whereDate('end_date', '>=', $data['start_date'])->exists()) { $this->fail('An overlapping pending or approved request already exists.'); }
                $days = number_format($this->days->calculate($employee, $type, $data['start_date'], $data['end_date'], $data['duration_type']), 2, '.', '');
                if (bccomp($days, '0', 2) <= 0) { $this->fail('The selected dates contain no chargeable leave days.'); }
                $balance = $this->balances->recalculate($employee, $type, (int) substr($data['start_date'], 0, 4));
                $available = $this->available($balance);
                if (bccomp($available, $days, 2) < 0) { $this->fail('Insufficient leave balance.'); }
                $fileHash = null;
                if ($file !== null) {
                    if (config('filesystems.disks.local.driver') !== 'local') { $this->fail('Leave attachments require the configured private local disk.'); }
                    $root = Storage::disk('local')->path(''); $publicRoot = Storage::disk('public')->path('');
                    $normalize = static fn (string $path): string => rtrim(strtolower(str_replace('\\', '/', realpath($path) ?: $path)), '/').'/';
                    if (str_starts_with($normalize($root), $normalize(public_path())) || str_starts_with($normalize($root), $normalize($publicRoot))) { $this->fail('The leave attachment disk must be outside public storage.'); }
                    $path = $file->getRealPath(); $fileHash = $path === false ? false : hash_file('sha256', $path);
                    if (! is_string($fileHash)) { $this->fail('Attachment could not be verified.'); }
                    $stored = $file->store('leave-attachments/'.$employee->getKey(), 'local');
                    if (! is_string($stored) || $stored === '') { $this->fail('Attachment could not be stored privately.'); }
                }
                $row = EmployeeLeaveRequest::query()->create([...$data, 'half_day_period' => $data['duration_type'] === 'half_day' ? $data['half_day_period'] : null, 'company_id' => $companyId, 'total_days' => $days, 'status' => 'pending', 'created_by' => $actor->getKey(), 'last_edited_by' => $actor->getKey(), 'content_revision' => 1, 'state_revision' => 1, 'attachment' => $stored, 'attachment_disk' => $stored === null ? null : 'local', 'attachment_hash' => $fileHash, 'approval_activation_id' => $activation?->getKey()]);
                $this->balances->recalculate($employee, $type, (int) substr($data['start_date'], 0, 4));
                $this->evidence->record($actor, $row->refresh(), 'create', null);

                return $row;
            });
        } catch (\Throwable $exception) {
            if (is_string($stored) && $stored !== '') { Storage::disk('local')->delete($stored); }
            throw $exception;
        }
    }

    public function decide(User $actor, int $id, int $expectedRevision, string $action, ?string $reason = null): EmployeeLeaveRequest
    {
        return $this->decideInternal($actor, $id, $expectedRevision, $action, $reason, null);
    }

    /** Internal engine callback; no HTTP field may select this path. */
    public function decideShared(User $actor, int $id, int $expectedRevision, string $action, ?string $reason, int $requestId): EmployeeLeaveRequest
    {
        if (DB::transactionLevel() < 1) { throw new \LogicException('Shared leave decisions require the engine transaction.'); }

        return $this->decideInternal($actor, $id, $expectedRevision, $action, $reason, $requestId);
    }

    /** Internal application callback. Requires the request-scoped coordinator permit. */
    public function cancelApprovedShared(User $actor, int $id, int $expectedRevision, int $cancellationId, string $reason): EmployeeLeaveRequest
    {
        if (DB::transactionLevel() < 1) { throw new \LogicException('Cancellation application requires its outer transaction.'); }

        return $this->decideInternal($actor, $id, $expectedRevision, 'cancel', $reason, null, $cancellationId);
    }

    private function decideInternal(User $actor, int $id, int $expectedRevision, string $action, ?string $reason, ?int $sharedRequestId, ?int $cancellationId = null): EmployeeLeaveRequest
    {
        if (! in_array($action, ['approve', 'reject', 'cancel'], true)) { $this->fail('Unknown native leave action.'); }
        $reason = $reason === null ? null : trim($reason);
        if (($reason !== null && mb_strlen($reason) > 2000) || ($action !== 'approve' && ($reason === null || $reason === ''))) { $this->fail('Provide a decision reason of at most 2000 characters.'); }
        $header = EmployeeLeaveRequest::query()->findOrFail($id); $companyId = (int) $header->getAttribute('company_id');
        $permission = 'erp.leave-requests.'.$action;
        $this->access->authorize($actor, $companyId, 'erp.leave-requests.view');
        $this->access->authorize($actor, $companyId, $permission, true);

        return DB::transaction(function () use ($actor, $id, $expectedRevision, $action, $reason, $header, $companyId, $permission, $sharedRequestId, $cancellationId): EmployeeLeaveRequest {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $this->access->authorize($actor, $companyId, 'erp.leave-requests.view');
            $this->access->authorize($actor, $companyId, $permission, true);
            $employee = Employee::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($header->getAttribute('employee_id'));
            $type = LeaveType::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($header->getAttribute('leave_type_id'));
            $row = EmployeeLeaveRequest::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($id);
            if ((int) $row->getAttribute('employee_id') !== (int) $employee->getKey() || (int) $row->getAttribute('leave_type_id') !== (int) $type->getKey()) { $this->fail('Leave ownership changed.'); }
            $this->evidence->verify($row);
            if ((int) $row->getAttribute('state_revision') !== $expectedRevision) { $this->fail('Leave revision changed. Reload the request.'); }
            $from = (string) $row->getAttribute('status');
            if (! in_array($from, $action === 'cancel' ? ['pending', 'approved'] : ['pending'], true)) { $this->fail('This action is not valid from the current leave state.'); }
            if ($cancellationId !== null) {
                if ($action !== 'cancel') { $this->fail('Cancellation application cannot perform another native action.'); }
                app(LeaveCancellationPostingGuard::class)->assert($actor, $row, $cancellationId, $reason);
            } elseif ($sharedRequestId !== null) {
                app(LeaveSharedDecisionGuard::class)->assert($actor, $row, $sharedRequestId, $action);
            } else {
                $shared = DB::table('approval_requests')->where('company_id', $companyId)->where('source_type', 'hrm.leave_request')->where('source_id', $id)->exists();
                if ($shared || ($row->getAttribute('approval_activation_id') !== null && $action !== 'cancel')) { $this->fail('Shared approval is required for this leave. Use its approval inbox. Pausing activation does not permit native bypass.'); }
            }
            if ($action !== 'cancel') {
                $excluded = array_filter([$employee->getAttribute('user_id'), $row->getAttribute('created_by'), $row->getAttribute('last_edited_by')], static fn ($value): bool => $value !== null);
                if (in_array((int) $actor->getKey(), array_map('intval', $excluded), true)) { throw new AuthorizationException('A different independent user must decide this leave request, including super-admins.'); }
            }
            if ($action === 'approve') {
                if ($row->getAttribute('created_by') === null || $row->getAttribute('last_edited_by') === null) { $this->fail('Legacy maker/editor evidence is unknown. Reviewed adoption is required before approval.'); }
                if ($employee->getAttribute('employment_status') !== 'active' || $type->getAttribute('status') !== 'active') { $this->fail('Employee and leave type must be active for approval.'); }
                $start = $row->getAttribute('start_date')->format('Y-m-d'); $end = $row->getAttribute('end_date')->format('Y-m-d');
                $this->range($start, $end, (string) $row->getAttribute('duration_type'));
                if (EmployeeLeaveRequest::query()->where('company_id', $companyId)->where('employee_id', $employee->getKey())->where('id', '!=', $id)->where('status', 'approved')->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $start)->exists()) { $this->fail('An approved leave already covers these dates.'); }
                $days = number_format($this->days->calculate($employee, $type, $start, $end, (string) $row->getAttribute('duration_type')), 2, '.', '');
                if (bccomp($days, (string) $row->getAttribute('total_days'), 2) !== 0 || bccomp($days, '0', 2) <= 0) { $this->fail('Chargeable days changed; review the source request.'); }
                if ($row->getAttribute('duration_type') === 'half_day' && ! $type->getAttribute('allow_half_day')) { $this->fail('Half-day eligibility changed.'); }
                $this->attachment($row, (bool) $type->getAttribute('requires_attachment'));
                $balance = $this->balances->recalculate($employee, $type, (int) substr($start, 0, 4));
                $available = $this->available($balance);
                if (bccomp($available, '0', 2) < 0) { $this->fail('Current reserved leave exceeds the available balance.'); }
            }
            $values = match ($action) {
                'approve' => ['status' => 'approved', 'approved_by' => $actor->getKey(), 'approved_at' => now(), 'rejected_by' => null, 'rejected_at' => null, 'rejection_reason' => null],
                'reject' => ['status' => 'rejected', 'rejected_by' => $actor->getKey(), 'rejected_at' => now(), 'rejection_reason' => $reason],
                default => ['status' => 'cancelled', 'cancelled_by' => $actor->getKey(), 'cancelled_at' => now(), 'cancellation_reason' => $reason],
            };
            $row->fill([...$values, 'state_revision' => $expectedRevision + 1])->save();
            $this->balances->recalculate($employee, $type, (int) $row->getAttribute('start_date')->format('Y'));
            if ($action === 'approve') { $this->attendance->reconcile($row); }
            if ($action === 'cancel' && $from === 'approved') { $this->attendance->reverse($row, (int) $actor->getKey()); }
            $this->evidence->record($actor, $row->refresh(), $action, $from);

            return $row;
        });
    }

    private function range(string $start, string $end, string $duration): void
    {
        if ($start < '2000-01-01' || $end > '2100-12-31') { $this->fail('Use leave dates between 2000 and 2100.'); }
        if (substr($start, 0, 4) !== substr($end, 0, 4)) { $this->fail('Split leave requests at the calendar-year boundary.'); }
        if ($duration === 'half_day' && $start !== $end) { $this->fail('Half-day leave must use one date.'); }
    }

    public function attachment(EmployeeLeaveRequest $row, bool $required): void
    {
        $path = $row->getAttribute('attachment');
        if ($path === null) { if ($required) { $this->fail('An attachment is required.'); } return; }
        $disk = $row->getAttribute('attachment_disk') ?? 'public';
        $prefix = $disk === 'local' ? 'leave-attachments/'.$row->getAttribute('employee_id').'/' : 'employees/'.$row->getAttribute('employee_id').'/leave/';
        if (! in_array($disk, ['local', 'public'], true) || ! str_starts_with((string) $path, $prefix) || str_contains((string) $path, '..') || ! Storage::disk($disk)->exists($path)) { $this->fail('Leave attachment evidence is missing or unsafe.'); }
        $hash = $row->getAttribute('attachment_hash');
        if ($hash !== null && ! hash_equals((string) $hash, hash_file('sha256', Storage::disk($disk)->path($path)) ?: '')) { $this->fail('Attachment content changed.'); }
    }

    private function available(EmployeeLeaveBalance $balance): string
    {
        $entitlement = bcadd((string) $balance->getAttribute('opening_balance'), (string) $balance->getAttribute('entitled_days'), 2);
        $entitlement = bcadd($entitlement, (string) $balance->getAttribute('adjustment_days'), 2);
        $remaining = bcsub($entitlement, (string) $balance->getAttribute('used_days'), 2);

        return bcsub($remaining, (string) $balance->getAttribute('pending_days'), 2);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['leave' => $message]);
    }
}
