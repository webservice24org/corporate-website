<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\User;

interface ApprovalSourceAdapter
{
    public function key(): string;

    /** Recheck native company/permission/read authority, even on replay. */
    public function authorize(User $actor, int $companyId, int $sourceId, string $action): void;

    /** Company lock is already held. Acquire native source/child locks consistently. */
    public function lock(User $actor, int $companyId, int $sourceId): ApprovalSourceSnapshot;

    /** Must reject any source state/content for which this new action is invalid. */
    public function assertAction(User $actor, ApprovalSourceSnapshot $source, string $action): void;

    /** Local DB effects only, same connection/transaction; no email/SMS/remote calls. */
    public function apply(User $actor, ApprovalSourceSnapshot $source, string $action, int $requestId, string $keyHash, string $commandHash): void;

    /** Verify original native evidence without recreating it, even after later decisions.
     * @param  array<string, mixed>  $result
     */
    public function verifyReplay(User $actor, int $companyId, int $sourceId, array $result): void;
}
