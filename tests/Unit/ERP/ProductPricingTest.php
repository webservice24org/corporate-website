<?php

declare(strict_types=1);

namespace Tests\Unit\ERP;

use App\Services\ERP\Sales\SalesQuotationMath;
use App\Services\Inventory\ProductPricing;
use PHPUnit\Framework\TestCase;

final class ProductPricingTest extends TestCase
{
    private function product(): array
    {
        return ['selling_price' => '250.00', 'depot_price' => '120.00', 'dealer_price' => '150.00',
            'retail_seller_price' => '190.00', 'cost_price' => '50.00'];
    }

    public function test_prices_for_all_four_buyer_types(): void
    {
        $this->assertSame([
            'depot' => '120.00', 'dealer' => '150.00', 'retail-seller' => '190.00',
            'general-customer' => '250.00',
        ], ProductPricing::sales($this->product()));
    }

    public function test_legacy_price_is_preserved_when_new_tiers_are_unset(): void
    {
        foreach (ProductPricing::TIERS as $tier) {
            $this->assertSame('250.00', ProductPricing::sale(['selling_price' => '250'], null, $tier));
        }
    }

    public function test_variant_overrides_and_inherits_with_variant_maximum(): void
    {
        $variant = ['selling_price' => '140.00', 'depot_price' => '100.00', 'dealer_price' => null];
        $this->assertSame('100.00', ProductPricing::sale($this->product(), $variant, 'depot'));
        $this->assertSame('140.00', ProductPricing::sale($this->product(), $variant, 'dealer'));
        $this->assertSame('140.00', ProductPricing::sale($this->product(), $variant, 'general-customer'));
        $this->assertSame('190.00', ProductPricing::sale($this->product(), ['selling_price' => null], 'retail-seller'));
    }

    public function test_zero_is_not_confused_with_null(): void
    {
        $this->assertSame('0.00', ProductPricing::sale($this->product(), ['depot_price' => '0.00'], 'depot'));
    }

    public function test_prices_above_mrp_are_rejected_on_save(): void
    {
        $product = [...$this->product(), 'depot_price' => '250.01'];
        $errors = ProductPricing::maximumErrors($product, [['selling_price' => '100.00', 'dealer_price' => '101.00']]);
        $this->assertArrayHasKey('depot_price', $errors);
        $this->assertArrayHasKey('variants.0.dealer_price', $errors);
        $this->assertSame([], ProductPricing::maximumErrors($this->product(), []));
    }

    public function test_unknown_buyer_type_fails_closed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ProductPricing::sale($this->product(), null, 'super-admin');
    }

    public function test_actual_sale_amount_uses_saved_price_not_future_catalog_prices(): void
    {
        $math = new SalesQuotationMath;
        $savedRate = ProductPricing::sale($this->product(), null, 'dealer');
        $line = $math->line('100', $savedRate, '0', '0');
        $this->assertSame('15000.00', $line['subtotal']);
        $this->assertSame('175.00', ProductPricing::sale([...$this->product(), 'dealer_price' => '175.00'], null, 'dealer'));
        $this->assertSame('15000.00', $line['subtotal']);
    }
}
