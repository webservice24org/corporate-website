<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class LeaveDecisionEvent extends Model
{
    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['state_revision' => 'integer', 'occurred_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        self::updating(static function (): void {
            throw new LogicException('Leave decision evidence is append-only.');
        });
        self::deleting(static function (): void {
            throw new LogicException('Leave decision evidence is append-only.');
        });
    }
}
