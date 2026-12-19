<?php

declare(strict_types=1);

namespace App\Models\Approval;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class ApprovalLeaveEffect extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        self::updating(static function (): void {
            throw new LogicException('Native/shared leave links are append only.');
        });
        self::deleting(static function (): void {
            throw new LogicException('Native/shared leave links are append only.');
        });
    }
}
