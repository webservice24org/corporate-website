<?php

declare(strict_types=1);
namespace Tests\Feature\ERP;

use App\Models\AttendanceRawPunch;
use App\Models\AttendanceShift;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\SelfAttendanceReview;
use App\Services\Notifications\AttendanceBellSync;
use App\Services\Notifications\NotificationFeed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class AttendanceTopbarNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function employee(Company $company,string $number): array
    {
        $user=User::factory()->create();
        $employee=Employee::create(['user_id'=>$user->id,'company_id'=>$company->id,'employee_number'=>$number,'first_name'=>'Test','last_name'=>'Employee','employment_status'=>'active','self_attendance_enabled'=>true]);
        return [$user,$employee];
    }

    public function test_device_and_self_alerts_are_idempotent_and_company_scoped(): void
    {
        $a=Company::create(['name'=>'Topbar A','code'=>'TOPA','status'=>'active','timezone'=>'Asia/Dhaka']);
        $b=Company::create(['name'=>'Topbar B','code'=>'TOPB','status'=>'active','timezone'=>'Asia/Dhaka']);
        [$worker,$employee]=$this->employee($a,'TOP-01');
        [$hr]=$this->employee($a,'TOP-02');
        [$other]=$this->employee($b,'TOP-03');
        $permission=Permission::findOrCreate('erp.attendance-records.view','web');
        $hr->givePermissionTo($permission);
        $other->givePermissionTo($permission);
        $admin=User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super-admin','web'));
        $shift=AttendanceShift::create(['company_id'=>$a->id,'name'=>'Day','code'=>'DAY','start_time'=>'09:00','end_time'=>'17:00','status'=>'active','check_in_window_before_minutes'=>60,'check_in_window_after_minutes'=>60,'check_out_window_before_minutes'=>30,'check_out_window_after_minutes'=>60]);
        foreach(['check_in'=>'03:01:00','check_out'=>'11:01:00'] as $direction=>$time) {
            DB::table(SelfAttendanceReview::PUNCHES)->insert(['company_id'=>$a->id,'employee_id'=>$employee->id,'shift_id'=>$shift->id,'attendance_date'=>'2026-12-22','direction'=>$direction,'punched_at'=>'2026-12-22 '.$time,'timezone'=>'Asia/Dhaka','status'=>'phase3_evidence_trial']);
        }
        foreach(['device'=>'OUT','self_attendance'=>'IN'] as $source=>$state) {
            AttendanceRawPunch::create(['company_id'=>$a->id,'employee_id'=>$employee->id,'source'=>$source,'punch_state'=>$state,'punched_at'=>'2026-12-22 11:10:00','source_timezone'=>'Asia/Dhaka','processing_status'=>'pending','ingestion_key'=>hash('sha256','topbar-'.$source)]);
        }
        $sync=app(AttendanceBellSync::class);
        $this->assertSame(['self'=>2,'device'=>1,'failed'=>0],$sync->scan());
        $this->assertSame(['self'=>0,'device'=>0,'failed'=>0],$sync->scan());
        $this->assertDatabaseCount(AttendanceBellSync::EVENTS,3);
        $feed=app(NotificationFeed::class);
        $this->assertSame(3,$feed->summary($admin)['unread_count']);
        $this->assertSame(3,$feed->summary($hr)['unread_count']);
        $this->assertSame(0,$feed->summary($worker)['unread_count']);
        $this->assertSame(0,$feed->summary($other)['unread_count']);
        $items=$feed->summary($admin)['items'];
        $this->assertContains('Self attendance · Check-in',array_column($items,'title'));
        $this->assertContains('Self attendance · Check-out',array_column($items,'title'));
        $this->assertContains('Device attendance · Check-out',array_column($items,'title'));
        $id=$feed->summary($hr)['items'][0]['id'];
        $this->actingAs($other)->post('/erp/notifications/'.$id.'/read')->assertNotFound();
        $this->actingAs($hr)->getJson('/erp/notifications/feed')->assertOk()->assertJsonPath('unread_count',3);
        $this->post('/erp/notifications/'.$id.'/read')->assertRedirect();
        $this->getJson('/erp/notifications/feed')->assertJsonPath('unread_count',2);
        $hr->revokePermissionTo($permission);
        $this->getJson('/erp/notifications/feed')->assertJsonPath('unread_count',0);
        $this->post('/erp/notifications/'.$id.'/read')->assertNotFound();
        $this->assertDatabaseCount('attendance_records',0);
    }

    public function test_unknown_device_state_is_not_guessed(): void
    {
        $this->assertNull(AttendanceBellSync::direction('0'));
        $this->assertNull(AttendanceBellSync::direction('1'));
        $this->assertSame('check_in',AttendanceBellSync::direction('check-in'));
        $this->assertSame('check_out',AttendanceBellSync::direction('check out'));
    }
}
