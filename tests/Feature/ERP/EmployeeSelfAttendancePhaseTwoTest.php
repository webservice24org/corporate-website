<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\AttendanceShift;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeShiftAssignment;
use App\Models\User;
use App\Services\HRM\EmployeeIdentity;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class EmployeeSelfAttendancePhaseTwoTest extends TestCase
{
    use RefreshDatabase;

    private function linked(bool $enabled = true): array
    {
        $user = User::factory()->create();
        $company = Company::create(['name' => 'Phase two', 'code' => 'P2-'.$user->id, 'status' => 'active', 'timezone' => 'Asia/Dhaka']);
        $employee = Employee::create([
            'user_id' => $user->id, 'company_id' => $company->id, 'employee_number' => 'P2-'.$user->id,
            'first_name' => 'Test', 'last_name' => 'Employee', 'employment_status' => 'active',
            'self_attendance_enabled' => $enabled,
        ]);
        $shift = AttendanceShift::create([
            'company_id' => $company->id, 'name' => 'Day shift', 'code' => 'DAY', 'start_time' => '09:00',
            'end_time' => '17:00', 'status' => 'active', 'working_days' => [1,2,3,4,5],
        ]);
        EmployeeShiftAssignment::create([
            'employee_id' => $employee->id, 'shift_id' => $shift->id, 'effective_from' => '2026-12-01', 'status' => 'active',
        ]);
        return [$user, $employee, $shift];
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function payload(array $intent): array
    {
        $token = $this->postJson('/employee/attendance/capture-challenge', $intent)
            ->assertOk()->json('capture_token');
        return [
            ...$intent,
            'capture_token' => $token,
            'latitude' => 23.700001, 'longitude' => 90.400001, 'accuracy_m' => 20,
            'selfie' => UploadedFile::fake()->image('camera.jpg', 640, 480)->size(60),
        ];
    }

    public function test_trial_punches_are_authenticated_server_timed_unique_private_and_not_official(): void
    {
        if (!extension_loaded('gd')) $this->markTestSkipped('PHP GD is required.');
        Storage::fake('local');
        [$user, $employee, $shift] = $this->linked();
        [$otherUser] = $this->linked();
        $intent = ['direction' => 'check_in', 'attendance_date' => '2026-12-21', 'shift_id' => $shift->id];
        $url = '/employee/attendance/punch';
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 03:30:00', 'UTC'));
        $this->postJson($url, $intent)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson($url, $intent)->assertForbidden();
        $this->actingAs($user)->postJson($url, $intent)->assertUnprocessable()->assertJsonValidationErrors(['selfie', 'latitude', 'capture_token']);
        $this->postJson('/employee/attendance/capture-challenge', [...$intent, 'direction' => 'check_out'])->assertUnprocessable();
        $payload = $this->payload($intent);
        $this->post($url, [...$payload, 'work_items' => [['description' => 'No list at check-in', 'status' => 'completed']]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('work_items');
        $this->assertDatabaseCount('employee_self_attendance_punches', 0);
        $this->assertDatabaseCount('employee_self_attendance_work_items', 0);
        $payload['selfie'] = UploadedFile::fake()->image('camera.jpg', 640, 480);
        $this->post($url, [...$payload, 'employee_id' => 999999, 'punched_at' => '1999-01-01'])->assertRedirect('/employee/attendance');
        $row = DB::table('employee_self_attendance_punches')->first();
        $this->assertSame((int) $employee->id, (int) $row->employee_id);
        $this->assertSame('2026-12-21 03:30:00', $row->punched_at);
        $this->assertSame('phase3_evidence_trial', $row->status);
        $this->assertEquals(23.700001, $row->latitude);
        $this->assertLessThanOrEqual(102400, $row->selfie_bytes);
        Storage::disk('local')->assertExists($row->selfie_path);
        $this->assertSame($row->selfie_sha256, hash('sha256', Storage::disk('local')->get($row->selfie_path)));
        $this->get('/employee/attendance/punches/'.$row->id.'/selfie')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($otherUser)->get('/employee/attendance/punches/'.$row->id.'/selfie')->assertNotFound();
        $this->get('/erp/attendance/self-evidence/'.$row->id.'/selfie')->assertForbidden();
        $super = User::factory()->create();
        $super->assignRole(Role::findOrCreate('super-admin', 'web'));
        $this->actingAs($super)->get('/erp/attendance/self-evidence/'.$row->id.'/selfie')->assertOk();
        $this->actingAs($user)->postJson('/employee/attendance/capture-challenge', $intent)->assertUnprocessable();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 11:05:00', 'UTC'));
        $checkout = $this->payload([...$intent, 'direction' => 'check_out']);
        $this->post($url, $checkout, ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('work_items');
        foreach ([
            [['description' => '   ', 'status' => 'completed']],
            [['description' => 'Follow up', 'status' => 'unknown']],
            [['description' => str_repeat('x', 1001), 'status' => 'pending']],
        ] as $invalid) {
            $checkout['selfie'] = UploadedFile::fake()->image('camera.jpg', 640, 480);
            $this->post($url, [...$checkout, 'work_items' => $invalid], ['Accept' => 'application/json'])
                ->assertUnprocessable();
        }
        $this->assertDatabaseCount('employee_self_attendance_punches', 1);
        $this->assertDatabaseCount('employee_self_attendance_work_items', 0);
        $this->assertCount(1, Storage::disk('local')->allFiles('self-attendance'));
        $checkout['selfie'] = UploadedFile::fake()->image('camera.jpg', 640, 480);
        $checkout['work_items'] = [
            ['description' => 'Completed depot visits', 'status' => 'completed'],
            ['description' => 'পরবর্তী গ্রাহকের ফলোআপ', 'status' => 'pending'],
        ];
        $this->post($url, $checkout)->assertRedirect('/employee/attendance?work_month=2026-12');
        $out = DB::table('employee_self_attendance_punches')->where('direction', 'check_out')->first();
        $this->assertSame('phase4_work_trial', $out->status);
        $this->assertDatabaseHas('employee_self_attendance_work_items', ['punch_id' => $out->id, 'position' => 1, 'description' => 'Completed depot visits', 'status' => 'completed']);
        $this->assertDatabaseHas('employee_self_attendance_work_items', ['punch_id' => $out->id, 'position' => 2, 'status' => 'pending']);
        $this->assertDatabaseCount('employee_self_attendance_work_items', 2);
        $this->assertDatabaseCount('employee_self_attendance_punches', 2);
        $this->assertDatabaseCount('attendance_raw_punches', 0);
        $this->assertDatabaseCount('attendance_records', 0);
        $this->withoutVite();
        $this->get('/employee/attendance?work_month=2026-12')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Employee/Attendance')->has('work_history.data', 1)
                ->where('work_history.data.0.work_items.0.description', 'Completed depot visits')
                ->where('work_history.data.0.work_items.1.status', 'pending'));
        $this->actingAs($otherUser)->get('/employee/attendance?work_month=2026-12')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('work_history.data', 0));
        $this->get('/erp/attendance/self-evidence?month=2026-12&record_filter=with_work')->assertForbidden();
        $this->actingAs($super)->get('/erp/attendance/self-evidence?month=2026-12&record_filter=with_work')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('punches.data', 1)->has('punches.data.0.work_items', 2));

        // Phase 5: no promotion until an explicit authorized review of BOTH punches.
        $reviewUrl = '/erp/attendance/self-evidence/'.$out->id.'/review';
        $reviews = app(\App\Services\Attendance\SelfAttendanceReview::class);
        $preview = $reviews->preview($super, (int) $out->id);
        $this->assertSame([], $preview['reasons']);
        $input = ['decision'=>'approved', 'note'=>'Verified both selfies, GPS and work list.', 'token'=>$preview['token']];
        $this->actingAs($otherUser)->get($reviewUrl)->assertForbidden();
        $this->postJson($reviewUrl, $input)->assertForbidden();
        $this->actingAs($super)->get($reviewUrl)->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('ERP/HRM/Attendance/SelfEvidence/Review')->has('work_items', 2)->where('raw_count', 0));
        $this->postJson($reviewUrl, [...$input, 'note'=>' '])->assertUnprocessable();
        $this->assertDatabaseCount('attendance_records', 0);

        // A locked period blocks approval; stale preview also cannot authorize it.
        $period = \App\Models\PayrollPeriod::create(['company_id'=>$employee->company_id, 'name'=>'Test December', 'code'=>'DEC',
            'start_date'=>'2026-12-01', 'end_date'=>'2026-12-31', 'status'=>'closed', 'is_locked'=>true]);
        $this->postJson($reviewUrl, $input)->assertUnprocessable();
        $locked = $reviews->preview($super, (int) $out->id);
        $this->assertTrue($locked['locked']);
        $this->postJson($reviewUrl, [...$input,'token'=>$locked['token']])->assertUnprocessable();
        $this->assertDatabaseCount('attendance_raw_punches', 0);
        $this->assertDatabaseCount('employee_self_attendance_reviews', 0);
        $period->update(['status'=>'open','is_locked'=>false]);

        // Pending real device evidence blocks self approval, even before it has an official record.
        $device = \App\Models\AttendanceRawPunch::create(['company_id'=>$employee->company_id, 'employee_id'=>$employee->id,
            'source'=>'device','punched_at'=>'2026-12-21 03:35:00','source_timezone'=>'Asia/Dhaka','processing_status'=>'pending']);
        $conflict = $reviews->preview($super, (int) $out->id);
        $this->assertCount(1, $conflict['raw']);
        $this->postJson($reviewUrl, [...$input,'token'=>$conflict['token']])->assertUnprocessable();
        $this->assertDatabaseCount('attendance_records', 0);
        $device->delete(); // isolated test fixture only, never part of production code

        $fresh = $reviews->preview($super, (int) $out->id);
        $this->post($reviewUrl, [...$input,'token'=>$fresh['token']])->assertRedirect($reviewUrl);
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('attendance_raw_punches', 2);
        $this->assertDatabaseCount('employee_self_attendance_reviews', 1);
        $record = \App\Models\AttendanceRecord::firstOrFail();
        $this->assertSame('self_attendance', $record->source);
        $this->assertSame(2, (int) $record->punch_count);
        $this->assertSame('2026-12-21 03:30:00', $record->getRawOriginal('check_in_at'));
        $this->assertSame('2026-12-21 11:05:00', $record->getRawOriginal('check_out_at'));
        $this->assertSame(2, $record->rawPunches()->count());
        $this->postJson($reviewUrl, [...$input,'token'=>$fresh['token']])->assertUnprocessable();
        $this->assertDatabaseCount('attendance_records', 1);

        // Later device events in the protected window remain intact and pending.
        $late = \App\Models\AttendanceRawPunch::create(['company_id'=>$employee->company_id, 'employee_id'=>$employee->id,
            'source'=>'device','punched_at'=>'2026-12-21 11:06:00','source_timezone'=>'Asia/Dhaka','processing_status'=>'pending']);
        $processor = app(\App\Services\Attendance\AttendanceProcessor::class);
        $processor->processPending();
        $this->assertSame('pending', $late->fresh()->processing_status);
        $this->assertNull($processor->reprocessRecord($record));
        $this->assertSame('2026-12-21 11:05:00', $record->fresh()->getRawOriginal('check_out_at'));
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseCount('employee_self_attendance_work_items', 2);
        $this->assertCount(2, Storage::disk('local')->allFiles('self-attendance'));
        $this->actingAs($user)->get('/employee/attendance?work_month=2026-12')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('official.0.source', 'self_attendance')->where('work_history.data.0.review_decision', 'approved'));


    }

    public function test_expired_or_invalid_capture_never_saves_punch_or_photo(): void
    {
        if (!extension_loaded('gd')) $this->markTestSkipped('PHP GD is required.');
        Storage::fake('local');
        [$user, , $shift] = $this->linked();
        $intent = ['direction' => 'check_in', 'attendance_date' => '2026-12-21', 'shift_id' => $shift->id];
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 03:30:00', 'UTC'));
        $this->actingAs($user);
        $data = $this->payload($intent);
        $this->post('/employee/attendance/punch', [...$data, 'latitude' => '91'], ['Accept' => 'application/json'])->assertUnprocessable();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 03:34:00', 'UTC'));
        $data['selfie'] = UploadedFile::fake()->image('camera.jpg', 640, 480);
        $this->post('/employee/attendance/punch', $data, ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('selfie');
        $this->assertDatabaseCount('employee_self_attendance_punches', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_employee_role_has_no_admin_permissions_and_lands_in_personal_portal(): void
    {
        [$user] = $this->linked();
        $role = Role::findByName('employee', 'web');
        $this->assertCount(0, $role->permissions);
        $user->assignRole($role);
        $this->assertSame('/employee/attendance', \App\Services\Storefront\BuyerAccount::landing($user));
        $this->actingAs($user)->get('/erp/attendance/self-evidence')->assertForbidden();
        $this->get('/erp/dashboard')->assertForbidden();
    }

    public function test_disabled_employee_and_another_employees_shift_cannot_punch(): void
    {
        [$user, $employee, $shift] = $this->linked(false);
        [, , $otherShift] = $this->linked();
        $payload = ['direction' => 'check_in', 'attendance_date' => '2026-12-21', 'shift_id' => $shift->id];
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-21 03:30:00', 'UTC'));
        $this->actingAs($user)->postJson('/employee/attendance/punch', $payload)->assertForbidden();
        $employee->update(['self_attendance_enabled' => true]);
        $this->postJson('/employee/attendance/capture-challenge', [...$payload, 'shift_id' => $otherShift->id])->assertUnprocessable();
        $employee->update(['employment_status' => 'inactive']);
        $this->postJson('/employee/attendance/punch', $payload)->assertForbidden();
        $this->assertDatabaseCount('employee_self_attendance_punches', 0);
    }

    public function test_existing_photo_is_referenced_and_only_matching_legacy_number_is_cleared(): void
    {
        [$user, $employee] = $this->linked();
        $user->profile()->create(['employee_id' => $employee->employee_number, 'profile_photo' => 'user-profiles/test.jpg']);
        $this->assertSame('user-profiles/test.jpg', $employee->fresh()->display_photo);
        $this->assertNull($employee->fresh()->photo);
        DB::transaction(fn () => EmployeeIdentity::clearMatchingLegacyNumber($employee));
        $this->assertNull($user->profile()->first()->employee_id);
        $user->profile()->update(['employee_id' => 'different-legacy-number']);
        $this->assertFalse(DB::transaction(fn () => EmployeeIdentity::clearMatchingLegacyNumber($employee)));
        $this->assertSame('different-legacy-number', $user->profile()->first()->employee_id);
    }
}
