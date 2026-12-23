<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SalesOrder extends Model
{
    protected $table = 'sales_orders';

    // Internal foundation model. Later services whitelist request input explicitly.
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'document_date' => 'date:Y-m-d',
            'customer_snapshot' => 'array',
            'billing_address_snapshot' => 'array',
            'shipping_address_snapshot' => 'array',
            'terms_snapshot' => 'array',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'expected_delivery_date' => 'date:Y-m-d',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'closed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'credit_check_snapshot' => 'array',
        ];
    }

    /** Recorded at confirmation; older confirmed orders retain their legacy credit terms. */
    public function paymentMode(): ?string
    {
        if ($this->getAttribute('confirmed_at') === null) {
            return null;
        }
        $mode = ($this->getAttribute('credit_check_snapshot') ?? [])['payment_mode'] ?? null;
        if (in_array($mode, ['cash_on_delivery', 'credit', 'authorized_credit'], true)) {
            return $mode;
        }

        return $this->getAttribute('credit_override_by') !== null ? 'authorized_credit' : 'credit';
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function created_byActor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updated_byActor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function sales_quotation(): BelongsTo
    {
        return $this->belongsTo(SalesQuotation::class, 'sales_quotation_id');
    }

    public function approved_byActor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function credit_override_byActor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'credit_override_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class, 'sales_order_id');
    }
}
