<?php

declare(strict_types=1);

namespace App\Models\Approval;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class ApprovalLeavePilot extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'binding_snapshot' => 'array'];
    }

    protected static function booted(): void
    {
        self::saving(static function (self $row): void {
            if ($row->getAttribute('source_type') !== 'hrm.leave_request'
                || ! in_array($row->getAttribute('state'), ['prepared', 'withdrawn'], true)
                || (int) $row->getAttribute('revision') < 1) {
                throw new LogicException('Only prepared or withdrawn leave pilots are supported. Activation is unavailable.');
            }
            if ($row->exists && ($row->isDirty('company_id') || $row->isDirty('source_type'))) {
                throw new LogicException('Leave pilot identity is immutable.');
            }
        });
        self::deleting(static function (): void {
            throw new LogicException('Withdraw the leave pilot; retain its evidence.');
        });
    }
}
