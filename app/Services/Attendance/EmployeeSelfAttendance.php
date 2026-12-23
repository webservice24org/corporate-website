<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\AttendanceSetting;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EmployeeSelfAttendance
{
    public static function eligible(User $user): bool
    {
        return $user->employee()->where('employment_status', 'active')
            ->whereHas('company', fn ($q) => $q->where('status', 'active'))->exists();
    }

    public function employee(User $user, bool $lock = false): Employee
    {
        $query = $user->employee()->where('employment_status', 'active')
            ->whereHas('company', fn ($q) => $q->where('status', 'active'));
        if ($lock) {
            $query->lockForUpdate();
        }
        $employee = $query->first();
        abort_unless($employee, 403, 'An active linked employee account is required.');
        return $employee->load(['company', 'user.profile', 'designation', 'department']);
    }

    public function timezone(Employee $employee): string
    {
        $timezone = AttendanceSetting::query()->where('company_id', $employee->company_id)
            ->where('is_active', true)->value('timezone') ?: ($employee->company->timezone ?: 'Asia/Dhaka');
        if (!in_array($timezone, timezone_identifiers_list(), true) && $timezone !== 'UTC') {
            throw ValidationException::withMessages(['direction' => 'The company attendance timezone is invalid. Contact HR.']);
        }
        return $timezone;
    }

    public function localTime(?string $utc, string $zone): ?string
    {
        return $utc ? CarbonImmutable::parse($utc, 'UTC')->setTimezone($zone)->format('Y-m-d H:i:s') : null;
    }

    private function trialRows(Employee $employee, string $date)
    {
        return DB::table('employee_self_attendance_punches')->where('employee_id', $employee->id)
            ->where('company_id', $employee->company_id)->where('attendance_date', $date);
    }

    public function day(Employee $employee, CarbonImmutable $now, string $date): ?array
    {
        $assignments = EmployeeShiftAssignment::query()->where('employee_id', $employee->id)
            ->effectiveOn($date)->with('shift')->get();
        // Ambiguous overlapping assignments cannot be resolved safely by a browser.
        if ($assignments->count() !== 1) {
            return null;
        }
        $shift = $assignments->first()->shift;
        if (!$shift || $shift->status !== 'active' || (int) $shift->company_id !== (int) $employee->company_id) {
            return null;
        }
        $start = CarbonImmutable::parse($date.' '.$shift->start_time, $now->timezone);
        $end = CarbonImmutable::parse($date.' '.$shift->end_time, $now->timezone);
        if ($shift->crosses_midnight || $end->lte($start)) {
            $end = $end->addDay();
        }
        $days = $shift->working_days;
        // Match the existing processor: ISO weekdays, Sunday 0, and named days.
        $normalized = array_map(fn ($day) => strtolower(trim((string) $day)), is_array($days) ? $days : []);
        $workingDay = empty($days) || in_array((string) $start->dayOfWeekIso, $normalized, true)
            || ($start->isSunday() && in_array('0', $normalized, true))
            || in_array(strtolower($start->format('l')), $normalized, true)
            || in_array(strtolower($start->format('D')), $normalized, true);
        $rows = $this->trialRows($employee, $date)->get()->keyBy('direction');
        $in = $rows->get('check_in');
        $out = $rows->get('check_out');
        // Self check-in may begin in the configured early-arrival window and
        // stays open for the entire scheduled shift. The old after-start cutoff
        // must not prevent a late employee from recording real attendance.
        $inOpens = $start->subMinutes($shift->check_in_window_before_minutes);
        $inCloses = $end;
        $outOpens = $end->subMinutes($shift->check_out_window_before_minutes);
        $outCloses = $end->addMinutes($shift->check_out_window_after_minutes);
        $inWindow = $now->gte($inOpens) && $now->lt($inCloses);
        $outWindow = $now->betweenIncluded($outOpens, $outCloses);
        $sameShift = !$in || (int) $in->shift_id === (int) $shift->id;
        $commonReason = match (true) {
            !$employee->self_attendance_enabled => 'Self attendance is disabled for your employee account. Contact HR.',
            !AttendanceProductionPolicy::selfAllowed($employee, $date) => 'Your attendance policy is device-only. Use the assigned attendance device.',
            AttendanceProductionPolicy::payrollLocked((int) $employee->company_id, $date) => 'Payroll is locked, processing or closed for this work date. Contact HR.',
            !$workingDay => 'This is not a scheduled working day for your shift. Contact HR if you are required to work.',
            default => null,
        };
        $time = fn (CarbonImmutable $value) => $value->format('d M Y, H:i');
        // The reason is also the eligibility decision; the challenge and the
        // final locked write both use state(), so the UI cannot bypass a guard.
        $inReason = match (true) {
            $in !== null => 'Check-in has already been recorded for this work date.',
            $out !== null => 'Check-out already exists for this work date. Contact HR if the record is incorrect.',
            $commonReason !== null => $commonReason,
            $now->lt($inOpens) => 'Check-in opens on '.$time($inOpens).' (company time).',
            $now->gte($inCloses) => 'Check-in closed when your shift ended on '.$time($inCloses).' (company time). Contact HR for attendance correction.',
            default => null,
        };
        $outReason = match (true) {
            $out !== null => 'Check-out and your daily work submission have already been recorded.',
            $commonReason !== null => $commonReason,
            $in === null && $now->gt($outCloses) => 'No self check-in was recorded, and checkout closed on '.$time($outCloses).' (company time). Contact HR.',
            $in === null => 'Complete your self check-in first. Checkout opens on '.$time($outOpens).' (company time).',
            !$sameShift => 'Your assigned shift has changed since check-in. Contact HR to resolve the attendance record.',
            $now->lt($outOpens) => 'Checkout opens on '.$time($outOpens).' (company time).',
            $now->gt($outCloses) => 'Checkout closed on '.$time($outCloses).' (company time). Contact HR for attendance correction.',
            $now->utc()->lte(CarbonImmutable::parse($in->punched_at, 'UTC')) => 'Checkout must be after your recorded check-in time. Please refresh and try again.',
            default => null,
        };
        return [
            'date' => $date,
            'shift_id' => $shift->id,
            'shift_name' => $shift->name,
            'scheduled_start' => $start->format('Y-m-d H:i:s'),
            'scheduled_end' => $end->format('Y-m-d H:i:s'),
            'check_in' => $this->localTime($in?->punched_at, $now->timezoneName),
            'check_out' => $this->localTime($out?->punched_at, $now->timezoneName),
            'can_check_in' => $inReason === null,
            'can_check_out' => $outReason === null,
            'check_in_reason' => $inReason,
            'check_out_reason' => $outReason,
            'in_window' => $inWindow,
            'out_window' => $outWindow,
            'overnight' => $end->toDateString() !== $start->toDateString(),
            'working_day' => $workingDay,
            'check_in_opens' => $inOpens->toIso8601String(),
            'check_in_closes' => $inCloses->toIso8601String(),
            'check_out_opens' => $outOpens->toIso8601String(),
            'check_out_closes' => $outCloses->toIso8601String(),
        ];
    }

    private function missingShiftReason(Employee $employee, string $date): string
    {
        if (!$employee->self_attendance_enabled) {
            return 'Self attendance is disabled for your employee account. Contact HR.';
        }
        if (!AttendanceProductionPolicy::selfAllowed($employee, $date)) {
            return 'Your attendance policy is device-only. Use the assigned attendance device.';
        }

        $assignments = EmployeeShiftAssignment::query()->where('employee_id', $employee->id)
            ->effectiveOn($date)->with('shift')->get();
        if ($assignments->isEmpty()) {
            return 'No active shift is assigned for '.$date.'. Contact HR to assign a shift.';
        }
        if ($assignments->count() > 1) {
            return 'Multiple active shift assignments overlap for '.$date.'. Contact HR to correct the schedule.';
        }
        $shift = $assignments->first()->shift;
        if (!$shift || (int) $shift->company_id !== (int) $employee->company_id) {
            return 'The assigned shift is missing or belongs to another company. Contact HR.';
        }
        if ($shift->status !== 'active') {
            return 'Your assigned shift is inactive. Contact HR.';
        }
        // Assignments could change during the request; fail closed.
        return 'No usable shift was resolved. Refresh attendance or contact HR.';
    }

    public function state(Employee $employee, CarbonImmutable $now): array
    {
        $local = $now->setTimezone($this->timezone($employee));
        $today = $this->day($employee, $local, $local->toDateString());
        $yesterday = $this->day($employee, $local, $local->subDay()->toDateString());
        $tomorrow = $this->day($employee, $local, $local->addDay()->toDateString());
        // Show the prior overnight shift while it is still in progress or
        // awaiting checkout, even before its checkout window opens.
        if ($yesterday && $yesterday['overnight'] && $yesterday['check_in'] && !$yesterday['check_out']
            && $local->lte(CarbonImmutable::parse($yesterday['check_out_closes']))) {
            return $yesterday;
        }
        // A late arrival after midnight belongs to the still-running overnight
        // shift, not the next shift's pre-start window. Keep it selected even
        // when a policy blocks the punch, so the actual reason is visible.
        if ($yesterday && $yesterday['overnight']
            && $local->lt(CarbonImmutable::parse($yesterday['check_in_closes']))) {
            return $yesterday;
        }
        if ($today && ($today['can_check_in'] || $today['can_check_out'] || ($today['check_in'] && !$today['check_out']))) {
            return $today;
        }
        if ($tomorrow && $tomorrow['can_check_in']) {
            return $tomorrow;
        }
        if ($today) {
            return $today;
        }
        $reason = $this->missingShiftReason($employee, $local->toDateString());
        return [
            'date' => $local->toDateString(), 'shift_id' => null, 'shift_name' => null,
            'scheduled_start' => null, 'scheduled_end' => null, 'check_in' => null, 'check_out' => null,
            'can_check_in' => false, 'can_check_out' => false, 'working_day' => false,
            'check_in_reason' => $reason, 'check_out_reason' => $reason,
            'check_in_opens' => null, 'check_in_closes' => null,
            'check_out_opens' => null, 'check_out_closes' => null,
        ];
    }

    public function availableState(Employee $employee, array $input, CarbonImmutable $now): array
    {
        abort_unless($employee->self_attendance_enabled, 403, 'Self attendance is disabled for your employee account. Contact HR.');
        $state = $this->state($employee, $now);
        if ($state['date'] !== $input['attendance_date'] || (int) $state['shift_id'] !== (int) $input['shift_id']) {
            $message = $state['shift_id'] === null
                ? $state['check_in_reason']
                : 'Your current shift or work date has changed. Refresh attendance and capture again.';
            throw ValidationException::withMessages(['direction' => $message]);
        }
        if (!$state['can_'.$input['direction']]) {
            throw ValidationException::withMessages(['direction' => $state[$input['direction'].'_reason'] ?? 'This punch is no longer available. Refresh attendance.']);
        }
        return $state;
    }

    public function punch(User $user, array $input, ?array $challenge, SelfAttendanceEvidence $evidence): void
    {
        $workItems = SelfAttendanceWorkList::normalized($input);
        $employee = $this->employee($user);
        $this->availableState($employee, $input, CarbonImmutable::now('UTC'));
        $evidence->assertChallenge($challenge, $user, $employee, $input);
        AttendanceProductionPolicy::assertLocation($employee,$input['attendance_date'],$input);
        $jpeg = $evidence->compress($input['selfie']);
        $path = $evidence->path();

        try {
            // Re-check authorization, shift, and challenge under the employee lock.
            // The unique employee/date/direction key is the final duplicate guard.
            // No transaction retries around file-system effects.
            $savedPunchId = DB::transaction(function () use ($user, $input, $challenge, $evidence, $jpeg, $path, $workItems, $employee) {
                $companyId = (int) $employee->company_id;
                Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
                $employee = $this->employee($user, true);
                if ((int) $employee->company_id !== $companyId) {
                    throw ValidationException::withMessages(['direction' => 'Employee company changed. Start a fresh capture.']);
                }
                $now = CarbonImmutable::now('UTC');
                $state = $this->availableState($employee, $input, $now);
                $evidence->assertChallenge($challenge, $user, $employee, $input);
                AttendanceProductionPolicy::assertLocation($employee,$state['date'],$input);
                if (AttendanceProductionPolicy::payrollLocked((int)$employee->company_id,$state['date'],true)) {
                    throw ValidationException::withMessages(['direction'=>'Payroll is locked for this date.']);
                }
                $evidence->save($path, $jpeg);
                $punchId = DB::table('employee_self_attendance_punches')->insertGetId([
                    'company_id' => $employee->company_id,
                    'employee_id' => $employee->id,
                    'shift_id' => $state['shift_id'],
                    'attendance_date' => $state['date'],
                    'direction' => $input['direction'],
                    'punched_at' => $now->format('Y-m-d H:i:s'),
                    'timezone' => $this->timezone($employee),
                    'status' => $input['direction'] === 'check_out' ? 'phase4_work_trial' : 'phase3_evidence_trial',
                    'latitude' => $input['latitude'],
                    'longitude' => $input['longitude'],
                    'accuracy_m' => $input['accuracy_m'],
                    'selfie_path' => $path,
                    'selfie_bytes' => strlen($jpeg),
                    'selfie_sha256' => hash('sha256', $jpeg),
                    'evidence_received_at' => $now->format('Y-m-d H:i:s'),
                ]);
                if ($input['direction'] === 'check_out') {
                    SelfAttendanceWorkList::insertForCheckout((int) $punchId, $workItems);
                }
                return (int)$punchId;
            });
        } catch (\Throwable $error) {
            $evidence->discardUnreferenced($path);
            throw $error;
        }
        \App\Services\Notifications\AttendanceBellSync::afterSaved('self',$savedPunchId);
    }
}
