<?php

declare(strict_types=1);

namespace App\Models\Approval;

final class ApprovalVersion extends ApprovalRecord
{
    protected $table = 'approval_versions';

    protected $attributes = ['state' => 'draft'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'effective_from' => 'immutable_date',
            'effective_until' => 'immutable_date',
            'conditions' => 'array',
            'policy_snapshot' => 'array',
            'published_at' => 'immutable_datetime',
        ];
    }
}
