<?php

declare(strict_types=1);

namespace App\Models\Approval;

final class ApprovalVersionStep extends ApprovalRecord
{
    protected $table = 'approval_version_steps';

    protected $attributes = ['exclude_maker' => true, 'exclude_last_editor' => true];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'approver_policy' => 'array',
            'exclude_maker' => 'boolean',
            'exclude_last_editor' => 'boolean',
        ];
    }
}
