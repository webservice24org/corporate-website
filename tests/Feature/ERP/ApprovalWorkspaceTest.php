<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\Approval\ApprovalConfigurationEvent;
use App\Models\Approval\ApprovalVersion;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use App\Services\ERP\Approval\ApprovalAdapterRegistry;
use App\Services\ERP\Approval\ApprovalRequestEngine;
use App\Services\ERP\Approval\ApprovalWorkflowAdministration;
use Database\Seeders\ApprovalWorkflowPermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\ERP\ApprovalEngineTestAdapter;
use Tests\TestCase;

final class ApprovalWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ApprovalWorkflowPermissionSeeder::class);
        Permission::findOrCreate('erp.leave-requests.approve', 'web');
        Role::findOrCreate('super-admin', 'web');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('super-admin');
        $this->company = Company::query()->create(['code' => 'AP75', 'name' => 'Approval 75', 'status' => 'active', 'currency_code' => 'BDT']);
        $this->reviewer = $this->staff();
        $this->reviewer->givePermissionTo('erp.leave-requests.approve');
    }

    private function staff(): User
    {
        $user = User::factory()->create();
        Employee::query()->create(['company_id' => $this->company->getKey(), 'user_id' => $user->getKey(), 'employee_number' => 'AP75-'.$user->getKey(), 'first_name' => 'Review', 'last_name' => 'User', 'employment_status' => 'active']);

        return $user;
    }

    /** @return array<string, mixed> */
    private function input(): array
    {
        return ['code' => 'leave', 'name' => 'Leave review', 'enabled' => false, 'revision' => null, 'version_id' => null, 'effective_from' => '2026-01-01', 'effective_until' => '2026-12-31', 'min_days' => '0.00', 'max_days' => '9999.99', 'department_ids' => [], 'steps' => [['name' => 'Independent review', 'user_ids' => [(int) $this->reviewer->getKey()]]], 'reason' => 'Initial review policy'];
    }

    private function draft(): ApprovalVersion
    {
        return app(ApprovalWorkflowAdministration::class)->save($this->admin, (int) $this->company->getKey(), $this->input());
    }

    private function url(string $path = '/erp/approval-workflows'): string
    {
        return $path.'?company_id='.$this->company->getKey();
    }

    public function test_guests_redirect_to_login(): void
    {
        $this->get('/erp/approval-workflows')->assertRedirect('/login');
        $this->get('/erp/approvals')->assertRedirect('/login');
    }

    public function test_unprivileged_staff_cannot_read_configuration_or_inbox(): void
    {
        $user = $this->staff();
        $this->actingAs($user)->get($this->url())->assertForbidden();
        $this->actingAs($user)->get($this->url('/erp/approvals'))->assertForbidden();
    }

    public function test_global_admin_without_company_sees_selector_only(): void
    {
        $this->actingAs($this->admin)->get('/erp/approval-workflows')->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/Approval/Workflows/Index')->where('company', null)->has('rows', 0));
    }

    public function test_view_only_staff_can_read_but_not_create(): void
    {
        $user = $this->staff();
        $user->givePermissionTo('erp.approval-workflows.view');
        $this->actingAs($user)->get($this->url())->assertOk();
        $this->actingAs($user)->get($this->url('/erp/approval-workflows/create'))->assertForbidden();
        $this->actingAs($user)->post($this->url(), $this->input())->assertForbidden();
    }

    public function test_staff_cannot_select_foreign_company(): void
    {
        $foreign = Company::query()->create(['code' => 'AP75-B', 'name' => 'Foreign', 'status' => 'active', 'currency_code' => 'BDT']);
        $this->reviewer->givePermissionTo('erp.approval-workflows.view');
        $this->actingAs($this->reviewer)->get('/erp/approval-workflows?company_id='.$foreign->getKey())->assertForbidden();
    }

    public function test_create_page_and_reviewer_choices_resolve(): void
    {
        $this->actingAs($this->admin)->get($this->url('/erp/approval-workflows/create'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/Approval/Workflows/Form')->has('reviewers', 1)->where('reviewers.0.id', $this->reviewer->getKey())->where('definition', null));
    }

    public function test_http_create_records_draft_and_configuration_history(): void
    {
        $this->actingAs($this->admin)->post($this->url(), $this->input())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('approval_versions', ['state' => 'draft']);
        $this->assertDatabaseHas('approval_configuration_events', ['revision' => 1, 'action' => 'create']);
        $this->assertDatabaseCount('approval_requests', 0);
    }

    public function test_show_and_edit_pages_exist(): void
    {
        $version = $this->draft();
        $definition = $version->getAttribute('definition_id');
        $this->actingAs($this->admin)->get($this->url('/erp/approval-workflows/'.$definition))->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/Approval/Workflows/Show')->where('problem', null)->has('versions', 1));
        $this->actingAs($this->admin)->get($this->url('/erp/approval-workflows/'.$definition.'/edit').'&version_id='.$version->getKey())->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/Approval/Workflows/Form')->where('version.id', $version->getKey()));
    }

    public function test_draft_save_uses_definition_revision_and_preserves_version_identity(): void
    {
        $version = $this->draft();
        $definition = (int) $version->getAttribute('definition_id');
        $input = [...$this->input(), 'revision' => 1, 'version_id' => $version->getKey(), 'name' => 'Updated name'];
        $this->actingAs($this->admin)->put($this->url('/erp/approval-workflows/'.$definition), $input)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseCount('approval_versions', 1);
        $this->assertDatabaseHas('approval_definitions', ['id' => $definition, 'revision' => 2, 'name' => 'Updated name']);
        $this->assertDatabaseCount('approval_configuration_events', 2);
    }

    public function test_stale_save_is_rejected_without_new_history(): void
    {
        $version = $this->draft();
        $this->actingAs($this->admin)->put($this->url('/erp/approval-workflows/'.$version->getAttribute('definition_id')), [...$this->input(), 'revision' => 99, 'version_id' => $version->getKey()])->assertSessionHasErrors('workflow');
        $this->assertDatabaseCount('approval_configuration_events', 1);
    }

    public function test_publication_is_audited_and_retry_does_not_duplicate_history(): void
    {
        $version = $this->draft();
        $path = $this->url('/erp/approval-workflows/'.$version->getAttribute('definition_id').'/publish');
        $data = ['version_id' => $version->getKey(), 'revision' => 1, 'hash' => $version->getAttribute('payload_hash'), 'reason' => 'Reviewed policy'];
        $this->actingAs($this->admin)->post($path, $data)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($path, $data)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('approval_configuration_events', 2);
        $this->assertDatabaseHas('approval_versions', ['id' => $version->getKey(), 'state' => 'published']);
    }

    public function test_manage_without_publish_permission_cannot_publish(): void
    {
        $version = $this->draft();
        $this->reviewer->givePermissionTo(['erp.approval-workflows.view', 'erp.approval-workflows.manage']);
        $this->actingAs($this->reviewer)->post($this->url('/erp/approval-workflows/'.$version->getAttribute('definition_id').'/publish'), ['version_id' => $version->getKey(), 'revision' => 1, 'hash' => $version->getAttribute('payload_hash'), 'reason' => 'Review'])->assertForbidden();
    }

    public function test_enable_toggle_requires_revision_and_reason_and_is_audited(): void
    {
        $version = $this->draft();
        $this->actingAs($this->admin)->post($this->url('/erp/approval-workflows/'.$version->getAttribute('definition_id').'/enabled'), ['revision' => 1, 'enabled' => true, 'reason' => 'Make available'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('approval_definitions', ['enabled' => true, 'revision' => 2]);
        $this->assertDatabaseHas('approval_configuration_events', ['revision' => 2, 'action' => 'enable']);
    }

    public function test_raw_metadata_change_blocks_configuration_writes(): void
    {
        $version = $this->draft();
        DB::table('approval_definitions')->where('id', $version->getAttribute('definition_id'))->update(['name' => 'Tampered']);
        $this->actingAs($this->admin)->post($this->url('/erp/approval-workflows/'.$version->getAttribute('definition_id').'/enabled'), ['revision' => 1, 'enabled' => true, 'reason' => 'Enable'])->assertSessionHasErrors('workflow');
        $this->assertDatabaseCount('approval_configuration_events', 1);
    }

    public function test_deleted_configuration_history_is_not_recreated(): void
    {
        $version = $this->draft();
        DB::table('approval_configuration_events')->delete();
        $this->actingAs($this->admin)->post($this->url('/erp/approval-workflows/'.$version->getAttribute('definition_id').'/enabled'), ['revision' => 1, 'enabled' => true, 'reason' => 'Enable'])->assertSessionHasErrors('workflow');
        $this->assertDatabaseCount('approval_configuration_events', 0);
    }

    public function test_configuration_events_are_append_only_through_models(): void
    {
        $this->draft();
        $this->expectException(\LogicException::class);
        ApprovalConfigurationEvent::query()->firstOrFail()->update(['reason' => 'Rewrite']);
    }

    public function test_invalid_reviewer_payload_rolls_back_new_definition(): void
    {
        $input = [...$this->input(), 'steps' => [['name' => 'Bad', 'user_ids' => []]]];
        $this->actingAs($this->admin)->post($this->url(), $input)->assertSessionHasErrors();
        $this->assertDatabaseCount('approval_definitions', 0);
    }

    public function test_inbox_permission_does_not_grant_workflow_configuration(): void
    {
        $this->reviewer->givePermissionTo('erp.approval-inbox.view');
        $this->actingAs($this->reviewer)->get($this->url('/erp/approvals'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/Approval/Inbox/Index')->has('rows', 0));
        $this->actingAs($this->reviewer)->get($this->url())->assertForbidden();
    }

    public function test_unknown_extra_fields_are_rejected(): void
    {
        $this->actingAs($this->admin)->post($this->url(), [...$this->input(), 'published_by' => $this->admin->getKey()])->assertSessionHasErrors('workflow');
        $this->assertDatabaseCount('approval_versions', 0);
    }

    public function test_outer_configuration_rollback_removes_history_and_draft(): void
    {
        try {
            DB::transaction(function (): void {
                $this->draft();
                throw new \LogicException('Rollback');
            });
        } catch (\LogicException $exception) {
            $this->assertSame('Rollback', $exception->getMessage());
        }
        $this->assertDatabaseCount('approval_definitions', 0);
        $this->assertDatabaseCount('approval_configuration_events', 0);
    }

    /** @return array<string, mixed> */
    private function capturedRequest(): array
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Synthetic adapter screen fixtures use SQLite; real MySQL acceptance follows in 7.6.');
        }
        Schema::create('approval_engine_test_sources', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('maker_id');
            $t->unsignedBigInteger('editor_id');
            $t->unsignedInteger('revision');
            $t->string('days');
            $t->string('state');
        });
        Schema::create('approval_engine_test_effects', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('source_id');
            $t->unsignedBigInteger('request_id');
            $t->string('key_hash');
            $t->string('command_hash');
            $t->string('action');
            $t->unique(['company_id', 'request_id', 'key_hash']);
        });
        foreach (['view', 'create', 'approve', 'reject', 'cancel'] as $action) {
            Permission::findOrCreate('erp.leave-requests.'.$action, 'web');
        }
        $this->reviewer->givePermissionTo(['erp.approval-inbox.view', 'erp.leave-requests.view', 'erp.leave-requests.reject']);
        DB::table('approval_engine_test_sources')->insert(['id' => 1, 'company_id' => $this->company->getKey(), 'maker_id' => $this->admin->getKey(), 'editor_id' => $this->admin->getKey(), 'revision' => 1, 'days' => '2.00', 'state' => 'draft']);
        $version = $this->draft();
        $service = app(ApprovalWorkflowAdministration::class);
        $service->publish($this->admin, (int) $this->company->getKey(), (int) $version->getAttribute('definition_id'), (int) $version->getKey(), 1, $version->getAttribute('payload_hash'), 'Publish test policy');
        $service->toggle($this->admin, (int) $this->company->getKey(), (int) $version->getAttribute('definition_id'), 2, true, 'Enable test resolution');
        $this->app->instance(ApprovalAdapterRegistry::class, new ApprovalAdapterRegistry([new ApprovalEngineTestAdapter]));

        return app(ApprovalRequestEngine::class)->submit($this->admin, (int) $this->company->getKey(), 'hrm.leave_request', 1, 1, 'screen-submit-key-001');
    }

    public function test_assigned_inbox_and_detail_show_safe_fields(): void
    {
        $request = $this->capturedRequest();
        $this->actingAs($this->reviewer)->get($this->url('/erp/approvals'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/Approval/Inbox/Index')->has('rows', 1));
        $this->actingAs($this->reviewer)->get($this->url('/erp/approvals/'.$request['request_id']))->assertOk()->assertInertia(fn (Assert $page) => $page->component('ERP/Approval/Inbox/Show')->where('canApprove', true)->has('steps', 1)->missing('approval.policy_snapshot')->missing('events.0.evidence'));
    }

    public function test_http_decision_uses_engine_and_replays_without_native_duplicate(): void
    {
        $request = $this->capturedRequest();
        $path = $this->url('/erp/approvals/'.$request['request_id']);
        $data = ['revision' => 1, 'action' => 'approve', 'key' => 'screen-approve-key-001', 'reason' => null];
        $this->actingAs($this->reviewer)->post($path, $data)->assertSessionHasNoErrors();
        $this->actingAs($this->reviewer)->post($path, $data)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('approval_engine_test_effects', 2);
        $this->assertDatabaseHas('approval_requests', ['id' => $request['request_id'], 'state' => 'approved']);
    }

    public function test_unassigned_person_cannot_open_another_request_even_with_inbox_permission(): void
    {
        $request = $this->capturedRequest();
        $user = $this->staff();
        $user->givePermissionTo(['erp.approval-inbox.view', 'erp.leave-requests.view']);
        $this->actingAs($user)->get($this->url('/erp/approvals/'.$request['request_id']))->assertNotFound();
    }

    public function test_source_access_revocation_hides_inbox_rows_and_detail(): void
    {
        $request = $this->capturedRequest();
        $this->reviewer->revokePermissionTo('erp.leave-requests.view');
        $this->actingAs($this->reviewer)->get($this->url('/erp/approvals'))->assertOk()->assertInertia(fn (Assert $page) => $page->has('rows', 0));
        $this->actingAs($this->reviewer)->get($this->url('/erp/approvals/'.$request['request_id']))->assertForbidden();
    }
}
