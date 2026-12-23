<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PartnerCertificate extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return [
            'design' => 'array', 'revision' => 'integer',
            'valid_from' => 'date:Y-m-d', 'valid_until' => 'date:Y-m-d',
            'confirmed_at' => 'datetime', 'revoked_at' => 'datetime',
        ];
    }
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
    public function partnerId(): int
    {
        return (int) ($this->partner_type === 'depot' ? $this->depot_id : $this->dealer_id);
    }
}
