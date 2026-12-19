<?php

declare(strict_types=1);

namespace App\Models\Approval;

final class ApprovalRequest extends ApprovalRecord
{
    protected $table = 'approval_requests';

    protected $attributes = ['state' => 'pending', 'revision' => 1];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'submission_cycle' => 'integer',
            'source_revision' => 'integer',
            'policy_snapshot' => 'array',
            'revision' => 'integer',
            'submitted_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }
}
