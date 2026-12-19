<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\Approval\ApprovalDefinition;
use App\Models\Approval\ApprovalVersion;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Read-only preview for trusted adapter facts; never approval or source-write authority. */
final class ApprovalWorkflowResolver
{
    public function __construct(private readonly ApprovalWorkflowAccess $access, private readonly ApprovalWorkflowPolicy $policy, private readonly ApprovalWorkflowPublication $publication, private readonly ApprovalPayload $payload) {}

    /** @param array<string, mixed> $facts
     * @return array<string, mixed>
     */
    public function resolve(User $actor, int $companyId, string $sourceType, string $businessDate, array $facts): array
    {
        return $this->resolveAuthorized($actor, $companyId, $sourceType, $businessDate, $facts, 'erp.approval-workflows.view');
    }

    /** Internal submission use: adapter-derived facts, never an HTTP request body.
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    public function resolveForLeaveSubmission(User $actor, int $companyId, string $businessDate, array $facts): array
    {
        return $this->resolveAuthorized($actor, $companyId, ApprovalWorkflowPolicy::SOURCE, $businessDate, $facts, 'erp.leave-requests.create');
    }

    /** @param array<string, mixed> $facts
     * @return array<string, mixed>
     */
    private function resolveAuthorized(User $actor, int $companyId, string $sourceType, string $businessDate, array $facts, string $permission): array
    {
        $this->access->authorize($actor, $companyId, $permission);
        if ($sourceType !== ApprovalWorkflowPolicy::SOURCE) {
            $this->policy->fail('Unknown approval adapter contract.');
        }
        $date = $this->policy->day($businessDate);
        $required = ['total_days', 'department_id', 'maker_id', 'last_editor_id', 'employee_user_id'];
        if (array_diff(array_keys($facts), $required) !== [] || array_diff($required, array_keys($facts)) !== []) {
            $this->policy->fail('Use only the required server-derived leave facts.');
        }
        $days = $this->policy->days($facts['total_days']);
        if ($days === 0) {
            $this->policy->fail('A leave request must have positive days.');
        }
        foreach (['maker_id', 'last_editor_id'] as $field) {
            if (! is_int($facts[$field]) || $facts[$field] < 1) {
                $this->policy->fail('Known maker and last content editor are required.');
            }
        }
        foreach (['department_id', 'employee_user_id'] as $field) {
            if ($facts[$field] !== null && (! is_int($facts[$field]) || $facts[$field] < 1)) {
                $this->policy->fail('Use a positive identifier or explicit null.');
            }
        }
        if ($facts['department_id'] !== null && ! Department::query()->where('company_id', $companyId)->whereKey($facts['department_id'])->exists()) {
            $this->policy->fail('Department is outside this company.');
        }

        return DB::transaction(function () use ($actor, $companyId, $sourceType, $date, $facts, $days, $permission): array {
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            $this->access->authorize($actor, $companyId, $permission);
            $definitions = ApprovalDefinition::query()->where('company_id', $companyId)->where('source_type', $sourceType)->where('enabled', true)->select('id');
            $versions = ApprovalVersion::query()->where('company_id', $companyId)->whereIn('definition_id', $definitions)->where('state', 'published')
                ->whereDate('effective_from', '<=', $date)->where(function ($query) use ($date): void {
                    $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date);
                })->orderBy('id')->limit(101)->get();
            if ($versions->count() > 100) {
                $this->policy->fail('Too many candidate versions. Review workflow configuration.');
            }
            $matches = [];
            foreach ($versions as $version) {
                $snapshot = $this->publication->verified($version);
                $conditions = $snapshot['conditions'];
                if ($days < $this->policy->days($conditions['min_days']) || $days > $this->policy->days($conditions['max_days'])) {
                    continue;
                }
                if ($conditions['department_ids'] !== [] && ! in_array($facts['department_id'], $conditions['department_ids'], true)) {
                    continue;
                }
                $matches[] = $snapshot;
            }
            if (count($matches) !== 1) {
                $this->policy->fail($matches === [] ? 'No published workflow matches these facts.' : 'More than one published workflow matches. Resolve the ambiguity.');
            }
            $snapshot = $matches[0];
            $resolved = [];
            $excluded = [$facts['maker_id'], $facts['last_editor_id'], $facts['employee_user_id']];
            foreach ($snapshot['steps'] as $step) {
                $eligible = [];
                foreach ($step['user_ids'] as $userId) {
                    if (! in_array($userId, $excluded, true) && $this->access->eligible($userId, $companyId, $step['permission'])) {
                        $eligible[] = $userId;
                    }
                }
                if ($eligible === []) {
                    $this->policy->fail('A review step has no independent eligible reviewer. Update configuration; no automatic substitution is allowed.');
                }
                $resolved[] = ['sequence' => $step['sequence'], 'permission' => $step['permission'], 'user_ids' => $eligible];
            }
            $result = ['schema' => 'approval-resolution-preview.v1', 'company_id' => $companyId, 'source_type' => $sourceType, 'business_date' => $date, 'facts' => $facts, 'policy_snapshot' => $snapshot, 'policy_hash' => $this->payload->hash($snapshot), 'resolved_steps' => $resolved];

            return [...$result, 'resolution_hash' => $this->payload->hash($result), 'authority' => 'preview_only'];
        });
    }
}
