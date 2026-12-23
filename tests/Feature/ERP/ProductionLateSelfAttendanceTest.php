<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\AttendanceRecord;
use App\Models\AttendanceShift;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Services\Attendance\AttendanceProductionPolicy;
use App\Services\Attendance\EmployeeSelfAttendance;
use App\Services\Attendance\SelfAttendanceReview;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class ProductionLateSelfAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-12-22';
    private const ZONE = 'Asia/Dhaka';
    private const CHALLENGE = '/employee/attendance/capture-challenge';
    private const PUNCH = '/employee/attendance/punch';

    private function fixture(array $shiftOverrides = [], array $employeeOverrides = []): array
    {
        $user = User::factory()->create();
        $company = Company::create(['name'=>'Late Check-in Test', 'code'=>'LATE-'.$user->id, 'status'=>'active', 'timezone'=>self::ZONE]);
        $employee = Employee::create([
            'user_id'=>$user->id, 'company_id'=>$company->id, 'employee_number'=>'LATE-'.$user->id,
            'first_name'=>'Test', 'last_name'=>'Employee', 'employment_status'=>'active',
            'self_attendance_enabled'=>true, ...$employeeOverrides,
        ]);
        $shift = AttendanceShift::create([
            'company_id'=>$company->id, 'name'=>'Day shift', 'code'=>'DAY', 'status'=>'active',
            'start_time'=>'09:00', 'end_time'=>'18:10', 'crosses_midnight'=>false,
            'working_days'=>[1,2,3,4,5,6,7],
            'check_in_window_before_minutes'=>60, 'check_in_window_after_minutes'=>30,
            'check_out_window_before_minutes'=>30, 'check_out_window_after_minutes'=>60,
            'grace_minutes'=>0, 'early_leave_grace_minutes'=>0, 'minimum_work_minutes'=>480,
            'half_day_minutes'=>240, 'break_minutes'=>0, 'break_is_paid'=>true,
            ...$shiftOverrides,
        ]);
        $assignment = EmployeeShiftAssignment::create([
            'employee_id'=>$employee->id, 'shift_id'=>$shift->id, 'effective_from'=>'2026-12-01', 'status'=>'active',
        ]);
        return [$user, $employee, $shift, $assignment];
    }

    private function local(string $time, string $date = self::DATE): CarbonImmutable
    {
        return CarbonImmutable::parse($date.' '.$time, self::ZONE);
    }

    private function state(Employee $employee, string $time, string $date = self::DATE): array
    {
        return app(EmployeeSelfAttendance::class)->state($employee->fresh(), $this->local($time, $date)->utc());
    }

    private function intent(AttendanceShift $shift, string $direction = 'check_in', string $date = self::DATE): array
    {
        return ['direction'=>$direction, 'attendance_date'=>$date, 'shift_id'=>$shift->id];
    }

    private function insertPunch(Employee $employee, AttendanceShift $shift, string $direction, string $local, string $workDate = self::DATE, string $punchDate = self::DATE): void
    {
        DB::table(SelfAttendanceReview::PUNCHES)->insert([
            'company_id'=>$employee->company_id, 'employee_id'=>$employee->id, 'shift_id'=>$shift->id,
            'attendance_date'=>$workDate, 'direction'=>$direction, 'timezone'=>self::ZONE,
            'punched_at'=>$this->local($local,$punchDate)->utc()->format('Y-m-d H:i:s'),
            'status'=>$direction==='check_in'?'phase3_evidence_trial':'phase4_work_trial',
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_late_arrival_remains_available_until_shift_end_and_server_rechecks(): void
    {
        [$user,$employee,$shift]=$this->fixture();
        $early=$this->state($employee,'07:59:59');
        $this->assertFalse($early['can_check_in']);
        $this->assertStringContainsString('08:00',$early['check_in_reason']);
        foreach (['08:00:00','09:00:00','09:31:00','13:32:24','18:09:59'] as $time) {
            $state=$this->state($employee,$time);
            $this->assertTrue($state['can_check_in'],$time);
            $this->assertNull($state['check_in_reason']);
        }
        $this->assertStringContainsString('Complete your self check-in first',$this->state($employee,'13:32:24')['check_out_reason']);
        $this->assertStringContainsString('18:10',$this->state($employee,'18:10:00')['check_in_reason']);
        $this->assertFalse($this->state($employee,'18:10:00')['can_check_in']);

        CarbonImmutable::setTestNow($this->local('13:32:24')->utc());
        $this->actingAs($user)->postJson(self::CHALLENGE,$this->intent($shift))->assertOk()->assertJsonStructure(['capture_token']);
        CarbonImmutable::setTestNow($this->local('18:10:00')->utc());
        $this->postJson(self::CHALLENGE,$this->intent($shift))->assertUnprocessable()
            ->assertJsonValidationErrors('direction')
            ->assertJsonPath('errors.direction.0','Check-in closed when your shift ended on 22 Dec 2026, 18:10 (company time). Contact HR for attendance correction.');
        $this->assertDatabaseCount(SelfAttendanceReview::PUNCHES,0);
        $this->assertDatabaseCount('attendance_records',0);
    }

    public function test_checkout_window_and_duplicate_protection_are_unchanged(): void
    {
        [,$employee,$shift]=$this->fixture();
        $this->insertPunch($employee,$shift,'check_in','13:32:24');
        $state=$this->state($employee,'14:00:00');
        $this->assertFalse($state['can_check_in']);
        $this->assertStringContainsString('already been recorded',$state['check_in_reason']);
        $this->assertFalse($state['can_check_out']);
        $this->assertStringContainsString('17:40',$state['check_out_reason']);
        $this->assertTrue($this->state($employee,'17:40:00')['can_check_out']);
        $this->assertTrue($this->state($employee,'19:10:00')['can_check_out']);
        $late=$this->state($employee,'19:10:01');
        $this->assertFalse($late['can_check_out']);
        $this->assertStringContainsString('Checkout closed',$late['check_out_reason']);
        $this->insertPunch($employee,$shift,'check_out','18:10:00');
        $state=$this->state($employee,'18:15:00');
        $this->assertFalse($state['can_check_in']);
        $this->assertFalse($state['can_check_out']);
        $this->assertStringContainsString('already been recorded',$state['check_out_reason']);
    }

    public function test_device_only_disabled_nonworking_and_payroll_lock_reasons(): void
    {
        [$user,$employee,$shift]=$this->fixture();
        $employee->update(['self_attendance_enabled'=>false]);
        $this->assertStringContainsString('Self attendance is disabled',$this->state($employee,'13:32:24')['check_in_reason']);
        CarbonImmutable::setTestNow($this->local('13:32:24')->utc());
        $this->actingAs($user)->postJson(self::CHALLENGE,$this->intent($shift))->assertForbidden();
        $employee->update(['self_attendance_enabled'=>true]);
        DB::table(AttendanceProductionPolicy::TABLE)->insert([
            'company_id'=>$employee->company_id,'employee_id'=>$employee->id,'effective_from'=>self::DATE,
            'mode'=>'device_only','location_mode'=>'field','notifications_enabled'=>false,'note'=>'Test','created_at'=>now(),
        ]);
        $this->assertStringContainsString('device-only',$this->state($employee,'13:32:24')['check_in_reason']);
        DB::table(AttendanceProductionPolicy::TABLE)->where('employee_id',$employee->id)->update(['mode'=>'both']);
        $shift->update(['working_days'=>[1]]); // Tuesday is not a working day.
        $this->assertStringContainsString('not a scheduled working day',$this->state($employee,'13:32:24')['check_in_reason']);
        $shift->update(['working_days'=>[1,2,3,4,5,6,7]]);
        PayrollPeriod::create(['company_id'=>$employee->company_id,'name'=>'Dec','code'=>'DEC','start_date'=>'2026-12-01','end_date'=>'2026-12-31','status'=>'closed','is_locked'=>true]);
        $state=$this->state($employee,'13:32:24');
        $this->assertFalse($state['can_check_in']);
        $this->assertFalse($state['can_check_out']);
        $this->assertStringContainsString('Payroll is locked',$state['check_in_reason']);
        $this->postJson(self::CHALLENGE,$this->intent($shift))->assertUnprocessable()->assertJsonValidationErrors('direction');
    }

    public function test_missing_inactive_and_conflicting_assignments_have_specific_reasons(): void
    {
        [,$employee,$shift,$assignment]=$this->fixture();
        $assignment->update(['status'=>'inactive']);
        $this->assertStringContainsString('No active shift is assigned',$this->state($employee,'13:32:24')['check_in_reason']);
        $assignment->update(['status'=>'active']);
        $shift->update(['status'=>'inactive']);
        $this->assertStringContainsString('shift is inactive',$this->state($employee,'13:32:24')['check_in_reason']);
        $shift->update(['status'=>'active']);
        EmployeeShiftAssignment::create(['employee_id'=>$employee->id,'shift_id'=>$shift->id,'effective_from'=>'2026-12-20','status'=>'active']);
        $this->assertStringContainsString('Multiple active shift assignments',$this->state($employee,'13:32:24')['check_in_reason']);
    }

    public function test_overnight_late_arrival_uses_original_work_date_and_checkout_reason(): void
    {
        [,$employee,$shift]=$this->fixture(['name'=>'Night','start_time'=>'21:00','end_time'=>'06:10','crosses_midnight'=>true]);
        $state=$this->state($employee,'02:15:00','2026-12-23');
        $this->assertSame(self::DATE,$state['date']);
        $this->assertTrue($state['can_check_in']);
        $this->insertPunch($employee,$shift,'check_in','02:15:00',self::DATE,'2026-12-23');
        $state=$this->state($employee,'03:30:00','2026-12-23');
        $this->assertSame(self::DATE,$state['date']);
        $this->assertFalse($state['can_check_out']);
        $this->assertStringContainsString('23 Dec 2026, 05:40',$state['check_out_reason']);
        $this->assertTrue($this->state($employee,'05:40:00','2026-12-23')['can_check_out']);
    }

    public static function attendanceOutcomes(): array
    {
        return [
            'full day but late'=>['09:31:00','present',31],
            'half day and late'=>['13:32:00','half_day',272],
            'short day and late'=>['17:45:00','incomplete',525],
        ];
    }

    #[DataProvider('attendanceOutcomes')]
    public function test_actual_late_punches_use_existing_review_and_calculation(string $arrival, string $status, int $lateMinutes): void
    {
        if (!extension_loaded('gd')) $this->markTestSkipped('PHP GD is required for the existing selfie workflow.');
        Storage::fake('local');
        [$user,$employee,$shift]=$this->fixture();
        $this->actingAs($user)->withoutVite();
        CarbonImmutable::setTestNow($this->local($arrival)->utc());
        $intent=$this->intent($shift);
        $token=$this->postJson(self::CHALLENGE,$intent)->assertOk()->json('capture_token');
        $this->post(self::PUNCH,[...$intent,'capture_token'=>$token,'latitude'=>23.7,'longitude'=>90.4,'accuracy_m'=>20,
            'selfie'=>UploadedFile::fake()->image('camera.jpg',640,480)])->assertRedirect('/employee/attendance');
        $this->assertDatabaseHas(SelfAttendanceReview::PUNCHES,['employee_id'=>$employee->id,'direction'=>'check_in',
            'punched_at'=>$this->local($arrival)->utc()->format('Y-m-d H:i:s')]);
        CarbonImmutable::setTestNow($this->local('18:10:00')->utc());
        $intent=$this->intent($shift,'check_out');
        $token=$this->postJson(self::CHALLENGE,$intent)->assertOk()->json('capture_token');
        $this->post(self::PUNCH,[...$intent,'capture_token'=>$token,'latitude'=>23.7,'longitude'=>90.4,'accuracy_m'=>20,
            'selfie'=>UploadedFile::fake()->image('camera.jpg',640,480),
            'work_items'=>[['description'=>'Completed test work','status'=>'completed']]])->assertRedirect('/employee/attendance?work_month=2026-12');
        $this->assertDatabaseCount('attendance_records',0);
        $out=DB::table(SelfAttendanceReview::PUNCHES)->where('employee_id',$employee->id)->where('direction','check_out')->first();
        $super=User::factory()->create();
        $super->assignRole(Role::findOrCreate('super-admin','web'));
        $preview=app(SelfAttendanceReview::class)->preview($super,(int)$out->id);
        $this->assertSame([],$preview['reasons']);
        $this->actingAs($super)->post('/erp/attendance/self-evidence/'.$out->id.'/review',[
            'decision'=>'approved','note'=>'Verified late attendance and both punches.','token'=>$preview['token'],
        ])->assertRedirect();
        $record=AttendanceRecord::query()->where('employee_id',$employee->id)->firstOrFail();
        $this->assertSame($status,$record->attendance_status);
        $this->assertSame($lateMinutes,(int)$record->late_minutes);
        $this->actingAs($user)->get('/employee/attendance')->assertOk()->assertInertia(fn(Assert $page)=>
            $page->component('Employee/Attendance')->where('official.0.status',$status)->where('official.0.late_minutes',$lateMinutes));
    }
}
