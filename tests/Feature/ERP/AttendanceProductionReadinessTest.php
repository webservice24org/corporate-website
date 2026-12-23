<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\AttendanceRawPunch;
use App\Models\AttendanceShift;
use App\Models\BusinessNotificationDelivery;
use App\Models\BusinessNotificationTemplate;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Services\Attendance\AttendanceNotifications;
use App\Services\Attendance\AttendanceProcessor;
use App\Services\Attendance\AttendanceProductionPolicy as Policy;
use App\Services\Attendance\EmployeeSelfAttendance;
use App\Services\Attendance\SelfAttendanceReview;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AttendanceProductionReadinessTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $code): array
    {
        $user=User::factory()->create();
        $company=Company::create(['name'=>'Company '.$code,'code'=>$code,'status'=>'active','timezone'=>'Asia/Dhaka']);
        $employee=Employee::create(['user_id'=>$user->id,'company_id'=>$company->id,'employee_number'=>$code.'-01','first_name'=>'Test','last_name'=>'Employee','employment_status'=>'active','self_attendance_enabled'=>true]);
        $shift=AttendanceShift::create(['company_id'=>$company->id,'name'=>'Day','code'=>'DAY','start_time'=>'09:00','end_time'=>'17:00','status'=>'active','check_in_window_before_minutes'=>60,'check_in_window_after_minutes'=>60,'check_out_window_before_minutes'=>30,'check_out_window_after_minutes'=>60]);
        EmployeeShiftAssignment::create(['employee_id'=>$employee->id,'shift_id'=>$shift->id,'effective_from'=>'2026-12-01','status'=>'active']);
        return [$user,$company,$employee,$shift];
    }
    private function admin(): User
    {
        $user=User::factory()->create();
        $user->assignRole(Role::findOrCreate('super-admin','web'));
        return $user;
    }
    private function input(string $mode='both',string $location='office',string $date='2026-12-22'): array
    {
        return ['mode'=>$mode,'location_mode'=>$location,'effective_from'=>$date,'latitude'=>23.7,'longitude'=>90.4,'radius_m'=>200,'notifications_enabled'=>true,'note'=>'Authorized test policy'];
    }
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }
    public function test_role_scope_and_effective_date_and_geofence(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 03:00:00','UTC'));
        [$user,$company,$e]=$this->fixture('P7A');
        [, $otherCompany]=$this->fixture('P7B');
        $admin=$this->admin();
        $base='/erp/attendance/operations';
        $this->actingAs($user)->get($base)->assertForbidden();
        $this->postJson($base.'/employees/'.$e->id.'/policy',$this->input())->assertForbidden();
        $user->givePermissionTo(Permission::findOrCreate('erp.attendance-records.view','web'));
        $this->withoutVite()->get($base.'?company_id='.$company->id)->assertOk();
        $this->get($base.'?company_id='.$otherCompany->id)->assertForbidden();
        $this->postJson($base.'/employees/'.$e->id.'/policy',$this->input())->assertForbidden();
        $this->actingAs($admin)->postJson($base.'/employees/'.$e->id.'/policy',$this->input('both','office','2026-12-21'))->assertUnprocessable();
        $this->post($base.'/employees/'.$e->id.'/policy',$this->input('self_only'))->assertRedirect();
        $this->assertTrue(Policy::deviceAllowed($e,'2026-12-21'));
        $this->assertFalse(Policy::deviceAllowed($e,'2026-12-22'));
        Policy::assertLocation($e,'2026-12-22',['latitude'=>23.7,'longitude'=>90.4,'accuracy_m'=>20]);
        $this->assertEqualsWithDelta(111.195,Policy::distance(0,0,0,0.001),0.1);
        try { Policy::assertLocation($e,'2026-12-22',['latitude'=>23.7,'longitude'=>90.4,'accuracy_m'=>250]); $this->fail('Inaccurate office GPS accepted'); } catch(ValidationException $error) { $this->assertArrayHasKey('latitude',$error->errors()); }
        $this->postJson($base.'/employees/'.$e->id.'/policy',$this->input('device_only'))->assertUnprocessable();
        $this->post($base.'/employees/'.$e->id.'/policy',$this->input('device_only','field','2026-12-23'))->assertRedirect();
        $this->assertFalse(Policy::selfAllowed($e,'2026-12-23'));
        $this->assertDatabaseCount(Policy::TABLE,2);
        $this->assertDatabaseCount('attendance_records',0);
        $this->actingAs($user)->withoutVite()->get('/employee/attendance')->assertOk();
    }
    public function test_raw_device_policy_and_locked_payroll_preserve_existing_data(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 03:00:00','UTC'));
        [,$company,$e]=$this->fixture('P7C');
        app(Policy::class)->save($this->admin(),$e,$this->input('self_only','field'));
        $raw=AttendanceRawPunch::create(['company_id'=>$company->id,'employee_id'=>$e->id,'source'=>'device','punched_at'=>'2026-12-22 03:00:00','source_timezone'=>'Asia/Dhaka','processing_status'=>'pending','ingestion_key'=>hash('sha256','phase7-fixture')]);
        $this->assertTrue(Policy::holdDevice($raw,'Asia/Dhaka'));
        $this->assertDatabaseHas('attendance_raw_punches',['id'=>$raw->id,'processing_status'=>'ignored','processing_error'=>Policy::IGNORED]);
        $this->assertNull(app(AttendanceProcessor::class)->processEmployeeDay($e->id,'2026-12-22'));
        PayrollPeriod::create(['company_id'=>$company->id,'name'=>'Dec','code'=>'DEC','start_date'=>'2026-12-01','end_date'=>'2026-12-31','status'=>'closed','is_locked'=>true]);
        $this->assertTrue(Policy::payrollLocked($company->id,'2026-12-21'));
        $this->assertNull(app(AttendanceProcessor::class)->processEmployeeDay($e->id,'2026-12-21'));
        $this->assertDatabaseCount('attendance_records',0);
        $this->assertDatabaseCount('attendance_raw_punches',1);
    }
    public function test_notification_deduplication_and_stale_suppression_without_sending(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 03:00:00','UTC'));
        [$user,$company,$e,$shift]=$this->fixture('P7D');
        app(Policy::class)->save($this->admin(),$e,$this->input('both','field'));
        $event='attendance.checkin_reminder';
        DB::table('business_notification_settings')->updateOrInsert(['id'=>1],['automation_enabled'=>true]);
        BusinessNotificationTemplate::query()->updateOrCreate(['event'=>$event,'audience'=>'employee','channel'=>'email'],['subject'=>'Attendance {reference}','body'=>'{name}: {status}','enabled'=>true]);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-22 03:00:00','UTC'));
        $service=app(AttendanceNotifications::class);
        $e->load(['company','user.profile']);
        $now=CarbonImmutable::now('UTC');
        $this->assertSame(1,$service->queue($e,'2026-12-22',$event,$now));
        $this->assertSame(0,$service->queue($e,'2026-12-22',$event,$now));
        $delivery=BusinessNotificationDelivery::query()->where('event',$event)->firstOrFail();
        $this->assertSame($user->email,$delivery->recipient);
        $this->assertNull($service->preflight($delivery));
        DB::table(SelfAttendanceReview::PUNCHES)->insert(['company_id'=>$company->id,'employee_id'=>$e->id,'shift_id'=>$shift->id,'attendance_date'=>'2026-12-22','direction'=>'check_in','punched_at'=>'2026-12-22 03:01:00','timezone'=>'Asia/Dhaka','status'=>'phase3_evidence_trial']);
        $this->assertSame('cancelled',$service->preflight($delivery)['status']);
        $this->assertDatabaseCount(AttendanceNotifications::TABLE,1);
        $this->assertDatabaseCount('business_notification_deliveries',1);
    }
}
