<?php

declare(strict_types=1);

namespace App\Models\Approval;

use App\Services\ERP\Approval\ApprovalFoundationGuard;
use Illuminate\Database\Eloquent\Model;

/** Internal persistence records; future domain services must authorize all access. */
abstract class ApprovalRecord extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saving(static function (Model $row): void {
            app(ApprovalFoundationGuard::class)->saving($row);
        });
        static::deleting(static function (Model $row): void {
            app(ApprovalFoundationGuard::class)->deleting($row);
        });
    }
}
