<?php

declare(strict_types=1);

namespace App\Models\Approval;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class ApprovalLeaveActivationEvent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'pilot_revision' => 'integer', 'binding_snapshot' => 'array', 'occurred_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        self::updating(static function (): void {
            throw new LogicException('Leave activation evidence is append only.');
        });
        self::deleting(static function (): void {
            throw new LogicException('Leave activation evidence is append only.');
        });
    }
}
