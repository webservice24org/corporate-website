<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\Approval\ApprovalDefinition;
use App\Models\Approval\ApprovalVersion;
use App\Models\Approval\ApprovalVersionStep;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ApprovalWorkflowAdministration
{
    public function __construct(private readonly ApprovalWorkflowAccess $access, private readonly ApprovalWorkflowPolicy $policy, private readonly ApprovalWorkflowPublication $publication, private readonly ApprovalConfigurationHistory $history) {}

    /** @param array<string, mixed> $input */
    public function save(User $actor, int $companyId, array $input, ?int $definitionId = null): ApprovalVersion
    {
        $this->authorize($actor, $companyId, 'manage');
        $allowed = ['code', 'name', 'enabled', 'revision', 'version_id', 'effective_from', 'effective_until', 'min_days', 'max_days', 'department_ids', 'steps', 'reason'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            $this->policy->fail('Unexpected workflow fields.');
        }
        $data = Validator::make($input, [
            'code' => ['required', 'string', 'regex:/\A[a-z][a-z0-9_.-]{0,63}\z/'],
            'name' => ['required', 'string', 'max:160'],
            'enabled' => ['required', 'boolean'],
            'revision' => [$definitionId === null ? 'nullable' : 'required', 'integer', 'min:1'],
            'version_id' => ['nullable', 'integer', 'min:1'],
            'effective_from' => ['required', 'string'],
            'effective_until' => ['nullable', 'string'],
            'min_days' => ['required', 'string'],
            'max_days' => ['required', 'string'],
            'department_ids' => ['present', 'array', 'max:100'],
            'steps' => ['required', 'array', 'min:1', 'max:10'],
            'steps.*.name' => ['required', 'string', 'max:160'],
            'steps.*.user_ids' => ['required', 'array', 'min:1', 'max:100'],
            'reason' => ['required', 'string', 'max:2000'],
        ])->validate();
        $from = $this->policy->day($data['effective_from']);
        $until = empty($data['effective_until']) ? null : $this->policy->day($data['effective_until']);
        if ($until !== null && $until < $from) {
            $this->policy->fail('Effective dates are reversed.');
        }
        $conditions = $this->policy->conditions(['min_days' => $data['min_days'], 'max_days' => $data['max_days'], 'department_ids' => $data['department_ids']], $companyId);
        if (! array_is_list($data['steps'])) {
            $this->policy->fail('Steps must be an ordered list.');
        }
        $steps = [];
        foreach ($data['steps'] as $step) {
            if (! is_array($step) || array_diff(array_keys($step), ['name', 'user_ids']) !== []) {
                $this->policy->fail('Unexpected step fields.');
            }
            $steps[] = ['name' => trim($step['name']), 'user_ids' => $this->policy->ids($step['user_ids'])];
        }

        return DB::transaction(function () use ($actor, $companyId, $definitionId, $data, $from, $until, $conditions, $steps): ApprovalVersion {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $companyId, 'manage');
            if ($definitionId === null) {
                if (! empty($data['version_id']) || ApprovalDefinition::query()->where('company_id', $companyId)->where('code', $data['code'])->exists()) {
                    $this->policy->fail('The workflow code already exists or a new definition supplied an existing version.');
                }
                $definition = ApprovalDefinition::query()->create(['company_id' => $companyId, 'code' => $data['code'], 'name' => trim($data['name']), 'source_type' => ApprovalWorkflowPolicy::SOURCE, 'enabled' => (bool) $data['enabled'], 'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey()]);
            } else {
                $definition = ApprovalDefinition::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($definitionId);
                $this->history->verify($definition);
                if ((int) $definition->getAttribute('revision') !== (int) $data['revision'] || $definition->getAttribute('code') !== $data['code']) {
                    $this->policy->fail('Workflow changed or its immutable code was altered. Reload.');
                }
                $definition->fill(['name' => trim($data['name']), 'enabled' => (bool) $data['enabled'], 'revision' => (int) $data['revision'] + 1, 'updated_by' => $actor->getKey()])->save();
            }
            if (! empty($data['version_id'])) {
                $version = ApprovalVersion::query()->where('company_id', $companyId)->where('definition_id', $definition->getKey())->where('state', 'draft')->lockForUpdate()->findOrFail((int) $data['version_id']);
                ApprovalVersionStep::query()->where('company_id', $companyId)->where('version_id', $version->getKey())->delete();
            } else {
                if (ApprovalVersion::query()->where('company_id', $companyId)->where('definition_id', $definition->getKey())->count() >= 100) {
                    $this->policy->fail('This definition needs paginated version management before adding more versions.');
                }
                $number = (int) ApprovalVersion::query()->where('company_id', $companyId)->where('definition_id', $definition->getKey())->max('version_number') + 1;
                $version = new ApprovalVersion(['company_id' => $companyId, 'definition_id' => $definition->getKey(), 'version_number' => $number, 'created_by' => $actor->getKey()]);
            }
            $version->fill(['effective_from' => $from, 'effective_until' => $until, 'conditions' => $conditions, 'policy_snapshot' => ['mode' => 'sequential', 'exclude_employee' => true], 'payload_hash' => str_repeat('0', 64)])->save();
            foreach ($steps as $index => $step) {
                ApprovalVersionStep::query()->create(['company_id' => $companyId, 'version_id' => $version->getKey(), 'sequence' => $index + 1, 'name' => $step['name'], 'permission' => 'erp.leave-requests.approve', 'approver_policy' => ['user_ids' => $step['user_ids']]]);
            }
            $hash = $this->publication->fingerprint($actor, $companyId, (int) $version->getKey());
            $version->fill(['payload_hash' => $hash])->save();
            $this->history->record($actor, $definition, $definitionId === null ? 'create' : 'save_draft', trim($data['reason']), (int) $version->getKey(), $hash);
            $this->history->verify($definition);

            return $version->refresh();
        });
    }

    public function publish(User $actor, int $companyId, int $definitionId, int $versionId, int $revision, string $hash, string $reason): void
    {
        $this->authorize($actor, $companyId, 'publish');
        if (trim($reason) === '' || mb_strlen($reason) > 2000) {
            $this->policy->fail('A publication reason is required.');
        }
        DB::transaction(function () use ($actor, $companyId, $definitionId, $versionId, $revision, $hash, $reason): void {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $companyId, 'publish');
            $definition = ApprovalDefinition::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($definitionId);
            $this->history->verify($definition);
            $version = ApprovalVersion::query()->where('company_id', $companyId)->where('definition_id', $definitionId)->findOrFail($versionId);
            if ($version->getAttribute('state') === 'published') {
                $this->publication->publish($actor, $companyId, $versionId, $hash);

                return;
            }
            if ((int) $definition->getAttribute('revision') !== $revision) {
                $this->policy->fail('Workflow changed. Review publication again.');
            }
            $this->publication->publish($actor, $companyId, $versionId, $hash);
            $definition->fill(['revision' => $revision + 1, 'updated_by' => $actor->getKey()])->save();
            $this->history->record($actor, $definition, 'publish', trim($reason), $versionId, $hash);
        });
    }

    public function toggle(User $actor, int $companyId, int $definitionId, int $revision, bool $enabled, string $reason): void
    {
        $this->authorize($actor, $companyId, 'manage');
        if (trim($reason) === '' || mb_strlen($reason) > 2000) {
            $this->policy->fail('A change reason is required.');
        }
        DB::transaction(function () use ($actor, $companyId, $definitionId, $revision, $enabled, $reason): void {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $this->authorize($actor, $companyId, 'manage');
            $definition = ApprovalDefinition::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($definitionId);
            $this->history->verify($definition);
            if ((int) $definition->getAttribute('revision') !== $revision) {
                $this->policy->fail('Workflow revision changed.');
            }
            $definition->fill(['enabled' => $enabled, 'revision' => $revision + 1, 'updated_by' => $actor->getKey()])->save();
            $this->history->record($actor, $definition, $enabled ? 'enable' : 'disable', trim($reason), null, null);
        });
    }

    private function authorize(User $actor, int $companyId, string $action): void
    {
        $this->access->authorize($actor, $companyId, 'erp.approval-workflows.view');
        $this->access->authorize($actor, $companyId, 'erp.approval-workflows.'.$action);
    }
}
