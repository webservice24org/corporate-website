<?php

declare(strict_types=1);

namespace App\Services\Leave;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\EmployeeLeaveBalanceAdjustment;
use App\Models\EmployeeLeaveRequest;
use App\Models\LeaveType;
use Illuminate\Support\Facades\DB;

class LeaveBalanceService
{
    public function getOrCreate(Employee $employee, LeaveType $leaveType, int $year): EmployeeLeaveBalance
    {
        return DB::transaction(function () use ($employee, $leaveType, $year): EmployeeLeaveBalance {
            [$employee, $leaveType] = $this->lock($employee, $leaveType);

            return EmployeeLeaveBalance::query()->firstOrCreate(['employee_id' => $employee->getKey(), 'leave_type_id' => $leaveType->getKey(), 'year' => $year], ['opening_balance' => '0.00', 'entitled_days' => $leaveType->getAttribute('annual_allowance'), 'adjustment_days' => '0.00', 'used_days' => '0.00', 'pending_days' => '0.00']);
        });
    }

    public function recalculate(Employee $employee, LeaveType $leaveType, int $year): EmployeeLeaveBalance
    {
        return DB::transaction(function () use ($employee, $leaveType, $year): EmployeeLeaveBalance {
            [$employee, $leaveType] = $this->lock($employee, $leaveType);
            $balance = $this->getOrCreate($employee, $leaveType, $year);
            $balance = EmployeeLeaveBalance::query()->lockForUpdate()->findOrFail($balance->getKey());
            $base = EmployeeLeaveRequest::query()->where('company_id', $employee->getAttribute('company_id'))->where('employee_id', $employee->getKey())->where('leave_type_id', $leaveType->getKey())->whereYear('start_date', $year);
            $used = (clone $base)->where('status', 'approved')->sum('total_days');
            $pending = (clone $base)->where('status', 'pending')->sum('total_days');
            $adjustments = EmployeeLeaveBalanceAdjustment::query()->where('employee_id', $employee->getKey())->where('leave_type_id', $leaveType->getKey())->where('year', $year)->sum('days');
            $balance->fill(['entitled_days' => $leaveType->getAttribute('annual_allowance'), 'used_days' => $used, 'pending_days' => $pending, 'adjustment_days' => $adjustments])->save();

            return $balance->refresh();
        });
    }

    /** @return array{Employee, LeaveType} */
    private function lock(Employee $employee, LeaveType $type): array
    {
        $companyId = (int) $employee->getAttribute('company_id');
        Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
        $employee = Employee::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($employee->getKey());
        $type = LeaveType::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($type->getKey());

        return [$employee, $type];
    }
}
