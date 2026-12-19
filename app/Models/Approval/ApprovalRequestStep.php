<?php

declare(strict_types=1);

namespace App\Models\Approval;

final class ApprovalRequestStep extends ApprovalRecord
{
    protected $table = 'approval_request_steps';

    protected $attributes = ['state' => 'waiting', 'revision' => 1];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'policy_snapshot' => 'array',
            'revision' => 'integer',
            'decided_at' => 'immutable_datetime',
        ];
    }
}
