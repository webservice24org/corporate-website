<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PartnerCertificateTemplate extends Model
{
    protected $guarded = ['id'];
    protected function casts(): array
    {
        return ['design' => 'array', 'revision' => 'integer'];
    }
}
