<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class WebsiteOrder extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'price_visible' => 'boolean',
        'quantity' => 'decimal:4',
        'unit_price' => 'decimal:2',
        'subtotal' => 'decimal:2',
    ];

    public function receipt(): array
    {
        $sale = $this->getAttributes()['sale_status'] ?? null;
        $quote = $this->getAttributes()['quote_status'] ?? null;
        $status = match (true) {
            in_array($sale, ['confirmed', 'partially_delivered', 'delivered', 'closed', 'cancelled'], true) => $sale,
            $sale === 'rejected' => 'declined',
            $quote === 'accepted' => 'accepted',
            $quote === 'sent' => 'sent',
            $quote === 'expired' => 'expired',
            in_array($quote, ['rejected', 'cancelled'], true) => 'declined',
            default => $this->status,
        };

        return [
            'status' => $status,
            ...$this->only(['reference', 'buyer_type', 'buyer_name', 'product_name', 'variant_name',
                'unit_name', 'recipient', 'phone', 'address', 'upazila_name', 'district_name', 'division_name', 'notes']),
            'quantity' => rtrim(rtrim($this->quantity, '0'), '.'),
            'placed' => $this->created_at->timezone('Asia/Dhaka')->format('d M Y, g:i a'),
            'subtotal' => $this->price_visible ? $this->currency_code.' '.$this->subtotal : null,
        ];
    }
}
