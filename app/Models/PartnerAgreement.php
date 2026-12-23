<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PartnerAgreement extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['parties'=>'array','content'=>'array','revision'=>'integer','effective_from'=>'date:Y-m-d','effective_until'=>'date:Y-m-d','published_at'=>'datetime'];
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
