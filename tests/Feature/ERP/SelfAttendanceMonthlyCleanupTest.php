<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\AttendanceRawPunch;
use App\Models\AttendanceRecord;
use App\Models\AttendanceShift;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\Attendance\SelfAttendanceMonthlyReport;
use App\Services\Attendance\SelfAttendancePhotoCleanup;
use App\Services\Attendance\SelfAttendanceReview;
use App\Services\Attendance\SelfAttendanceWorkList;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class SelfAttendanceMonthlyCleanupTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $code): array
    {
        $user = User::factory()->create();
        $company = Company::create(['name'=>'Test '.$code,'code'=>$code,'status'=>'active','timezone'=>'Asia/Dhaka']);
        $employee = Employee::create(['user_id'=>$user->id,'company_id'=>$company->id,'employee_number'=>$code.'-01',
            'first_name'=>'Test','last_name'=>'Employee','employment_status'=>'active','self_attendance_enabled'=>true]);
        $shift = AttendanceShift::create(['company_id'=>$company->id,'name'=>'Day','code'=>'DAY','start_time'=>'09:00','end_time'=>'17:00','status'=>'active']);
        return [$user,$company,$employee,$shift];
    }

    private function punch(Company $company, Employee $employee, AttendanceShift $shift, string $date, string $direction, string $time): object
    {
        // A small isolated storage fixture; the Phase 3/5 tests exercise real JPEG capture.
        $contents = 'private-test-evidence-'.bin2hex(random_bytes(16));
        $path = 'self-attendance/'.bin2hex(random_bytes(24)).'.jpg';
        Storage::disk('local')->put($path,$contents);
        $id = DB::table(SelfAttendanceReview::PUNCHES)->insertGetId([
            'company_id'=>$company->id,'employee_id'=>$employee->id,'shift_id'=>$shift->id,'attendance_date'=>$date,
            'direction'=>$direction,'punched_at'=>$date.' '.$time,'timezone'=>'Asia/Dhaka','status'=>$direction==='check_out'?'phase4_work_trial':'phase3_evidence_trial',
            'latitude'=>23.7,'longitude'=>90.4,'accuracy_m'=>30,'selfie_path'=>$path,'selfie_bytes'=>strlen($contents),
            'selfie_sha256'=>hash('sha256',$contents),'evidence_received_at'=>$date.' '.$time,
        ]);
        return DB::table(SelfAttendanceReview::PUNCHES)->where('id',$id)->first();
    }

    private function approve(User $admin, Company $company, Employee $employee, AttendanceShift $shift, string $date): array
    {
        $in = $this->punch($company,$employee,$shift,$date,'check_in','03:00:00');
        $out = $this->punch($company,$employee,$shift,$date,'check_out','11:00:00');
        SelfAttendanceWorkList::insertForCheckout($out->id,[['description'=>'=1+1 (test literal)','status'=>'completed'],['description'=>'পরবর্তী কাজ','status'=>'pending']]);
        $record = AttendanceRecord::create(['company_id'=>$company->id,'employee_id'=>$employee->id,'shift_id'=>$shift->id,'attendance_date'=>$date,
            'check_in_at'=>$in->punched_at,'check_out_at'=>$out->punched_at,'worked_minutes'=>480,'punch_count'=>2,'attendance_status'=>'present','source'=>'self_attendance','is_manual'=>false]);
        $ids = [];
        foreach ([$in,$out] as $p) $ids[] = AttendanceRawPunch::create(['company_id'=>$company->id,'employee_id'=>$employee->id,
            'source'=>'self_attendance','source_record_id'=>(string)$p->id,'punch_state'=>$p->direction,'punched_at'=>$p->punched_at,'processing_status'=>'processed'])->id;
        $record->rawPunches()->sync($ids);
        DB::table(SelfAttendanceReview::TABLE)->insert(['checkout_punch_id'=>$out->id,'checkin_punch_id'=>$in->id,'attendance_record_id'=>$record->id,
            'decision'=>'approved','note'=>'Reviewed test evidence','reviewed_by'=>$admin->id,'reviewed_at'=>$date.' 11:10:00',
            'window_start_utc'=>$date.' 00:00:00','window_end_utc'=>$date.' 17:00:00']);
        return [$in,$out,$record];
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super-admin','web'));
        return $admin;
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_monthly_report_cleanup_preserves_records_and_holds_unreviewed_and_other_companies(): void
    {
        Storage::fake('local');
        $admin = $this->admin();
        [$employeeUser,$company,$employee,$shift] = $this->fixture('M1');
        [, $otherCompany,$otherEmployee,$otherShift] = $this->fixture('M2');
        [$in,$out,$record] = $this->approve($admin,$company,$employee,$shift,'2026-12-21');
        $pending = $this->punch($company,$employee,$shift,'2026-12-22','check_in','03:00:00');
        $other = $this->punch($otherCompany,$otherEmployee,$otherShift,'2026-12-21','check_in','03:00:00');
        $reports = app(SelfAttendanceMonthlyReport::class);
        $cleanup = app(SelfAttendancePhotoCleanup::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-25 00:00:00','UTC'));
        $snap = $reports->snapshot($company,'2026-12');
        $base = '/erp/attendance/self-monthly';
        $params = '?company_id='.$company->id.'&month=2026-12';
        $this->actingAs($employeeUser)->get($base.$params)->assertForbidden();
        $this->get($base.'/preview/evidence'.$params)->assertForbidden();
        $this->actingAs($admin)->postJson($base.'/finalize',['company_id'=>$company->id,'month'=>'2026-12','token'=>$snap['hash'],'note'=>'Open month'])->assertUnprocessable();
        $this->assertDatabaseCount(SelfAttendanceMonthlyReport::TABLE,0);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-01 06:00:00','UTC'));
        $snap = $reports->snapshot($company,'2026-12');
        $this->assertTrue($snap['past']);
        $this->assertCount(1,$snap['data']['official']);
        $this->assertSame(2,$cleanup->preview($snap)['ready']);
        $this->assertSame(1,$cleanup->preview($snap)['held']);
        $this->assertStringContainsString("'=1+1 (test literal)",$reports->csv($snap['data'],'work'));
        $this->assertStringContainsString('পরবর্তী কাজ',$reports->csv($snap['data'],'work'));
        $reportId = $reports->finalize($admin,$company->id,'2026-12',$snap['hash'],'Month verified.');
        $this->assertSame($reportId,$reports->finalize($admin,$company->id,'2026-12',$snap['hash'],'Repeat no duplicate.'));
        $this->assertDatabaseCount(SelfAttendanceMonthlyReport::TABLE,1);
        $this->withoutVite()->get($base.$params)->assertOk();
        $this->get($base.'/'.$reportId.'/export/work')->assertOk();
        $this->actingAs($employeeUser)->get($base.'/'.$reportId.'/export/work')->assertForbidden();
        $this->postJson($base.'/'.$reportId.'/cleanup',['confirmation'=>'DELETE SELFIES 2026-12','note'=>'Test','backed_up'=>true])->assertForbidden();
        $this->actingAs($admin)->postJson($base.'/'.$reportId.'/cleanup',['confirmation'=>'wrong','note'=>'Test','backed_up'=>true])->assertUnprocessable();
        Storage::disk('local')->assertExists($in->selfie_path);

        // Source changes invalidate the finalized revision until re-finalized.
        $record->update(['worked_minutes'=>479]);
        $this->postJson($base.'/'.$reportId.'/cleanup',['confirmation'=>'DELETE SELFIES 2026-12','note'=>'Stale','backed_up'=>true])->assertUnprocessable();
        $fresh = $reports->snapshot($company,'2026-12');
        $report2 = $reports->finalize($admin,$company->id,'2026-12',$fresh['hash'],'Updated official record checked.');
        $this->assertNotSame($reportId,$report2);
        $this->assertDatabaseCount(SelfAttendanceMonthlyReport::TABLE,2);
        $result = $cleanup->cleanup($admin,$report2,'DELETE SELFIES 2026-12','Saved reports externally.',true);
        $this->assertSame(2,$result['deleted']);
        Storage::disk('local')->assertMissing($in->selfie_path);
        Storage::disk('local')->assertMissing($out->selfie_path);
        Storage::disk('local')->assertExists($pending->selfie_path);
        Storage::disk('local')->assertExists($other->selfie_path);
        $this->assertDatabaseHas(SelfAttendanceReview::PUNCHES,['id'=>$in->id,'selfie_path'=>null,'selfie_sha256'=>$in->selfie_sha256,'selfie_bytes'=>$in->selfie_bytes]);
        $this->assertDatabaseHas(SelfAttendanceReview::PUNCHES,['id'=>$out->id,'latitude'=>$out->latitude,'selfie_path'=>null]);
        $this->assertDatabaseCount(SelfAttendanceWorkList::TABLE,2);
        $this->assertDatabaseCount(SelfAttendanceReview::TABLE,1);
        $this->assertDatabaseCount('attendance_records',1);
        $this->assertDatabaseCount('attendance_raw_punches',2);
        $this->assertSame($fresh['hash'],$reports->snapshot($company,'2026-12')['hash']);
        $this->assertSame(0,$cleanup->cleanup($admin,$report2,'DELETE SELFIES 2026-12','Repeat',true)['deleted']);
        $this->assertDatabaseCount(SelfAttendancePhotoCleanup::TABLE,2);
        $this->assertSame(2,$cleanup->preview($reports->snapshot($company,'2026-12'))['deleted']);
        $this->actingAs($employeeUser)->get('/employee/attendance/punches/'.$in->id.'/selfie')->assertNotFound();
    }

    public function test_missing_modified_and_late_device_evidence_are_not_deleted(): void
    {
        Storage::fake('local');
        $admin = $this->admin();
        [, $company,$employee,$shift] = $this->fixture('M3');
        [$in,$out] = $this->approve($admin,$company,$employee,$shift,'2026-11-19');
        [$conflictIn,$conflictOut] = $this->approve($admin,$company,$employee,$shift,'2026-11-20');
        AttendanceRawPunch::create(['company_id'=>$company->id,'employee_id'=>$employee->id,'source'=>'device',
            'punched_at'=>'2026-11-20 11:05:00','processing_status'=>'pending']);
        Storage::disk('local')->delete($in->selfie_path);
        Storage::disk('local')->put($out->selfie_path,'modified bytes');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 00:00:00','UTC'));
        $reports = app(SelfAttendanceMonthlyReport::class);
        $cleanup = app(SelfAttendancePhotoCleanup::class);
        $snap = $reports->snapshot($company,'2026-11');
        $this->assertSame(2,$cleanup->preview($snap)['held']);
        $id = $reports->finalize($admin,$company->id,'2026-11',$snap['hash'],'Test snapshot.');
        $result = $cleanup->cleanup($admin,$id,'DELETE SELFIES 2026-11','Test integrity.',true);
        $this->assertSame(['deleted'=>0,'deleted_bytes'=>0,'failed'=>1,'missing'=>1],$result);
        Storage::disk('local')->assertExists($out->selfie_path);
        Storage::disk('local')->assertExists($conflictIn->selfie_path);
        Storage::disk('local')->assertExists($conflictOut->selfie_path);
        $this->assertDatabaseHas(SelfAttendanceReview::PUNCHES,['id'=>$in->id,'selfie_path'=>$in->selfie_path]);
        $this->assertDatabaseHas(SelfAttendancePhotoCleanup::TABLE,['punch_id'=>$in->id,'status'=>'missing']);
        $this->assertDatabaseHas(SelfAttendancePhotoCleanup::TABLE,['punch_id'=>$out->id,'status'=>'failed']);
        $this->assertSame(2,$cleanup->preview($reports->snapshot($company,'2026-11'))['failed_or_missing']);
        $this->assertSame(0,$cleanup->cleanup($admin,$id,'DELETE SELFIES 2026-11','No automatic retry.',true)['deleted']);
        $this->assertDatabaseCount(SelfAttendancePhotoCleanup::TABLE,2);
    }
}
