<?php

declare(strict_types=1);

namespace App\Models\Approval;

final class ApprovalDefinition extends ApprovalRecord
{
    protected $table = 'approval_definitions';

    protected $attributes = ['enabled' => false, 'revision' => 1];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'revision' => 'integer',
        ];
    }
}
