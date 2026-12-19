<?php

declare(strict_types=1);

namespace App\Models\Approval;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class ApprovalConfigurationEvent extends Model
{
    protected $table = 'approval_configuration_events';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['revision' => 'integer', 'payload' => 'array', 'occurred_at' => 'immutable_datetime'];
    }

    protected static function booted(): void
    {
        self::updating(static function (): void {
            throw new LogicException('Configuration history is append-only.');
        });
        self::deleting(static function (): void {
            throw new LogicException('Configuration history is append-only.');
        });
    }
}
