<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\HRM;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Employee;
use App\Services\Attendance\AttendanceProductionPolicy as Policy;
use App\Services\Attendance\EmployeeSelfAttendance;
use App\Services\Attendance\SelfAttendanceReview;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class AttendanceOperationsController extends Controller
{
    public function index(Request $request)
    {
        $actor=$request->user();
        $super=$actor->hasRole('super-admin');
        abort_unless($super || $actor->can('erp.attendance-records.view'),403);
        $data=$request->validate(['company_id'=>'nullable|integer|min:1','employee_id'=>'nullable|integer|min:1','date'=>'nullable|date_format:Y-m-d','search'=>'nullable|string|max:100']);
        $companies=Company::query()->where('status','active')->when(!$super,fn($q)=>$q->whereIn('id',$actor->employee()->where('employment_status','active')->select('company_id')))->orderBy('name')->get(['id','name','timezone']);
        $company=isset($data['company_id'])?$companies->firstWhere('id',(int)$data['company_id']):$companies->first();
        if (isset($data['company_id'])) abort_unless($company,403);
        $tz=$company ? (DB::table('attendance_settings')->where('company_id',$company->id)->where('is_active',true)->value('timezone') ?: ($company->timezone ?: 'Asia/Dhaka')) : 'Asia/Dhaka';
        $today=CarbonImmutable::now($tz)->toDateString();
        $date=$data['date']??$today;
        $summary=[]; $employees=null; $selected=null; $policies=[]; $readiness=[];
        if ($company) {
            $id=$company->id;
            $active=Employee::query()->where('company_id',$id)->where('employment_status','active');
            $records=DB::table('attendance_records')->where('company_id',$id)->where('attendance_date',$date);
            $status=(clone $records)->selectRaw('attendance_status, COUNT(*) as total')->groupBy('attendance_status')->pluck('total','attendance_status');
            $punches=DB::table(SelfAttendanceReview::PUNCHES.' as p')->where('p.company_id',$id)->where('p.attendance_date',$date);
            $pending=(clone $punches)->where('p.direction','check_out')->whereNotExists(fn($q)=>$q->selectRaw('1')->from(SelfAttendanceReview::TABLE.' as r')->whereColumn('r.checkout_punch_id','p.id'))->count();
            $open=(clone $punches)->where('p.direction','check_in')->whereNotExists(fn($q)=>$q->selectRaw('1')->from(SelfAttendanceReview::PUNCHES.' as o')->whereColumn('o.employee_id','p.employee_id')->whereColumn('o.company_id','p.company_id')->whereColumn('o.attendance_date','p.attendance_date')->where('o.direction','check_out'))->count();
            $summary=['active'=>$active->count(),'official'=>(clone $records)->count(),'present'=>(int)($status['present']??0),'half_day'=>(int)($status['half_day']??0),'incomplete'=>(int)($status['incomplete']??0),'absent'=>(int)($status['absent']??0),'leave'=>(int)($status['leave']??0),'off_day'=>(int)($status['off_day']??0),'off_day_work'=>(int)($status['off_day_work']??0),'late'=>(clone $records)->where('late_minutes','>',0)->count(),'pending'=>$pending,'open'=>$open];
            // Read-only integrity checks, never recalculate or post payroll.
            $monthStart=CarbonImmutable::parse($date,$tz)->startOfMonth()->toDateString();
            $monthEnd=CarbonImmutable::parse($date,$tz)->endOfMonth()->toDateString();
            $recordMonth=DB::table('attendance_records')->where('company_id',$id)->whereBetween('attendance_date',[$monthStart,$monthEnd]);
            $duplicates=(clone $recordMonth)->select('employee_id','attendance_date')->groupBy('employee_id','attendance_date')->havingRaw('COUNT(*) > 1');
            $badLinks=(clone $recordMonth)->where('source','self_attendance')->where(function($q){
                $q->where('punch_count','!=',2)->orWhereNull('check_in_at')->orWhereNull('check_out_at')
                    ->orWhereRaw('(SELECT COUNT(*) FROM attendance_record_punches l JOIN attendance_raw_punches raw ON raw.id=l.raw_punch_id WHERE l.attendance_record_id=attendance_records.id AND raw.source=? AND raw.employee_id=attendance_records.employee_id AND raw.company_id=attendance_records.company_id) <> 2',['self_attendance'])
                    ->orWhereNotExists(fn($q)=>$q->selectRaw('1')->from(SelfAttendanceReview::TABLE.' as r')->whereColumn('r.attendance_record_id','attendance_records.id')->where('r.decision','approved'));
            })->count();
            $pendingMonth=DB::table(SelfAttendanceReview::PUNCHES.' as p')->where('p.company_id',$id)->whereBetween('p.attendance_date',[$monthStart,$monthEnd])->where('p.direction','check_out')->whereNotExists(fn($q)=>$q->selectRaw('1')->from(SelfAttendanceReview::TABLE.' as r')->whereColumn('r.checkout_punch_id','p.id'))->count();
            $lateDevice=DB::table(SelfAttendanceReview::TABLE.' as r')->join(SelfAttendanceReview::PUNCHES.' as p','p.id','=','r.checkout_punch_id')->where('p.company_id',$id)->whereBetween('p.attendance_date',[$monthStart,$monthEnd])->where('r.decision','approved')->whereExists(fn($q)=>$q->selectRaw('1')->from('attendance_raw_punches as raw')->whereColumn('raw.company_id','p.company_id')->whereColumn('raw.employee_id','p.employee_id')->where('raw.source','!=','self_attendance')->whereColumn('raw.punched_at','>=','r.window_start_utc')->whereColumn('raw.punched_at','<=','r.window_end_utc'))->count();
            $openMonth=DB::table(SelfAttendanceReview::PUNCHES.' as p')->where('p.company_id',$id)->whereBetween('p.attendance_date',[$monthStart,$monthEnd])->where('p.direction','check_in')->whereNotExists(fn($q)=>$q->selectRaw('1')->from(SelfAttendanceReview::PUNCHES.' as o')->whereColumn('o.employee_id','p.employee_id')->whereColumn('o.company_id','p.company_id')->whereColumn('o.attendance_date','p.attendance_date')->where('o.direction','check_out'))->count();
            $readiness=['month'=>substr($date,0,7),'duplicate_days'=>DB::query()->fromSub($duplicates,'d')->count(),'invalid_self_links'=>$badLinks,'pending_reviews'=>$pendingMonth,'open_checkins'=>$openMonth,'late_device_reviews'=>$lateDevice,'locked_period'=>Policy::payrollLocked((int)$id,$date)];
            $employees=(clone $active)->when(!empty($data['search']),function($q)use($data){$search='%'.$data['search'].'%';$q->where(fn($q)=>$q->where('employee_number','like',$search)->orWhere('first_name','like',$search)->orWhere('last_name','like',$search));})
                ->orderBy('employee_number')->paginate(25,['id','company_id','employee_number','first_name','middle_name','last_name','user_id','self_attendance_enabled'])->withQueryString()
                ->through(fn($e)=>['id'=>$e->id,'number'=>$e->employee_number,'name'=>$e->full_name,'linked'=>(bool)$e->user_id,'enabled'=>(bool)$e->self_attendance_enabled,'mode'=>Policy::forDay($e,$date)?->mode??($e->self_attendance_enabled?'both':'device_only'),'location'=>Policy::forDay($e,$date)?->location_mode??'field']);
            if (isset($data['employee_id'])) {
                abort_unless($super,403);
                $e=(clone $active)->findOrFail($data['employee_id']);
                $selected=['id'=>$e->id,'name'=>$e->full_name,'number'=>$e->employee_number,'enabled'=>(bool)$e->self_attendance_enabled,'linked'=>(bool)$e->user_id];
                $policies=DB::table(Policy::TABLE)->where('company_id',$id)->where('employee_id',$e->id)->orderByDesc('effective_from')->limit(30)->get();
            }
        }
        $response=Inertia::render('ERP/HRM/Attendance/Operations/Index',['companies'=>$companies->map(fn($c)=>$c->only(['id','name'])),'filters'=>['company_id'=>$company?->id,'date'=>$date,'search'=>$data['search']??''],'today'=>$today,'timezone'=>$tz,'summary'=>$summary,'readiness'=>$readiness,'employees'=>$employees,'selected'=>$selected,'policies'=>$policies,'can_manage'=>$super])->toResponse($request);
        $response->headers->set('Cache-Control','private, no-store');
        return $response;
    }

    public function store(Request $request, Employee $employee, Policy $policy)
    {
        abort_unless($request->user()->hasRole('super-admin'),403);
        $data=$request->validate([
            'effective_from'=>'required|date_format:Y-m-d','mode'=>'required|in:device_only,self_only,both',
            'location_mode'=>'required|in:field,office','latitude'=>'nullable|required_if:location_mode,office|numeric|between:-90,90',
            'longitude'=>'nullable|required_if:location_mode,office|numeric|between:-180,180','radius_m'=>'nullable|required_if:location_mode,office|integer|between:25,5000',
            'notifications_enabled'=>'required|boolean','note'=>'required|string|max:1000|regex:/\S/u',
        ]);
        $policy->save($request->user(),$employee,$data);
        return to_route('erp.attendance.operations.index',['company_id'=>$employee->company_id,'employee_id'=>$employee->id])->with('success','Policy scheduled. Existing attendance and old policy history are unchanged.');
    }
}
