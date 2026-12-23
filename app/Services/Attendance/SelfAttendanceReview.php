<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\AttendanceRawPunch;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSetting;
use App\Models\AttendanceShift;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLeaveRequest;
use App\Models\EmployeeShiftAssignment;
use App\Models\PayrollPeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class SelfAttendanceReview
{
    public const TABLE = 'employee_self_attendance_reviews';
    public const PUNCHES = 'employee_self_attendance_punches';

    /** Device logs arriving after a reviewed day stay pending, visible in raw logs,
     * but are not auto-assigned to this or an adjacent shift. No device row is deleted. */
    public static function excludeReservedWindows($query)
    {
        return $query->whereNotExists(function ($sub) {
            $sub->selectRaw('1')->from(self::TABLE.' as sr')
                ->join(self::PUNCHES.' as sp', 'sp.id', '=', 'sr.checkout_punch_id')
                ->where('sr.decision', 'approved')
                ->whereColumn('sp.company_id', 'attendance_raw_punches.company_id')
                ->whereColumn('sp.employee_id', 'attendance_raw_punches.employee_id')
                ->whereColumn('attendance_raw_punches.punched_at', '>=', 'sr.window_start_utc')
                ->whereColumn('attendance_raw_punches.punched_at', '<=', 'sr.window_end_utc');
        });
    }

    public static function forPunches(array $ids): array
    {
        if (!$ids) return [];
        $rows = DB::table(self::TABLE)->where(fn ($q) => $q->whereIn('checkout_punch_id', $ids)->orWhereIn('checkin_punch_id', $ids))->get();
        $result = [];
        foreach ($rows as $row) {
            $result[$row->checkout_punch_id] = $row->decision;
            if ($row->checkin_punch_id) $result[$row->checkin_punch_id] = $row->decision;
        }
        return $result;
    }

    private function query($query, bool $lock)
    {
        return $lock ? $query->lockForUpdate() : $query;
    }

    private function checkout(int $id, bool $lock = false): object
    {
        $out = $this->query(DB::table(self::PUNCHES)->where('id', $id)->where('direction', 'check_out'), $lock)->first();
        abort_unless($out, 404);
        return $out;
    }

    private function evidenceValid(object $row): bool
    {
        if (!$row->selfie_path || !preg_match('/\Aself-attendance\/[a-f0-9]{48}\.jpg\z/', $row->selfie_path)
            || !$row->selfie_sha256 || !$row->evidence_received_at
            || !is_numeric($row->latitude) || abs((float) $row->latitude) > 90
            || !is_numeric($row->longitude) || abs((float) $row->longitude) > 180
            || !is_numeric($row->accuracy_m) || (float) $row->accuracy_m <= 0) return false;
        try {
            $disk = Storage::disk('local');
            if (!$disk->exists($row->selfie_path) || $disk->size($row->selfie_path) !== (int) $row->selfie_bytes
                || (int) $row->selfie_bytes < 1 || (int) $row->selfie_bytes > 524288) return false;
            return hash_equals($row->selfie_sha256, hash('sha256', $disk->get($row->selfie_path)));
        } catch (\Throwable $error) {
            report($error);
            return false;
        }
    }

    /** Preview and commit share identical checks. In commit mode all reads that decide
     * ownership/eligibility are under locks; a separate company/employee lock precedes these. */
    private function inspect(object $out, bool $lock = false): array
    {
        $employee = $this->query(Employee::query()->whereKey($out->employee_id), $lock)->firstOrFail();
        $company = Company::query()->findOrFail($out->company_id);
        $date = $out->attendance_date;
        $in = $this->query(DB::table(self::PUNCHES)->where('employee_id', $out->employee_id)
            ->where('company_id', $out->company_id)->where('attendance_date', $date)->where('direction', 'check_in'), $lock)->first();
        $review = $this->query(DB::table(self::TABLE)->where('checkout_punch_id', $out->id), $lock)->first();
        $work = SelfAttendanceWorkList::display(SelfAttendanceWorkList::forPunches([$out->id]), (int) $out->id);
        $record = $this->query(AttendanceRecord::query()->where('employee_id', $out->employee_id)->whereDate('attendance_date', $date), $lock)->first();
        $periods = $this->query(PayrollPeriod::query()->where('company_id', $out->company_id)
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->orderBy('id'), $lock)->get();
        $locked = $periods->contains(fn ($period) => $period->is_locked || !in_array($period->status, ['draft','open'], true));
        $setting = $this->query(AttendanceSetting::query()->where('company_id', $out->company_id)->where('is_active', true), $lock)->first();
        $tz = $setting?->timezone ?: ($company->timezone ?: 'Asia/Dhaka');
        $assignments = $this->query(EmployeeShiftAssignment::query()->where('employee_id', $out->employee_id)->effectiveOn($date), $lock)->get();
        $shift = $assignments->count() === 1
            ? $this->query(AttendanceShift::query()->whereKey($assignments->first()->shift_id), $lock)->first() : null;
        $reasons = [];
        if ($review) $reasons[] = 'This checkout already has a final review decision.';
        if ((int) $employee->company_id !== (int) $out->company_id || $employee->employment_status !== 'active' || $company->status !== 'active')
            $reasons[] = 'Employee or company ownership/status has changed.';
        if (!$in || (int) $in->shift_id !== (int) $out->shift_id || $in->punched_at >= $out->punched_at || $out->punched_at > CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'))
            $reasons[] = 'An ordered check-in and checkout from the same assigned shift are required.';
        if (!$in || !$this->evidenceValid($in) || !$this->evidenceValid($out))
            $reasons[] = 'Both punches require intact private selfies and GPS evidence.';
        if (!$work || $out->status !== 'phase4_work_trial') $reasons[] = 'A Phase 4 or later checkout with a saved working list is required.';
        if (AttendanceProductionPolicy::forDay($employee,$date)?->mode === 'device_only') $reasons[] = 'The employee was assigned device-only attendance for this work date.';
        if ($locked) $reasons[] = 'Payroll is locked, processing or closed for this date.';
        $leave = $this->query(EmployeeLeaveRequest::query()->where('company_id', $out->company_id)->where('employee_id', $out->employee_id)
            ->where('status', 'approved')->where('start_date', '<=', $date)->where('end_date', '>=', $date), $lock)->first();
        if ($leave) $reasons[] = 'Approved leave overlaps this day. Resolve leave through the existing workflow before approval.';
        $rawIds = $record ? $record->rawPunches()->pluck('attendance_raw_punches.id')->all() : [];
        $placeholder = $record && !$record->is_manual && $record->source === 'finalizer'
            && in_array($record->attendance_status, ['absent','off_day'], true)
            && !$record->check_in_at && !$record->check_out_at && (int) $record->punch_count === 0 && !$rawIds;
        if ($record && (!$placeholder || (int) $record->company_id !== (int) $out->company_id))
            $reasons[] = 'An official attendance record already exists. It will not be overwritten.';
        $start = $end = $windowStart = $windowEnd = null;
        $raw = collect();
        $overlap = false;
        if (!$shift || $shift->status !== 'active' || (int) $shift->company_id !== (int) $out->company_id || (int) $shift->id !== (int) $out->shift_id
            || ($in && ($in->timezone !== $tz || $out->timezone !== $tz))) {
            $reasons[] = 'Current shift assignment or attendance timezone differs from the submitted punches.';
        } else {
            $start = CarbonImmutable::parse($date.' '.$shift->start_time, $tz);
            $end = CarbonImmutable::parse($date.' '.$shift->end_time, $tz);
            if ($shift->crosses_midnight || $end->lte($start)) $end = $end->addDay();
            $windowStart = $start->subMinutes($shift->check_in_window_before_minutes ?? 180)->utc()->format('Y-m-d H:i:s');
            $windowEnd = $end->addMinutes($shift->check_out_window_after_minutes ?? 360)->utc()->format('Y-m-d H:i:s');
            if (!$in || $in->punched_at < $windowStart || $out->punched_at > $windowEnd)
                $reasons[] = 'Punches fall outside the current shift processing window. Check the shift settings.';
            if ($in && CarbonImmutable::parse($in->punched_at, 'UTC')->diffInSeconds(CarbonImmutable::parse($out->punched_at, 'UTC')) <= (int) ($setting?->duplicate_punch_window_seconds ?? 10))
                $reasons[] = 'The two punches are too close together under the existing duplicate-punch rule.';
            $raw = $this->query(AttendanceRawPunch::query()->where('company_id', $out->company_id)->where('employee_id', $out->employee_id)
                ->where('source', '!=', 'self_attendance')->where(fn($q)=>AttendanceProductionPolicy::excludePolicyIgnored($q,$employee,$date))->whereBetween('punched_at', [$windowStart, $windowEnd])->orderBy('id'), $lock)->get(['id','source','punched_at','processing_status']);
            if ($raw->isNotEmpty()) $reasons[] = 'Device or other raw punches exist in this shift window. Process/review those first; self evidence cannot be added automatically.';
            $overlap = $this->query(DB::table(self::TABLE.' as sr')->join(self::PUNCHES.' as sp', 'sp.id', '=', 'sr.checkout_punch_id')
                ->where('sp.company_id', $out->company_id)->where('sp.employee_id', $out->employee_id)->where('sr.decision', 'approved')
                ->where('sr.checkout_punch_id','!=',$out->id)
                ->where('sr.window_start_utc','<=',$windowEnd)->where('sr.window_end_utc','>=',$windowStart), $lock)->first(['sr.id']);
            if ($overlap) $reasons[] = 'An adjacent approved self-attendance shift has an overlapping punch window. Review the shift configuration first.';
        }
        if ($review?->decision === 'approved') {
            $raw = AttendanceRawPunch::query()->where('company_id', $out->company_id)->where('employee_id', $out->employee_id)
                ->where('source', '!=', 'self_attendance')->whereBetween('punched_at', [$review->window_start_utc, $review->window_end_utc])
                ->orderBy('id')->get(['id','source','punched_at','processing_status']);
        }
        $canRetain = !$review && $record && (int) $record->company_id === (int) $out->company_id
            && $record->source !== 'self_attendance' && !$placeholder
            && ($record->is_manual || $rawIds || $record->check_in_at || $record->check_out_at);
        $token = hash('sha256', json_encode([$out, $in, $work, $record?->getAttributes(), $shift?->getAttributes(),
            $setting?->getAttributes(), $periods->map(fn ($p) => $p->getAttributes())->all(), $raw->map(fn ($p) => $p->getAttributes())->all(), $reasons, (bool) $canRetain], JSON_THROW_ON_ERROR));
        return compact('out','in','employee','company','review','work','record','shift','tz','start','end','windowStart','windowEnd','raw','reasons','canRetain','locked','token');
    }

    public function preview(User $actor, int $id): array
    {
        abort_unless($actor->hasRole('super-admin'), 403);
        return $this->inspect($this->checkout($id));
    }

    public function decide(User $actor, int $id, string $decision, string $note, string $token, AttendanceProcessor $processor): void
    {
        abort_unless($actor->hasRole('super-admin'), 403);
        $note = trim($note);
        if (!in_array($decision, ['approved','rejected','existing_retained'], true) || !preg_match('/[^\s\p{Z}\p{C}]/u', $note) || mb_strlen($note) > 1000)
            throw ValidationException::withMessages(['note' => 'A meaningful review note and valid decision are required.']);
        $initial = $this->checkout($id);
        DB::transaction(function () use ($actor, $id, $initial, $decision, $note, $token, $processor) {
            Company::query()->whereKey($initial->company_id)->lockForUpdate()->firstOrFail();
            Employee::query()->whereKey($initial->employee_id)->lockForUpdate()->firstOrFail();
            $ctx = $this->inspect($this->checkout($id, true), true);
            if ($ctx['review']) throw ValidationException::withMessages(['decision' => 'This checkout has already been reviewed. No changes were made.']);
            if (!hash_equals($ctx['token'], $token)) throw ValidationException::withMessages(['decision' => 'Review details changed. Reload the page and review again before deciding.']);
            $record = null;
            if ($decision === 'approved') {
                if ($ctx['reasons']) throw ValidationException::withMessages(['decision' => implode(' ', $ctx['reasons'])]);
                $rawIds = [];
                foreach ([$ctx['in'], $ctx['out']] as $punch) {
                    // Device stays NULL: an approved mobile punch is not a fabricated biometric device transaction.
                    $rawIds[] = AttendanceRawPunch::create([
                        'company_id' => $punch->company_id, 'employee_id' => $punch->employee_id,
                        'device_id' => null, 'punched_at' => $punch->punched_at,
                        'source_timezone' => $punch->timezone, 'punch_state' => $punch->direction,
                        'source' => 'self_attendance', 'verification_method' => 'reviewed_selfie_gps',
                        'source_record_id' => (string) $punch->id,
                        'ingestion_key' => hash('sha256', 'approved-self-attendance:'.$punch->id),
                        // Reference original evidence; never duplicate images, coordinates or tasks in raw payload.
                        'processing_status' => 'processed', 'mapped_at' => now(), 'received_at' => now(),
                    ])->id;
                }
                $record = $processor->processReviewedSelfDay((int) $ctx['out']->employee_id, $ctx['out']->attendance_date, $rawIds);
                if (!$record || $record->source !== 'self_attendance' || !$record->check_out_at || (int) $record->punch_count !== 2)
                    throw ValidationException::withMessages(['decision' => 'The existing attendance processor could not reconcile this pair. Nothing was saved.']);
            } elseif ($decision === 'existing_retained') {
                if (!$ctx['canRetain']) throw ValidationException::withMessages(['decision' => 'No existing official record can be retained.']);
                $record = $ctx['record'];
            }
            DB::table(self::TABLE)->insert([
                'checkout_punch_id' => $id, 'checkin_punch_id' => $ctx['in']?->id,
                'attendance_record_id' => $record?->id, 'decision' => $decision,
                'note' => $note, 'reviewed_by' => $actor->id, 'reviewed_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
                'window_start_utc' => $decision === 'approved' ? $ctx['windowStart'] : null,
                'window_end_utc' => $decision === 'approved' ? $ctx['windowEnd'] : null,
            ]);
        }, 3);
    }
}
