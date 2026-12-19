<?php

declare(strict_types=1);

namespace App\Models\Approval;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class LeaveCancellationRequest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'source_snapshot' => 'array', 'reviewer_snapshot' => 'array'];
    }

    protected static function booted(): void
    {
        static::saving(static function (self $row): void {
            if (! in_array($row->getAttribute('state'), ['draft', 'pending', 'approved', 'rejected', 'withdrawn', 'posted'], true) || (int) $row->getAttribute('revision') < 1) {
                throw new LogicException('Invalid cancellation review/application state.');
            }
            if ($row->exists && array_diff(array_keys($row->getDirty()), ['state', 'revision', 'updated_at']) !== []) {
                throw new LogicException('Cancellation bindings and original justification are immutable. Withdraw and create a new request.');
            }
        });
        static::deleting(static function (): void { throw new LogicException('Retain cancellation review evidence.'); });
    }
}
