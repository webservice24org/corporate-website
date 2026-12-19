<?php

declare(strict_types=1);

namespace App\Services\ERP\Approval;

use App\Models\User;

interface ApprovalReasonAwareSourceAdapter extends ApprovalSourceAdapter
{
    public function applyWithReason(User $actor, ApprovalSourceSnapshot $source, string $action, int $requestId, string $keyHash, string $commandHash, ?string $reason): void;
}
