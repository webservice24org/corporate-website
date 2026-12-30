<?php

declare(strict_types=1);

namespace App\Services\ERP\Manufacturing;

use App\Services\ERP\Accounting\AccountingDecimal;
use Illuminate\Validation\ValidationException;

final class ProductionCost
{
    public function __construct(private readonly AccountingDecimal $decimal) {}

    /** Variant cost takes precedence, including explicit zero (which is rejected for production). */
    public function quote(mixed $quantity, mixed $productCost, mixed $variantCost = null): array
    {
        $quantity = $this->decimal->source($quantity);
        $cost = $variantCost ?? $productCost;
        if ($cost === null) {
            $this->fail('Configure the product making cost before creating a receipt.');
        }
        $cost = $this->decimal->source($cost);
        if (bccomp($quantity, '0', 4) <= 0 || bccomp($cost, '0', 4) <= 0) {
            $this->fail('Production quantity and configured making cost must be greater than zero.');
        }
        $total = $this->decimal->source(bcmul($quantity, $cost, 4));
        $amount = $this->decimal->roundedCost($total);
        if (bccomp($amount, '0', 2) <= 0) {
            $this->fail('The receipt value must be at least one minor currency unit.');
        }

        return ['quantity' => $quantity, 'unit_cost' => $cost, 'total_cost' => $total,
            'gl_amount' => $amount, 'cost_source' => $variantCost !== null ? 'variant' : 'product'];
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['production_cost' => $message]);
    }
}
