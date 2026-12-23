<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PartnerAgreementTemplate extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['content'=>'array','revision'=>'integer'];
    }
}
