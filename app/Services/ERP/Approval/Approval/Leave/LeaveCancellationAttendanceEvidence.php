<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval\Leave;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSetting;
use App\Models\Company;
use App\Models\EmployeeLeaveRequest;
use App\Services\ERP\Approval\ApprovalPayload;
use App\Services\ERP\Approval\ApprovalWorkflowPolicy;
use Carbon\CarbonImmutable;

final class LeaveCancellationAttendanceEvidence
{
    public function __construct(private readonly ApprovalPayload $hash, private readonly ApprovalWorkflowPolicy $policy) {}

    /** Internal caller must hold company/source locks. @return array<string, mixed> */
    public function capture(EmployeeLeaveRequest $leave): array
    {
        $companyId = (int) $leave->getAttribute('company_id');
        $company = Company::query()->findOrFail($companyId);
        $setting = AttendanceSetting::query()->where('company_id', $companyId)->where('is_active', true)->first();
        $timezone = (string) ($setting?->getAttribute('timezone') ?: $company->getAttribute('timezone') ?: 'Asia/Dhaka');
        $start = $leave->getAttribute('start_date')->format('Y-m-d');
        $end = $leave->getAttribute('end_date')->format('Y-m-d');
        if ($end < $start || CarbonImmutable::parse($start)->diffInDays(CarbonImmutable::parse($end)) > 365) {
            $this->policy->fail('Cancellation attendance range exceeds 366 days.');
        }
        $rows = [];
        foreach (AttendanceRecord::query()->where('company_id', $companyId)->where('employee_id', $leave->getAttribute('employee_id'))->whereDate('attendance_date', '>=', $start)->whereDate('attendance_date', '<=', $end)->orderBy('attendance_date')->lockForUpdate()->get() as $row) {
            $details = $row->getAttribute('calculation_details');
            $bound = is_array($details) && is_array($details['leave'] ?? null) && (int) ($details['leave']['request_id'] ?? 0) === (int) $leave->getKey();
            $protected = (bool) $row->getAttribute('is_manual') || (int) $row->getAttribute('punch_count') > 0 || $row->getAttribute('check_in_at') !== null || $row->getAttribute('check_out_at') !== null || $row->rawPunches()->exists();
            $fingerprint = [];
            foreach ($row->getRawOriginal() as $key => $value) {
                if ($value !== null && ! is_scalar($value)) {
                    $this->policy->fail('Attendance fingerprint contains an unsupported value.');
                }
                $fingerprint[$key] = $value === null ? null : (string) $value;
            }
            $rows[] = ['date' => $row->getAttribute('attendance_date')->format('Y-m-d'), 'id' => (int) $row->getKey(), 'status' => (string) $row->getAttribute('attendance_status'), 'protected' => $protected, 'bound' => $bound, 'fingerprint' => $this->hash->hash($fingerprint)];
        }

        return ['timezone' => $timezone, 'observed_on' => CarbonImmutable::now($timezone)->toDateString(), 'rows' => $rows];
    }

    /** Historical proof only; later punches/corrections do not rewrite this receipt.
     * @param  array<string, mixed>  $proof
     * @return array{reversed: int, preserved: int}
     */
    public function verify(EmployeeLeaveRequest $leave, array $proof): array
    {
        $before = $proof['before'] ?? null;
        $after = $proof['after'] ?? null;
        if (! is_array($before) || ! is_array($after) || ! is_string($before['timezone'] ?? null) || $before['timezone'] === '' || ($after['timezone'] ?? null) !== $before['timezone']) {
            $this->policy->fail('Attendance application scope is missing or changed.');
        }
        foreach ([$before, $after] as $capture) {
            $day = $capture['observed_on'] ?? null;
            if (! is_string($day)) {
                $this->policy->fail('Attendance observation date is invalid.');
            }
            $this->policy->day($day);
        }
        $old = $this->rows($leave, $before['rows'] ?? null);
        $new = $this->rows($leave, $after['rows'] ?? null);
        $reversed = 0;
        $preserved = 0;
        foreach ($old as $day => $row) {
            $current = $new[$day] ?? null;
            if (! $row['protected'] && $row['bound'] && $row['status'] === 'leave') {
                if ($current !== null && $current['bound']) {
                    $this->policy->fail('A reversible attendance row still references the cancelled leave.');
                }
                $reversed++;
            } else {
                if ($current === null || $current['id'] !== $row['id'] || $current['fingerprint'] !== $row['fingerprint']) {
                    $this->policy->fail('Protected or unrelated attendance changed during cancellation.');
                }
                $preserved++;
            }
        }
        if (array_diff(array_keys($new), array_keys($old)) !== []) {
            $this->policy->fail('Cancellation unexpectedly created attendance on another date.');
        }

        return ['reversed' => $reversed, 'preserved' => $preserved];
    }

    /** @return array<string, array{date: string, id: int, status: string, protected: bool, bound: bool, fingerprint: string}> */
    private function rows(EmployeeLeaveRequest $leave, mixed $rows): array
    {
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 366) {
            $this->policy->fail('Attendance proof membership is invalid.');
        }
        $start = $leave->getAttribute('start_date')->format('Y-m-d');
        $end = $leave->getAttribute('end_date')->format('Y-m-d');
        $result = [];
        $ids = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['date'] ?? null) || ! is_int($row['id'] ?? null) || ! is_string($row['status'] ?? null)
                || ! is_bool($row['protected'] ?? null) || ! is_bool($row['bound'] ?? null) || ! is_string($row['fingerprint'] ?? null)) {
                $this->policy->fail('Attendance proof row is malformed.');
            }
            $this->policy->day($row['date']);
            if ($row['id'] < 1 || isset($ids[$row['id']]) || $row['date'] < $start || $row['date'] > $end || isset($result[$row['date']]) || ! preg_match('/\A[a-f0-9]{64}\z/', $row['fingerprint'])) {
                $this->policy->fail('Attendance proof identity is invalid or duplicated.');
            }
            $ids[$row['id']] = true;
            $result[$row['date']] = ['date' => $row['date'], 'id' => $row['id'], 'status' => $row['status'], 'protected' => $row['protected'], 'bound' => $row['bound'], 'fingerprint' => $row['fingerprint']];
        }

        return $result;
    }
}
