<?php

declare(strict_types=1);

namespace App\Models\Approval;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class LeaveCancellationEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'result_snapshot' => 'array', 'occurred_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        self::updating(static function (): void {
            throw new LogicException('Cancellation review events are append only.');
        });
        self::deleting(static function (): void {
            throw new LogicException('Cancellation review events are append only.');
        });
    }
}
