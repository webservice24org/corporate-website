<?php

declare(strict_types=1);

namespace App\Services\Inventory;

/** Resolve catalog amounts only. Never recompute posted invoice/stock costs. */
final class ProductPricing
{
    public const SALES_COLUMNS = ['selling_price', 'depot_price', 'dealer_price', 'retail_seller_price'];
    public const TIERS = ['depot', 'dealer', 'retail-seller', 'general-customer'];

    private const TIER_FIELDS = [
        'depot' => 'depot_price',
        'dealer' => 'dealer_price',
        'retail-seller' => 'retail_seller_price',
    ];

    /** The existing selling_price is the customer/MRP price; no duplicated column. */
    public static function sale(array $product, ?array $variant, string $tier): string
    {
        if (! in_array($tier, self::TIERS, true)) {
            throw new \InvalidArgumentException('Unknown price tier.');
        }
        $maximum = (string) ($variant['selling_price'] ?? $product['selling_price']);
        $field = self::TIER_FIELDS[$tier] ?? null;
        $amount = $field === null ? $maximum : (string) ($variant[$field] ?? $product[$field] ?? $maximum);

        // Cap inherited tier values at the specific variant MRP. Explicit tier
        // prices are also validated on save. No override of historical documents.
        return bcadd(bccomp($amount, $maximum, 2) > 0 ? $maximum : $amount, '0', 2);
    }

    /** For company-scoped ERP sales options only, not public/website DTOs. */
    public static function sales(array $product, ?array $variant = null): array
    {
        $prices = [];
        foreach (self::TIERS as $tier) {
            $prices[$tier] = self::sale($product, $variant, $tier);
        }

        return $prices;
    }

    /** Reject explicitly entered wholesale prices above the corresponding MRP. */
    public static function maximumErrors(array $product, array $variants): array
    {
        $errors = [];
        foreach (self::TIER_FIELDS as $field) {
            if (isset($product[$field]) && bccomp((string) $product[$field], (string) $product['selling_price'], 2) > 0) {
                $errors[$field] = 'This price cannot exceed the customer maximum selling price.';
            }
        }
        foreach ($variants as $index => $variant) {
            $maximum = (string) ($variant['selling_price'] ?? $product['selling_price']);
            foreach (self::TIER_FIELDS as $field) {
                if (isset($variant[$field]) && bccomp((string) $variant[$field], $maximum, 2) > 0) {
                    $errors["variants.{$index}.{$field}"] = 'This price cannot exceed the variant customer maximum selling price.';
                }
            }
        }
        return $errors;
    }
}
