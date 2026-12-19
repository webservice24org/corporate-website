<?php

declare(strict_types=1);

namespace App\Models\Approval;

final class ApprovalAssignment extends ApprovalRecord
{
    protected $table = 'approval_assignments';

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'assigned_at' => 'immutable_datetime',
        ];
    }
}
