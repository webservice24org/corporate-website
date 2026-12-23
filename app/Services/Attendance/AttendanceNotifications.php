<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\AttendanceHoliday;
use App\Models\BusinessNotificationDelivery;
use App\Models\BusinessNotificationTemplate;
use App\Models\Employee;
use App\Models\EmployeeLeaveRequest;
use App\Services\Notifications\BusinessMessageTemplates;
use App\Services\Notifications\BusinessNotificationRecorder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class AttendanceNotifications
{
    public const TABLE='employee_attendance_notification_events';
    public const EVENTS=['attendance.checkin_reminder','attendance.missing_checkout','attendance.reviewed'];

    public function __construct(private readonly EmployeeSelfAttendance $attendance,private readonly BusinessMessageTemplates $templates,private readonly BusinessNotificationRecorder $recorder) {}

    public function enabled(): bool
    {
        return (bool)DB::table('business_notification_settings')->where('id',1)->value('automation_enabled');
    }

    public function contact(Employee $employee,string $channel): ?string
    {
        // Linked user is the authoritative portal identity; never send to a former linked account.
        $employee->loadMissing('user.profile');
        if (!$employee->user) return null;
        if ($channel==='email') {
            $email=trim((string)$employee->user->email);
            return filter_var($email,FILTER_VALIDATE_EMAIL)!==false?mb_strtolower($email):null;
        }
        $phone=trim((string)$employee->user->profile?->phone);
        if ($phone==='') return $this->recorder->contact($employee,'employee','sms');
        $number=preg_replace('/[\s-]+/','',$phone);
        if (!preg_match('/\A(?:01[3-9][0-9]{8}|8801[3-9][0-9]{8}|\+8801[3-9][0-9]{8})\z/D',$number)) return null;
        $number=ltrim($number,'+');
        return str_starts_with($number,'01')?'88'.$number:$number;
    }

    /** Return a still-valid event status, not a speculative attendance classification. */
    public function eligible(Employee $e,string $date,string $event,CarbonImmutable $now): ?string
    {
        if (!$e->user_id || $e->employment_status!=='active' || $e->company?->status!=='active') return null;
        $policy=AttendanceProductionPolicy::forDay($e,$date);
        if (!$policy || !$policy->notifications_enabled || $policy->mode==='device_only') return null;
        $punch=DB::table(SelfAttendanceReview::PUNCHES)->where('company_id',$e->company_id)->where('employee_id',$e->id)->where('attendance_date',$date);
        $in=(clone $punch)->where('direction','check_in')->first();
        $out=(clone $punch)->where('direction','check_out')->first();
        if ($event==='attendance.reviewed') {
            if (!$out) return null;
            $r=DB::table(SelfAttendanceReview::TABLE)->where('checkout_punch_id',$out->id)->first();
            if (!$r || $r->reviewed_at < $now->subHours(48)->format('Y-m-d H:i:s') || $r->reviewed_at < $policy->created_at) return null;
            return match($r->decision) {'approved'=>'approved','rejected'=>'rejected','existing_retained'=>'existing attendance retained',default=>null};
        }
        if (!AttendanceProductionPolicy::selfAllowed($e,$date) || AttendanceProductionPolicy::payrollLocked((int)$e->company_id,$date)) return null;
        $zone=$this->attendance->timezone($e);
        $state=$this->attendance->day($e,$now->setTimezone($zone),$date);
        if (!$state || !$state['working_day'] || !$state['shift_id']) return null;
        if (EmployeeLeaveRequest::query()->where('company_id',$e->company_id)->where('employee_id',$e->id)->where('status','approved')->where('start_date','<=',$date)->where('end_date','>=',$date)->exists()) return null;
        if (AttendanceHoliday::query()->where('company_id',$e->company_id)->where('status','active')->whereDate('holiday_date',$date)->where(fn($q)=>$q->whereNull('branch_id')->orWhere('branch_id',$e->branch_id))->exists()) return null;
        $official=DB::table('attendance_records')->where('company_id',$e->company_id)->where('employee_id',$e->id)->where('attendance_date',$date)->first();
        if ($official && ($official->check_in_at || $official->check_out_at || $official->is_manual || $official->attendance_status==='leave')) return null;
        $raw=DB::table('attendance_raw_punches')->where('company_id',$e->company_id)->where('employee_id',$e->id)->where('source','!=','self_attendance')
            ->whereBetween('punched_at',[CarbonImmutable::parse($state['check_in_opens'])->utc()->format('Y-m-d H:i:s'),CarbonImmutable::parse($state['check_out_closes'])->utc()->format('Y-m-d H:i:s')]);
        if (AttendanceProductionPolicy::excludePolicyIgnored($raw,$e,$date)->exists()) return null;
        if ($event==='attendance.checkin_reminder') {
            $start=CarbonImmutable::parse($state['scheduled_start'],$zone);
            return !$in && !$out && $state['can_check_in'] && $now->betweenIncluded($start->subMinutes(15),$start->addMinutes(30))?'check-in due':null;
        }
        if ($event==='attendance.missing_checkout') {
            $end=CarbonImmutable::parse($state['check_out_closes']);
            return $in && !$out && $now->gt($end) && $now->lte($end->addHours(24))?'missing checkout — contact HR':null;
        }
        return null;
    }

    public function queue(Employee $e,string $date,string $event,CarbonImmutable $now): int
    {
        if (!$this->enabled() || !in_array($event,self::EVENTS,true)) return 0;
        $templates=BusinessNotificationTemplate::query()->where('event',$event)->where('audience','employee')->where('enabled',true)->whereIn('channel',['email','sms'])->get();
        if ($templates->isEmpty()) return 0;
        return DB::transaction(function() use($e,$date,$event,$now,$templates) {
            $status=$this->eligible($e,$date,$event,$now);
            $policy=AttendanceProductionPolicy::forDay($e,$date);
            if (!$status || !$policy) return 0;
            $identity=['company_id'=>$e->company_id,'employee_id'=>$e->id,'attendance_date'=>$date,'event'=>$event];
            DB::table(self::TABLE)->insertOrIgnore([...$identity,'policy_id'=>$policy->id,'created_at'=>$now->format('Y-m-d H:i:s')]);
            $eventRow=DB::table(self::TABLE)->where($identity)->first();
            if (!$eventRow || (int)$eventRow->policy_id!==(int)$policy->id) return 0;
            $values=['name'=>$e->user?->name??$e->full_name,'company_name'=>$e->company->name,'employee_number'=>$e->employee_number,'reference'=>$date,'status'=>$status,'business_name'=>''];
            $count=0;
            foreach ($templates as $template) {
                $channel=(string)$template->channel;
                $contact=$this->contact($e,$channel);
                $subject=$channel==='email'?preg_replace('/[\r\n]+/',' ',$this->templates->render((string)$template->subject,$values)):null;
                $body=$this->templates->render((string)$template->body,$values);
                $reason=$contact===null?'recipient_missing_or_invalid':((trim($body)==='' || mb_strlen($body)>($channel==='sms'?800:10000) || ($channel==='email' && (trim((string)$subject)==='' || mb_strlen((string)$subject)>255)))?'rendered_template_invalid':null);
                $delivery=BusinessNotificationDelivery::query()->firstOrCreate(['event_key'=>hash('sha256','attendance.v1|'.$eventRow->id.'|'.$channel)],[
                    'company_id'=>$e->company_id,'source_type'=>'attendance_event','source_id'=>$eventRow->id,'event'=>$event,'audience'=>'employee','channel'=>$channel,
                    'recipient'=>$reason?null:$contact,'subject'=>$reason?null:$subject,'body'=>$reason?null:$body,'template_id'=>$template->id,
                    'template_hash'=>hash('sha256',json_encode($template->only(['event','audience','channel','subject','body','enabled']),JSON_THROW_ON_ERROR)),
                    'status'=>$reason?'skipped':'pending','reason'=>$reason,
                ]);
                if ($delivery->wasRecentlyCreated) $count++;
            }
            return $count;
        });
    }

    public function scan(): int
    {
        if (!$this->enabled() || !BusinessNotificationTemplate::query()->whereIn('event',self::EVENTS)->where('enabled',true)->exists()) return 0;
        $now=CarbonImmutable::now('UTC'); $count=0;
        Employee::query()->where('employment_status','active')->whereNotNull('user_id')->whereHas('company',fn($q)=>$q->where('status','active'))
            ->whereExists(fn($q)=>$q->selectRaw('1')->from(AttendanceProductionPolicy::TABLE.' as ap')->whereColumn('ap.employee_id','employees.id')->whereColumn('ap.company_id','employees.company_id')->where('ap.notifications_enabled',true))
            ->with(['company','user.profile'])->chunkById(100,function($employees)use($now,&$count){
                foreach($employees as $employee) {
                    try {
                        $local=$now->setTimezone($this->attendance->timezone($employee));
                        foreach ([-2,-1,0,1] as $delta) {
                            $date=$local->addDays($delta)->toDateString();
                            foreach (['attendance.checkin_reminder','attendance.missing_checkout'] as $event) $count+=$this->queue($employee,$date,$event,$now);
                        }
                    }catch(\Throwable $error){ report($error); }
                }
            });
        // Reviews can occur long after the work date; scan recent actual decisions, not just recent shifts.
        DB::table(SelfAttendanceReview::TABLE.' as r')->join(SelfAttendanceReview::PUNCHES.' as p','p.id','=','r.checkout_punch_id')
            ->where('r.reviewed_at','>=',$now->subHours(48)->format('Y-m-d H:i:s'))->select('r.id','p.employee_id','p.company_id','p.attendance_date')
            ->chunkById(100,function($rows)use($now,&$count) {
                foreach($rows as $row) {
                    try {
                        $e=Employee::query()->where('company_id',$row->company_id)->with(['company','user.profile'])->find($row->employee_id);
                        if ($e) $count+=$this->queue($e,$row->attendance_date,'attendance.reviewed',$now);
                    }catch(\Throwable $error){ report($error); }
                }
            },'r.id','id');
        return $count;
    }

    public function preflight(BusinessNotificationDelivery $delivery): ?array
    {
        $event=DB::table(self::TABLE)->where('company_id',$delivery->company_id)->where('id',$delivery->source_id)->where('event',$delivery->event)->first();
        $e=$event?Employee::query()->where('company_id',$event->company_id)->with(['company','user.profile'])->find($event->employee_id):null;
        if (!$e || !$event || (int)(AttendanceProductionPolicy::forDay($e,$event->attendance_date)?->id??0)!==(int)$event->policy_id
            || !$this->eligible($e,$event->attendance_date,$event->event,CarbonImmutable::now('UTC'))) return ['status'=>'cancelled','reason'=>'attendance_event_no_longer_valid','provider_id'=>null];
        if ($this->contact($e,$delivery->channel)!==$delivery->recipient) return ['status'=>'cancelled','reason'=>'recipient_changed','provider_id'=>null];
        return null;
    }
}
