<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\Approval\ApprovalDefinition;
use App\Models\Approval\ApprovalVersion;
use App\Models\Approval\ApprovalVersionStep;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ApprovalWorkflowPublication
{
    public function __construct(private readonly ApprovalWorkflowAccess $access, private readonly ApprovalWorkflowPolicy $policy, private readonly ApprovalPayload $payload) {}

    public function fingerprint(User $actor, int $companyId, int $versionId): string
    {
        $this->access->authorize($actor, $companyId, 'erp.approval-workflows.view');
        $row = ApprovalVersion::query()->where('company_id', $companyId)->findOrFail($versionId);

        return $this->payload->hash($this->snapshot($row));
    }

    public function publish(User $actor, int $companyId, int $versionId, string $expectedHash): ApprovalVersion
    {
        $this->access->authorize($actor, $companyId, 'erp.approval-workflows.publish');

        return DB::transaction(function () use ($actor, $companyId, $versionId, $expectedHash): ApprovalVersion {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $this->access->authorize($actor, $companyId, 'erp.approval-workflows.publish');
            $row = ApprovalVersion::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($versionId);
            ApprovalDefinition::query()->where('company_id', $companyId)->whereKey($row->getAttribute('definition_id'))->lockForUpdate()->firstOrFail();
            ApprovalVersionStep::query()->where('company_id', $companyId)->where('version_id', $versionId)->orderBy('sequence')->lockForUpdate()->get();
            $snapshot = $this->snapshot($row);
            $hash = $this->payload->hash($snapshot);
            if (! hash_equals($hash, $expectedHash)) {
                $this->policy->fail('The workflow draft changed. Review it again before publishing.');
            }
            if ($row->getAttribute('state') === 'published') {
                $this->verified($row);

                return $row;
            }
            $existing = ApprovalVersion::query()->where('company_id', $companyId)->where('state', 'published')->whereKeyNot($versionId)->orderBy('id')->limit(1001)->get();
            if ($existing->count() > 1000) {
                $this->policy->fail('Workflow history needs a bounded archival/index strategy before further publication.');
            }
            foreach ($existing as $other) {
                $otherSnapshot = $this->verified($other);
                if ($otherSnapshot['source_type'] !== $snapshot['source_type']) {
                    continue;
                }
                $dateOverlap = $snapshot['effective_from'] <= ($otherSnapshot['effective_until'] ?? '9999-12-31')
                    && $otherSnapshot['effective_from'] <= ($snapshot['effective_until'] ?? '9999-12-31');
                if ($dateOverlap && $this->policy->overlaps($snapshot['conditions'], $otherSnapshot['conditions'])) {
                    $this->policy->fail('Published workflow conditions overlap in this company. Choose non-overlapping dates or conditions.');
                }
            }
            foreach ($snapshot['steps'] as $step) {
                foreach ($step['user_ids'] as $userId) {
                    if (! $this->access->eligible($userId, $companyId, $step['permission'])) {
                        $this->policy->fail('Every configured reviewer must currently be an active company employee with the required permission.');
                    }
                }
            }
            $row->fill(['state' => 'published', 'payload_hash' => $hash, 'published_by' => $actor->getKey(), 'published_at' => now()])->save();

            return $row->refresh();
        });
    }

    /** Internal evidence reader. Callers must authorize company/source access first.
     * @return array{schema: string, company_id: int, definition_id: int, definition_code: string, source_type: string, version_id: int, version_number: int, effective_from: string, effective_until: string|null, conditions: array{min_days: string, max_days: string, department_ids: list<int>}, policy: array{mode: string, exclude_employee: bool}, steps: list<array{sequence: int, name: string, permission: string, user_ids: list<int>, exclude_maker: bool, exclude_last_editor: bool}>}
     */
    public function verified(ApprovalVersion $row): array
    {
        if ($row->getAttribute('state') !== 'published' || $row->getAttribute('published_by') === null || $row->getAttribute('published_at') === null) {
            $this->policy->fail('Published workflow evidence is missing.');
        }
        $snapshot = $this->snapshot($row);
        if (! hash_equals($this->payload->hash($snapshot), (string) $row->getAttribute('payload_hash'))) {
            $this->policy->fail('Published workflow evidence changed. No review authority can be resolved.');
        }

        return $snapshot;
    }

    /** @return array{schema: string, company_id: int, definition_id: int, definition_code: string, source_type: string, version_id: int, version_number: int, effective_from: string, effective_until: string|null, conditions: array{min_days: string, max_days: string, department_ids: list<int>}, policy: array{mode: string, exclude_employee: bool}, steps: list<array{sequence: int, name: string, permission: string, user_ids: list<int>, exclude_maker: bool, exclude_last_editor: bool}>} */
    private function snapshot(ApprovalVersion $row): array
    {
        $company = (int) $row->getAttribute('company_id');
        $definition = ApprovalDefinition::query()->where('company_id', $company)->findOrFail($row->getAttribute('definition_id'));
        if ($definition->getAttribute('source_type') !== ApprovalWorkflowPolicy::SOURCE) {
            $this->policy->fail('Only the leave adapter contract is registered in this milestone.');
        }
        $conditions = $row->getAttribute('conditions');
        $policy = $row->getAttribute('policy_snapshot');
        if (! is_array($conditions) || ! is_array($policy) || count($policy) !== 2 || ($policy['mode'] ?? null) !== 'sequential' || ($policy['exclude_employee'] ?? null) !== true) {
            $this->policy->fail('Use sequential review with employee independence enabled.');
        }
        $conditions = $this->policy->conditions($conditions, $company);
        $from = $row->getAttribute('effective_from');
        $until = $row->getAttribute('effective_until');
        if (! $from instanceof \DateTimeInterface || ($until !== null && ! $until instanceof \DateTimeInterface)) {
            $this->policy->fail('Workflow effective dates are missing or invalid.');
        }
        $from = $this->policy->day($from->format('Y-m-d'));
        $until = $until === null ? null : $this->policy->day($until->format('Y-m-d'));
        if ($until !== null && $until < $from) {
            $this->policy->fail('Effective dates are reversed.');
        }
        $rows = ApprovalVersionStep::query()->where('company_id', $company)->where('version_id', $row->getKey())->orderBy('sequence')->get();
        if ($rows->isEmpty() || $rows->count() > 10) {
            $this->policy->fail('Use between one and ten sequential steps.');
        }
        $steps = [];
        foreach ($rows as $index => $step) {
            $approvers = $step->getAttribute('approver_policy');
            $name = trim((string) $step->getAttribute('name'));
            if ((int) $step->getAttribute('sequence') !== $index + 1 || $name === '' || $step->getAttribute('permission') !== 'erp.leave-requests.approve'
                || $step->getAttribute('exclude_maker') !== true || $step->getAttribute('exclude_last_editor') !== true
                || ! is_array($approvers) || array_keys($approvers) !== ['user_ids']) {
                $this->policy->fail('Invalid step sequence, permission, independent-review rule or reviewer schema.');
            }
            $steps[] = ['sequence' => $index + 1, 'name' => $name, 'permission' => 'erp.leave-requests.approve', 'user_ids' => $this->policy->ids($approvers['user_ids']), 'exclude_maker' => true, 'exclude_last_editor' => true];
        }

        return ['schema' => 'approval-policy.v1', 'company_id' => $company, 'definition_id' => (int) $definition->getKey(), 'definition_code' => (string) $definition->getAttribute('code'), 'source_type' => ApprovalWorkflowPolicy::SOURCE, 'version_id' => (int) $row->getKey(), 'version_number' => (int) $row->getAttribute('version_number'), 'effective_from' => $from, 'effective_until' => $until, 'conditions' => $conditions, 'policy' => ['mode' => 'sequential', 'exclude_employee' => true], 'steps' => $steps];
    }
}
