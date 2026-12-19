<?php

declare(strict_types=1);

namespace Tests\Support\ERP;

use App\Models\User;
use App\Services\ERP\Approval\ApprovalSourceAdapter;
use App\Services\ERP\Approval\ApprovalSourceSnapshot;
use App\Services\ERP\Approval\ApprovalWorkflowAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Test-only transactional source, never registered in production. */
final class ApprovalEngineTestAdapter implements ApprovalSourceAdapter
{
    public bool $failApply = false;

    public function key(): string
    {
        return 'hrm.leave_request';
    }

    public function authorize(User $actor, int $companyId, int $sourceId, string $action): void
    {
        $permission = match ($action) {
            'submit' => 'create', 'approve' => 'approve', 'reject', 'return' => 'reject', 'cancel' => 'cancel', default => 'view',
        };
        app(ApprovalWorkflowAccess::class)->authorize($actor, $companyId, 'erp.leave-requests.'.$permission);
        DB::table('approval_engine_test_sources')->where('company_id', $companyId)->where('id', $sourceId)->firstOrFail();
    }

    public function lock(User $actor, int $companyId, int $sourceId): ApprovalSourceSnapshot
    {
        $row = DB::table('approval_engine_test_sources')->where('company_id', $companyId)->where('id', $sourceId)->lockForUpdate()->firstOrFail();

        return new ApprovalSourceSnapshot($companyId, $this->key(), $sourceId, (int) $row->revision, '2026-10-29', (int) $row->maker_id, (int) $row->editor_id, ['days' => $row->days], ['total_days' => $row->days, 'department_id' => null, 'maker_id' => (int) $row->maker_id, 'last_editor_id' => (int) $row->editor_id, 'employee_user_id' => null]);
    }

    public function assertAction(User $actor, ApprovalSourceSnapshot $source, string $action): void
    {
        $state = DB::table('approval_engine_test_sources')->where('id', $source->sourceId)->value('state');
        $allowed = $action === 'submit' ? ['draft', 'returned', 'rejected'] : ['pending'];
        if (! in_array($state, $allowed, true)) {
            throw ValidationException::withMessages(['source' => 'Invalid native transition.']);
        }
    }

    public function apply(User $actor, ApprovalSourceSnapshot $source, string $action, int $requestId, string $keyHash, string $commandHash): void
    {
        $state = match ($action) {
            'submit' => 'pending', 'approve' => 'approved', 'reject' => 'rejected', 'return' => 'returned', 'cancel' => 'cancelled',
            default => throw new \LogicException('Unexpected native action.'),
        };
        DB::table('approval_engine_test_sources')->where('id', $source->sourceId)->update(['state' => $state]);
        DB::table('approval_engine_test_effects')->insert(['company_id' => $source->companyId, 'source_id' => $source->sourceId, 'request_id' => $requestId, 'key_hash' => $keyHash, 'command_hash' => $commandHash, 'action' => $action]);
        if ($this->failApply) {
            throw new \LogicException('Native failure probe');
        }
    }

    public function verifyReplay(User $actor, int $companyId, int $sourceId, array $result): void
    {
        $rows = DB::table('approval_engine_test_effects')->where('company_id', $companyId)->where('source_id', $sourceId)->where('request_id', $result['request_id'])->where('key_hash', $result['command_key_hash'])->get();
        if ($result['native_action'] === null) {
            $valid = $rows->isEmpty();
        } else {
            $row = $rows->first();
            $valid = $rows->count() === 1 && $row !== null && $row->action === $result['native_action'] && $row->command_hash === $result['command_hash'];
        }
        if (! $valid) {
            throw ValidationException::withMessages(['history' => 'Native evidence is incomplete.']);
        }
    }
}
