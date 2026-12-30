<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ProductionReceipt extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'unit_cost' => 'decimal:4', 'total_cost' => 'decimal:4',
            'gl_amount' => 'decimal:2', 'document_date' => 'date:Y-m-d', 'posted_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function (self $receipt): void {
            if ($receipt->getOriginal('status') !== 'draft') {
                throw new \LogicException('Final production receipts are immutable.');
            }
        });
        static::deleting(function (): never {
            throw new \LogicException('Production receipts cannot be deleted; cancel an unused draft.');
        });
    }

    public function product(): BelongsTo { return $this->belongsTo(Product::class)->withTrashed(); }
    public function variant(): BelongsTo { return $this->belongsTo(ProductVariant::class, 'product_variant_id'); }
    public function warehouse(): BelongsTo { return $this->belongsTo(Warehouse::class)->withTrashed(); }
    public function company(): BelongsTo { return $this->belongsTo(Company::class); }
    public function unit(): BelongsTo { return $this->belongsTo(Unit::class); }
}
