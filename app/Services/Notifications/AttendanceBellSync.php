<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\AttendancePunchNotification;
use App\Services\Attendance\SelfAttendanceReview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AttendanceBellSync
{
    public const EVENTS='attendance_bell_events';
    public const SETTINGS='attendance_bell_settings';

    /** Device can be an explicitly classified IN/OUT, or an unknown/vendor-specific value. */
    public static function direction(?string $raw): ?string
    {
        $state=strtolower(trim((string)$raw));
        $state=preg_replace('/[\s_-]+/','',$state);
        return match($state) {
            'in','checkin','clockin'=>'check_in',
            'out','checkout','clockout'=>'check_out',
            default=>null,
        };
    }

    public static function afterSaved(string $source,int $id): void
    {
        // A notification failure must never fail or undo a successful attendance punch.
        try {
            $send=static function()use($source,$id) {
                try { app(self::class)->publish($source,$id); }
                catch(\Throwable $e) { report($e); }
            };
            if (DB::transactionLevel()>0) DB::afterCommit($send); else $send();
        } catch(\Throwable $e) { report($e); }
    }

    private function sourceQuery(string $source)
    {
        if ($source==='self') return DB::table(SelfAttendanceReview::PUNCHES);
        if ($source==='device') return DB::table('attendance_raw_punches')->whereNotNull('employee_id')
            ->where('source','!=','self_attendance')->where(fn($q)=>$q->whereNotNull('device_id')->orWhere('source','device'));
        throw new \InvalidArgumentException('Unknown attendance alert source.');
    }

    public function publish(string $source,int $id): bool
    {
        if (!Schema::hasTable(self::SETTINGS)) return false;
        $settings=DB::table(self::SETTINGS)->where('id',1)->first();
        if (!$settings || $id<=($source==='self'?(int)$settings->minimum_self_id:(int)$settings->minimum_raw_id)) return false;
        return DB::transaction(function()use($source,$id){
            $row=$this->sourceQuery($source)->where('id',$id)->lockForUpdate()->first();
            if (!$row || !$row->employee_id) return false;
            $employee=Employee::query()->where('company_id',$row->company_id)->find($row->employee_id);
            $company=Company::query()->where('status','active')->find($row->company_id);
            // A stale/cross-company mapping is never disclosed to another company.
            if (!$employee || !$company) return false;
            // Lock source first, claim unique event, write all recipients in one transaction.
            $claimed=DB::table(self::EVENTS)->insertOrIgnore([
                'source'=>$source,'source_id'=>$id,'company_id'=>$company->id,'employee_id'=>$employee->id,
                'recipient_count'=>0,'created_at'=>now('UTC')->format('Y-m-d H:i:s'),
            ]);
            if (!$claimed) return false;
            $timezone=$source==='self'?$row->timezone:(DB::table('attendance_settings')->where('company_id',$company->id)->where('is_active',true)->value('timezone')?:($company->timezone?:'Asia/Dhaka'));
            try { $local=CarbonImmutable::parse($row->punched_at,'UTC')->setTimezone($timezone); }
            catch(\Throwable) { $timezone='UTC';$local=CarbonImmutable::parse($row->punched_at,'UTC'); }
            $data=[
                'type'=>'attendance.punch','company_id'=>(int)$company->id,'company_name'=>$company->name,
                'employee_id'=>(int)$employee->id,'employee_name'=>$employee->full_name,'employee_number'=>$employee->employee_number,
                'attendance_source'=>$source,'source_id'=>$id,
                'direction'=>$source==='self'?self::direction($row->direction):self::direction(isset($row->punch_state)?(string)$row->punch_state:null),
                'punched_at'=>CarbonImmutable::parse($row->punched_at,'UTC')->toIso8601String(),
                'punch_local'=>$local->format('Y-m-d h:i A').' ('.$timezone.')',
                'work_date'=>$source==='self'?$row->attendance_date:$local->toDateString(),
            ];
            $count=0;
            // Existing super-admin role plus active linked HR users with attendance view permission.
            User::query()->where(fn($q)=>$q->whereHas('roles',fn($r)=>$r->where('name','super-admin')->where('guard_name','web'))
                ->orWhereHas('employee',fn($e)=>$e->where('company_id',$company->id)->where('employment_status','active')))
                ->with(['roles','permissions'])->chunkById(100,function($users)use($company,$data,&$count){
                    foreach($users as $user) {
                        if (!$user->hasRole('super-admin') && (!$user->can('erp.attendance-records.view') || !$user->employee()->where('company_id',$company->id)->where('employment_status','active')->exists())) continue;
                        $user->notify(new AttendancePunchNotification($data));
                        $count++;
                    }
                });
            DB::table(self::EVENTS)->where('source',$source)->where('source_id',$id)->update(['recipient_count'=>$count]);
            return true;
        },3);
    }

    public function scan(int $limit=250): array
    {
        $settings=DB::table(self::SETTINGS)->where('id',1)->first();
        if (!$settings) throw new \RuntimeException('Attendance notification checkpoint is missing.');
        $summary=['self'=>0,'device'=>0,'failed'=>0];
        foreach(['self','device'] as $source) {
            $table=$source==='self'?SelfAttendanceReview::PUNCHES:'attendance_raw_punches';
            $minimum=$source==='self'?$settings->minimum_self_id:$settings->minimum_raw_id;
            $ids=$this->sourceQuery($source)->where($table.'.id','>',$minimum)
                ->whereExists(fn($q)=>$q->selectRaw('1')->from('employees as e')->whereColumn('e.id',$table.'.employee_id')->whereColumn('e.company_id',$table.'.company_id'))
                ->whereExists(fn($q)=>$q->selectRaw('1')->from('companies as c')->whereColumn('c.id',$table.'.company_id')->where('c.status','active'))
                ->whereNotExists(fn($q)=>$q->selectRaw('1')->from(self::EVENTS.' as n')->where('n.source',$source)->whereColumn('n.source_id',$table.'.id'))
                ->orderBy($table.'.id')->limit(max(1,min($limit,1000)))->pluck($table.'.id');
            foreach($ids as $id) {
                try { if ($this->publish($source,(int)$id)) $summary[$source]++; }
                catch(\Throwable $e) { report($e); $summary['failed']++; }
            }
        }
        return $summary;
    }

    /** One alert per source row. For unlabelled device punches, read the current
     * official device record when available instead of inventing a direction.
     * No second alert when a self punch is approved into attendance_raw_punches. */
    public static function present(array $data): array
    {
        $source=$data['attendance_source']??'device';
        $direction=$data['direction']??null;
        $calculated=false;
        $date=$data['work_date']??null;
        $suffix='';
        if ($source==='device') {
            $raw=DB::table('attendance_raw_punches')->where('id',$data['source_id']??0)->where('company_id',$data['company_id']??0)->where('employee_id',$data['employee_id']??0)->where('source','!=','self_attendance')->first(['id','punched_at','punch_state']);
            if ($raw) {
                $direction=$direction??self::direction(isset($raw->punch_state)?(string)$raw->punch_state:null);
                $record=DB::table('attendance_record_punches as l')->join('attendance_records as a','a.id','=','l.attendance_record_id')
                    ->where('l.raw_punch_id',$raw->id)->where('a.company_id',$data['company_id'])->where('a.employee_id',$data['employee_id'])
                    ->where('a.source','automatic')->where('a.is_manual',false)->first(['a.attendance_date','a.check_in_at','a.check_out_at']);
                if ($record) {
                    $date=$record->attendance_date;
                    if (!$direction) {
                        if ($record->check_in_at && $raw->punched_at===$record->check_in_at) $direction='check_in';
                        elseif ($record->check_out_at && $raw->punched_at===$record->check_out_at) $direction='check_out';
                        if ($direction) $calculated=true;
                    }
                }
            }
        }
        $label=match($direction) {'check_in'=>'Check-in','check_out'=>'Check-out',default=>'Punch recorded'};
        $title=($source==='self'?'Self attendance · ':'Device attendance · ').($calculated?'Calculated '.strtolower($label):$label);
        if ($source==='self') $suffix=' · Submitted for review';
        elseif ($calculated) $suffix=' · Calculated from current record; may change';
        elseif (!$direction) $suffix=' · Direction not reported';
        else $suffix=' · Device-reported';
        $message=($data['employee_name']??'Employee').' ('.($data['employee_number']??'').') · '.($data['company_name']??'').' · '.($data['punch_local']??'').$suffix;
        $url='/erp/attendance/operations?'.http_build_query(['company_id'=>(int)($data['company_id']??0),'date'=>$date,'search'=>$data['employee_number']??'']);
        return ['type'=>'attendance.punch','title'=>$title,'message'=>$message,'url'=>$url,
            'company_id'=>$data['company_id']??null,'attendance_source'=>$source,'direction'=>$direction,'punched_at'=>$data['punched_at']??null];
    }
}
