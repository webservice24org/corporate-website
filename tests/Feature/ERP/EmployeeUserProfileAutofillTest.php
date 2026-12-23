<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

final class EmployeeUserProfileAutofillTest extends TestCase
{
    use RefreshDatabase;

    private function hr(string $permission): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));

        return $user;
    }

    private function employee(User $user, Company $company): Employee
    {
        return Employee::create([
            'company_id' => $company->id,
            'user_id' => $user->id,
            'employee_number' => 'EMP-'.$user->id,
            'first_name' => 'Existing',
            'last_name' => 'Employee',
        ]);
    }

    public function test_create_profile_returns_only_permitted_fields_and_does_not_modify_records(): void
    {
        $actor = $this->hr('erp.employees.create');
        $user = User::factory()->create(['name' => 'Nadia Tasnim Rahman', 'email' => 'nadia@example.test']);
        $user->profile()->create([
            'phone' => '01000000000',
            'date_of_birth' => '1995-05-15',
            'gender' => 'Female',
            'address' => 'Sample address',
            'city' => 'Dhaka',
            'country' => 'Bangladesh',
            'bio' => 'Do not disclose',
            'profile_photo' => 'private-photo.jpg',
            'employee_id' => 'external-id',
        ]);

        $response = $this->actingAs($actor)->getJson("/erp/employees/login-users/{$user->id}/profile");
        $response->assertOk()->assertExactJson([
            'user_id' => $user->id,
            'has_profile' => true,
            'profile_photo' => 'private-photo.jpg',
            'needs_last_name' => false,
            'fields' => [
                'employee_number' => 'EXTERNAL-ID',
                'first_name' => 'Nadia', 'middle_name' => 'Tasnim', 'last_name' => 'Rahman',
                'work_email' => 'nadia@example.test', 'personal_phone' => '01000000000',
                'date_of_birth' => '1995-05-15', 'gender' => 'female',
                'present_address' => 'Sample address', 'city' => 'Dhaka', 'country' => 'Bangladesh',
            ],
        ]);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_guest_and_unpermitted_account_cannot_read_profile(): void
    {
        $target = User::factory()->create();
        $url = "/erp/employees/login-users/{$target->id}/profile";
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
        $this->actingAs($this->hr('erp.employees.edit'))->getJson($url)->assertForbidden();
    }

    public function test_missing_profile_and_single_name_do_not_invent_identity_fields(): void
    {
        $actor = $this->hr('erp.employees.create');
        $user = User::factory()->create(['name' => 'মোহন', 'email' => 'mohan@example.test']);
        $this->actingAs($actor)->getJson("/erp/employees/login-users/{$user->id}/profile")
            ->assertOk()->assertExactJson([
                'user_id' => $user->id,
                'has_profile' => false,
                'profile_photo' => null,
                'needs_last_name' => true,
                'fields' => ['first_name' => 'মোহন', 'work_email' => 'mohan@example.test'],
            ]);
    }

    public function test_create_and_edit_reject_another_employees_linked_user(): void
    {
        $company = Company::create(['name' => 'Test company', 'code' => 'TEST-EMPLOYEE-AUTOFILL']);
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $employee = $this->employee($user, $company);
        $otherEmployee = $this->employee($otherUser, $company);

        $this->actingAs($this->hr('erp.employees.create'))
            ->getJson("/erp/employees/login-users/{$user->id}/profile")->assertStatus(409);

        $this->actingAs($this->hr('erp.employees.edit'));
        $this->getJson("/erp/employees/{$employee->id}/login-users/{$user->id}/profile")->assertOk();
        $this->getJson("/erp/employees/{$otherEmployee->id}/login-users/{$user->id}/profile")->assertStatus(409);
        $free = User::factory()->create();
        $this->getJson("/erp/employees/{$employee->id}/login-users/{$free->id}/profile")->assertOk();
    }
}
