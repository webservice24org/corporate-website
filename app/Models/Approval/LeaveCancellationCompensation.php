<?php

declare(strict_types=1);

namespace App\Models\Approval;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class LeaveCancellationCompensation extends Model
{
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $table = 'leave_cancellation_compensations';

    protected function casts(): array
    {
        return ['balance_evidence' => 'array', 'attendance_evidence' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new LogicException('Cancellation compensation evidence is append only.'); });
        static::deleting(static function (): void {
            throw new LogicException('Cancellation compensation evidence is append only.'); });
    }
}
