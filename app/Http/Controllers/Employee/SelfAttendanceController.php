<?php

declare(strict_types=1);

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Services\Attendance\EmployeeSelfAttendance;
use App\Services\Attendance\AttendanceProductionPolicy;
use App\Models\EmployeeLeaveBalance;
use App\Services\Attendance\SelfAttendanceEvidence;
use App\Services\Attendance\SelfAttendanceWorkList;
use App\Services\Attendance\SelfAttendanceReview;
use App\Services\Attendance\SelfAttendancePhotoCleanup;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class SelfAttendanceController extends Controller
{
    public function index(Request $request, EmployeeSelfAttendance $service): Response
    {
        $employee = $service->employee($request->user());
        $timezone = $service->timezone($employee);
        $now = CarbonImmutable::now('UTC');
        $official = AttendanceRecord::query()->where('employee_id', $employee->id)
            ->where('company_id', $employee->company_id)->latest('attendance_date')->limit(30)->get()
            ->map(fn ($row) => [
                'date' => $row->attendance_date->toDateString(),
                'in' => $service->localTime($row->getRawOriginal('check_in_at'), $timezone),
                'out' => $service->localTime($row->getRawOriginal('check_out_at'), $timezone),
                'minutes' => $row->worked_minutes,
                'late_minutes' => (int) $row->late_minutes,
                'status' => $row->attendance_status,
                'source' => $row->source,
            ]);
        $trials = DB::table('employee_self_attendance_punches')->where('employee_id', $employee->id)
            ->where('company_id', $employee->company_id)->latest('punched_at')->limit(60)->get();
        $reviews = SelfAttendanceReview::forPunches($trials->pluck('id')->all());
        $photoStates = SelfAttendancePhotoCleanup::statusMap($trials->pluck('id')->all());
        $trials = $trials->map(fn ($row) => [
                'id' => $row->id,
                'date' => $row->attendance_date,
                'direction' => $row->direction,
                'time' => $service->localTime($row->punched_at, $row->timezone),
                'timezone' => $row->timezone,
                'status' => $row->status,
                'review_decision' => $reviews[$row->id] ?? null,
                'latitude' => $row->latitude,
                'longitude' => $row->longitude,
                'accuracy_m' => $row->accuracy_m,
                'selfie_bytes' => $row->selfie_bytes,
                'selfie_status' => SelfAttendancePhotoCleanup::label($photoStates[$row->id] ?? null, $row->selfie_path),
                'selfie_url' => $row->selfie_path && ($photoStates[$row->id]->status ?? null) !== 'missing' ? route('employee.attendance.selfie', ['punch' => $row->id], false) : null,
            ]);
        $filters = $request->validate([
            'work_month' => ['nullable', 'date_format:Y-m'],
            'work_page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $workMonth = $filters['work_month'] ?? $now->setTimezone($timezone)->format('Y-m');
        $start = CarbonImmutable::createFromFormat('!Y-m', $workMonth, $timezone)->startOfMonth();
        $workHistory = DB::table('employee_self_attendance_punches')
            ->where('employee_id', $employee->id)->where('company_id', $employee->company_id)
            ->where('direction', 'check_out')
            ->whereBetween('attendance_date', [$start->toDateString(), $start->endOfMonth()->toDateString()])
            ->orderByDesc('attendance_date')->orderByDesc('id')
            ->paginate(15, ['id', 'attendance_date', 'punched_at', 'timezone', 'status'], 'work_page')
            ->withQueryString();
        $items = SelfAttendanceWorkList::forPunches($workHistory->getCollection()->pluck('id')->all());
        $workReviews = SelfAttendanceReview::forPunches($workHistory->getCollection()->pluck('id')->all());
        $workHistory->through(fn ($row) => [
            'id' => $row->id,
            'date' => $row->attendance_date,
            'time' => $service->localTime($row->punched_at, $row->timezone),
            'timezone' => $row->timezone,
            'status' => $row->status,
            'review_decision' => $workReviews[$row->id] ?? null,
            'work_items' => SelfAttendanceWorkList::display($items, (int) $row->id),
        ]);
        $shift = $service->state($employee,$now);
        $policy = AttendanceProductionPolicy::forDay($employee,$shift['date']);
        $currentMonth=$now->setTimezone($timezone)->startOfMonth();
        $monthRows=DB::table('attendance_records')->where('employee_id',$employee->id)->where('company_id',$employee->company_id)
            ->whereBetween('attendance_date',[$currentMonth->toDateString(),$currentMonth->endOfMonth()->toDateString()]);
        $counts=(clone $monthRows)->selectRaw('attendance_status, COUNT(*) as total')->groupBy('attendance_status')->pluck('total','attendance_status');
        $leave=EmployeeLeaveBalance::query()->where('employee_id',$employee->id)->where('year',$currentMonth->year)
            ->whereHas('leaveType',fn($q)=>$q->where('company_id',$employee->company_id))->with('leaveType:id,name')->get()
            ->map(fn($b)=>['id'=>$b->id,'name'=>$b->leaveType?->name,'available'=>$b->available_days,'pending'=>(float)$b->pending_days]);
        $response = Inertia::render('Employee/Attendance', [
            'overview'=>[
                'month'=>$currentMonth->format('Y-m'),'present'=>(int)($counts['present']??0),'absent'=>(int)($counts['absent']??0),
                'half_day'=>(int)($counts['half_day']??0),'incomplete'=>(int)($counts['incomplete']??0),'leave'=>(int)($counts['leave']??0),
                'late'=>(clone $monthRows)->where('late_minutes','>',0)->count(),'worked_minutes'=>(int)(clone $monthRows)->sum('worked_minutes'),
                'leave_balances'=>$leave,'payroll_notice'=>'Published payslips are not available in the installed payroll module.',
            ],
            'policy'=>['mode'=>$policy?->mode??($employee->self_attendance_enabled?'both':'device_only'),'location'=>$policy?->location_mode??'field','radius_m'=>$policy?->radius_m,'effective_from'=>$policy?->effective_from,
                'self_enabled'=>AttendanceProductionPolicy::selfAllowed($employee,$shift['date'])],

            'employee' => [
                'name' => $employee->user->name,
                'number' => $employee->employee_number,
                'photo' => $employee->display_photo,
                'company' => $employee->company->name,
                'designation' => $employee->designation?->name,
                'department' => $employee->department?->name,
                'enabled' => AttendanceProductionPolicy::selfAllowed($employee,$shift['date']),
            ],
            'timezone' => $timezone,
            'server_time' => $now->toIso8601String(),
            'shift' => $shift,
            'official' => $official,
            'trials' => $trials,
            'work_month' => $workMonth,
            'work_history' => $workHistory,
            'capture_settings' => [
                'max_accuracy_m' => (int) config('employee-self-attendance.max_accuracy_m', 1000),
                'max_selfie_bytes' => (int) config('employee-self-attendance.max_selfie_bytes', 102400),
                'max_work_items' => SelfAttendanceWorkList::MAX_ITEMS,
                'max_work_description' => SelfAttendanceWorkList::MAX_DESCRIPTION,
            ],
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        return $response;
    }

    private function punchRules(): array
    {
        return [
            'direction' => ['required', 'in:check_in,check_out'],
            'attendance_date' => ['required', 'date_format:Y-m-d'],
            'shift_id' => ['required', 'integer', 'min:1'],
        ];
    }

    public function challenge(Request $request, EmployeeSelfAttendance $service, SelfAttendanceEvidence $evidence)
    {
        $input = $request->validate($this->punchRules());
        $employee = $service->employee($request->user());
        $service->availableState($employee, $input, CarbonImmutable::now('UTC'));
        $challenge = $evidence->issue($request->user(), $employee, $input);
        $request->session()->put(SelfAttendanceEvidence::SESSION_KEY, $challenge);
        return response()->json([
            'capture_token' => $challenge['token'],
            'expires_in' => (int) config('employee-self-attendance.challenge_seconds', 180),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, EmployeeSelfAttendance $service, SelfAttendanceEvidence $evidence)
    {
        // Resolve linked employee before accepting an uploaded image.
        $employee = $service->employee($request->user());
        abort_unless($employee->self_attendance_enabled, 403, 'Self attendance is disabled for your employee account. Contact HR.');
        $input = $request->validate([
            ...$this->punchRules(),
            ...SelfAttendanceWorkList::rules(),
            'capture_token' => ['required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['required', 'numeric', 'gt:0', 'max:'.config('employee-self-attendance.max_accuracy_m', 1000)],
            'selfie' => ['required', 'file', 'image', 'mimetypes:image/jpeg', 'max:512', 'dimensions:min_width=160,min_height=160,max_width=1280,max_height=1280'],
        ], SelfAttendanceWorkList::messages());
        // A completed or failed upload attempt requires a fresh capture.
        $challenge = $request->session()->pull(SelfAttendanceEvidence::SESSION_KEY);
        $service->punch($request->user(), $input, is_array($challenge) ? $challenge : null, $evidence);
        $message = $input['direction'] === 'check_out'
            ? 'Checkout, daily work list, selfie and location submitted for Super Admin review.'
            : 'Check-in saved. Complete checkout and submit your work list for review.';
        $redirect = $input['direction'] === 'check_out'
            ? ['work_month' => substr($input['attendance_date'], 0, 7)]
            : [];
        return to_route('employee.attendance.index', $redirect)->with('success', $message);
    }

    public function selfie(Request $request, int $punch, EmployeeSelfAttendance $service, SelfAttendanceEvidence $evidence)
    {
        $employee = $service->employee($request->user());
        $row = DB::table('employee_self_attendance_punches')->where('id', $punch)
            ->where('employee_id', $employee->id)->where('company_id', $employee->company_id)->first(['selfie_path']);
        abort_unless($row, 404);
        return $evidence->imageResponse($row->selfie_path);
    }
}
