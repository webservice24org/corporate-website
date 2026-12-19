<?php

declare(strict_types=1);

namespace App\Models\Approval;

final class ApprovalCommand extends ApprovalRecord
{
    protected $table = 'approval_commands';

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'result_snapshot' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }
}
