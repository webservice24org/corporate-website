<?php

declare(strict_types=1);

namespace App\Models\Approval;

final class ApprovalActiveClaim extends ApprovalRecord
{
    protected $table = 'approval_active_claims';

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'claimed_at' => 'immutable_datetime',
        ];
    }
}
