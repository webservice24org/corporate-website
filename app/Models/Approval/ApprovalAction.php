<?php

declare(strict_types=1);

namespace App\Models\Approval;

final class ApprovalAction extends ApprovalRecord
{
    protected $table = 'approval_actions';

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'request_revision' => 'integer',
            'evidence' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }
}
