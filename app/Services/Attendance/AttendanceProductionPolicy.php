<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\AttendanceRawPunch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\PayrollPeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AttendanceProductionPolicy
{
    public const TABLE = 'employee_attendance_policies';
    public const IGNORED = 'phase7_self_only_policy';
    public static function forDay(Employee $e, string $date): ?object
    {
        return DB::table(self::TABLE)->where('company_id',$e->company_id)->where('employee_id',$e->id)
            ->where('effective_from','<=',$date)->orderByDesc('effective_from')->first();
    }
    public static function selfAllowed(Employee $e, string $date): bool
    {
        return (bool)$e->self_attendance_enabled && (self::forDay($e,$date)?->mode ?? 'both') !== 'device_only';
    }
    public static function deviceAllowed(Employee $e, string $date): bool
    {
        return self::forDay($e,$date)?->mode !== 'self_only';
    }
    public static function payrollLocked(int $companyId, string $date, bool $lock = false): bool
    {
        $q = PayrollPeriod::query()->where('company_id',$companyId)->where('start_date','<=',$date)->where('end_date','>=',$date);
        $rows=$lock?$q->orderBy('id')->lockForUpdate()->get(['id','status','is_locked']):$q->get(['id','status','is_locked']);
        return $rows->contains(fn($period)=>$period->is_locked || !in_array($period->status,['draft','open'],true));
    }
    public static function distance(float $a, float $b, float $c, float $d): float
    {
        $lat = deg2rad($c-$a); $lon = deg2rad($d-$b);
        $h = sin($lat/2)**2 + cos(deg2rad($a))*cos(deg2rad($c))*sin($lon/2)**2;
        return 6371000 * 2 * asin(sqrt(min(1,max(0,$h))));
    }
    public static function assertLocation(Employee $e, string $date, array $input): void
    {
        $p = self::forDay($e,$date);
        if (!$p || $p->location_mode !== 'office') return;
        // Conservative containment: the reported accuracy circle must fit within the approved radius.
        $distance = self::distance((float)$p->latitude,(float)$p->longitude,(float)$input['latitude'],(float)$input['longitude']);
        if ($distance+(float)$input['accuracy_m'] > (float)$p->radius_m) {
            throw ValidationException::withMessages(['latitude'=>'Reported location and its accuracy are outside the permitted office radius. Move to the office or improve GPS accuracy and capture again.']);
        }
    }
    public function save(User $actor, Employee $employee, array $data): void
    {
        abort_unless($actor->hasRole('super-admin'),403);
        DB::transaction(function() use($actor,$employee,$data) {
            $company=Company::query()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            $e=Employee::query()->where('company_id',$company->id)->lockForUpdate()->findOrFail($employee->id);
            abort_unless($company->status==='active' && $e->employment_status==='active',422);
            $e->setRelation('company',$company);
            $now=CarbonImmutable::now(app(EmployeeSelfAttendance::class)->timezone($e));
            $date=$data['effective_from'];
            $last=DB::table(self::TABLE)->where('company_id',$company->id)->where('employee_id',$e->id)->max('effective_from');
            // Tomorrow or later, and append-only. Early punches for future shifts must not change their policy.
            if ($date < $now->addDay()->toDateString() || ($last && $date <= $last)
                || DB::table(SelfAttendanceReview::PUNCHES)->where('employee_id',$e->id)->where('company_id',$company->id)->where('attendance_date','>=',$date)->exists()
                || DB::table('attendance_records')->where('employee_id',$e->id)->where('company_id',$company->id)->where('attendance_date','>=',$date)->exists()) {
                throw ValidationException::withMessages(['effective_from'=>'Choose tomorrow or later, after the last policy and all existing attendance dates.']);
            }
            if ($data['mode'] !== 'device_only' && (!$e->user_id || !$e->self_attendance_enabled)) {
                throw ValidationException::withMessages(['mode'=>'Link a user and enable self attendance in the employee record first.']);
            }
            $office=$data['mode'] !== 'device_only' && $data['location_mode']==='office';
            DB::table(self::TABLE)->insert([
                'company_id'=>$company->id,'employee_id'=>$e->id,'effective_from'=>$date,'mode'=>$data['mode'],
                'location_mode'=>$office?'office':'field','latitude'=>$office?$data['latitude']:null,
                'longitude'=>$office?$data['longitude']:null,'radius_m'=>$office?$data['radius_m']:null,
                'notifications_enabled'=>(bool)$data['notifications_enabled'] && $data['mode']!=='device_only',
                'created_by'=>$actor->id,'note'=>trim($data['note']),'created_at'=>CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
            ]);
        });
    }
    /** Ignore (retain) a raw log only when every possible overlapping shift is self-only.
     * If a device-enabled or ambiguous adjacent shift could own it, leave pending. */
    public static function holdDevice(AttendanceRawPunch $raw, string $timezone): bool
    {
        if (!$raw->employee_id || $raw->source==='self_attendance') return false;
        $instant=CarbonImmutable::parse($raw->getRawOriginal('punched_at'),'UTC');
        $e=$raw->employee;
        if (!$e || (int)$e->company_id!==(int)$raw->company_id) return false;
        $e->loadMissing('company');
        if (!$e->company) return false;
        $local=$instant->setTimezone(app(EmployeeSelfAttendance::class)->timezone($e));
        if (self::deviceAllowed($e,$local->toDateString())) return false;
        return DB::transaction(function() use($raw,$local,$instant,$e) {
            Company::query()->whereKey($e->company_id)->lockForUpdate()->firstOrFail();
            $employee=Employee::query()->where('company_id',$e->company_id)->lockForUpdate()->findOrFail($e->id);
            $row=AttendanceRawPunch::query()->lockForUpdate()->findOrFail($raw->id);
            if ($row->processing_status!=='pending' || $row->getRawOriginal('punched_at')!==$raw->getRawOriginal('punched_at') || (int)$row->employee_id!==(int)$employee->id || $row->attendanceRecords()->exists() || self::deviceAllowed($employee,$local->toDateString())) return false;
            foreach ([-1,0,1] as $delta) {
                $date=$local->addDays($delta)->toDateString();
                if (!self::deviceAllowed($employee,$date)) continue;
                $assignments=EmployeeShiftAssignment::query()->where('employee_id',$employee->id)->effectiveOn($date)->with('shift')->get();
                if ($assignments->count()>1) return false;
                $shift=$assignments->first()?->shift;
                if (!$shift) continue;
                $start=CarbonImmutable::parse($date.' '.$shift->start_time,$local->timezone);
                $end=CarbonImmutable::parse($date.' '.$shift->end_time,$local->timezone);
                if ($shift->crosses_midnight || $end->lte($start)) $end=$end->addDay();
                if ($instant->betweenIncluded($start->subMinutes($shift->check_in_window_before_minutes??180)->utc(),$end->addMinutes($shift->check_out_window_after_minutes??360)->utc())) return false;
            }
            $row->fill(['processing_status'=>'ignored','processing_error'=>self::IGNORED,'processed_at'=>now()])->save();
            return true;
        });
    }
    // Only explicit Phase 7 ignored evidence is exempt from self-only conflict checks.
    public static function excludePolicyIgnored($q, Employee $employee, string $date)
    {
        if (self::deviceAllowed($employee,$date)) return $q;
        return $q->where(fn($q)=>$q->where('processing_status','!=','ignored')->orWhereNull('processing_error')->orWhere('processing_error','!=',self::IGNORED));
    }
}
