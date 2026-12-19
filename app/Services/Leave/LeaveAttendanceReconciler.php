<?php

declare(strict_types=1);

namespace App\Services\Leave;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSetting;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLeaveRequest;
use App\Models\LeaveType;
use App\Services\Attendance\AttendanceDayFinalizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeaveAttendanceReconciler
{
    public function __construct(private readonly AttendanceDayFinalizer $finalizer) {}

    public function reconcile(EmployeeLeaveRequest $request): int
    {
        return $this->synchronize($request, false, null);
    }

    public function reverse(EmployeeLeaveRequest $request, ?int $runBy = null): int
    {
        return $this->synchronize($request, true, $runBy);
    }

    private function synchronize(EmployeeLeaveRequest $request, bool $reverse, ?int $runBy): int
    {
        return DB::transaction(function () use ($request, $reverse, $runBy): int {
            $companyId = (int) $request->getAttribute('company_id');
            $company = Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            Employee::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($request->getAttribute('employee_id'));
            $row = EmployeeLeaveRequest::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($request->getKey());
            if ((int) $row->getAttribute('employee_id') !== (int) $request->getAttribute('employee_id')) {
                throw ValidationException::withMessages(['leave' => 'Attendance source ownership changed.']);
            }
            if ($row->getAttribute('status') !== ($reverse ? 'cancelled' : 'approved')) {
                return 0;
            }
            $type = LeaveType::query()->where('company_id', $companyId)->findOrFail($row->getAttribute('leave_type_id'));
            $start = $row->getAttribute('start_date');
            $end = $row->getAttribute('end_date');
            if ($end->lessThan($start) || $start->diffInDays($end) > 365) {
                throw ValidationException::withMessages(['leave' => 'Attendance reconciliation range exceeds 366 days.']);
            }
            $setting = AttendanceSetting::query()->where('company_id', $companyId)->where('is_active', true)->first();
            $timezone = $setting?->getAttribute('timezone') ?: $company->getAttribute('timezone') ?: 'Asia/Dhaka';
            $today = CarbonImmutable::now($timezone)->toDateString();
            $changed = 0;
            for ($date = CarbonImmutable::parse($start); $date->lessThanOrEqualTo($end); $date = $date->addDay()) {
                $day = $date->toDateString();
                $record = AttendanceRecord::query()->where('company_id', $companyId)->where('employee_id', $row->getAttribute('employee_id'))->whereDate('attendance_date', $day)->lockForUpdate()->first();
                if ($record === null || $record->getAttribute('is_manual') || (int) $record->getAttribute('punch_count') > 0 || $record->getAttribute('check_in_at') !== null || $record->getAttribute('check_out_at') !== null || $record->rawPunches()->exists()) {
                    continue;
                }
                $details = $record->getAttribute('calculation_details');
                $details = is_array($details) ? $details : [];
                if ($reverse) {
                    $leave = $details['leave'] ?? null;
                    if ($record->getAttribute('attendance_status') !== 'leave' || ! is_array($leave) || (int) ($leave['request_id'] ?? 0) !== (int) $row->getKey()) {
                        continue;
                    }
                    $record->delete();
                    $changed++;
                    // Current/future dates are explicitly deferred; past-date failures propagate.
                    if ($day < $today) {
                        $this->finalizer->finalizeEmployee($companyId, (int) $row->getAttribute('employee_id'), $day, $runBy);
                    }
                } else {
                    if ($record->getAttribute('attendance_status') !== 'absent') {
                        continue;
                    }
                    $details['leave'] = ['request_id' => (int) $row->getKey(), 'leave_type_id' => (int) $type->getKey(), 'leave_type_name' => $type->getAttribute('name'), 'leave_type_code' => $type->getAttribute('code'), 'is_paid' => $type->getAttribute('is_paid'), 'duration_type' => $row->getAttribute('duration_type'), 'half_day_period' => $row->getAttribute('half_day_period')];
                    $details['previous_attendance_status'] = 'absent';
                    $details['leave_reconciled_at'] = now()->toIso8601String();
                    $details['leave_reconciliation_pending'] = false;
                    $record->fill(['attendance_status' => 'leave', 'calculation_details' => $details, 'processed_at' => now()])->save();
                    $changed++;
                }
            }

            return $changed;
        });
    }
}
