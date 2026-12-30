<?php

namespace Tests\Unit\ERP;

use App\Services\ERP\Accounting\AccountingDecimal;
use App\Services\ERP\Accounting\AccountingDomainRegistry;
use App\Services\ERP\Accounting\AccountingMappingCatalog;
use App\Services\ERP\Accounting\Source\AccountingSourceEventRegistry;
use App\Services\ERP\Manufacturing\ProductionCost;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class ProductionCostTest extends TestCase
{
    public function test_exact_cost_and_variant_precedence(): void
    {
        $cost = new ProductionCost(new AccountingDecimal());
        $this->assertSame(['quantity'=>'100.0000','unit_cost'=>'50.0000','total_cost'=>'5000.0000','gl_amount'=>'5000.00','cost_source'=>'product'],$cost->quote('100','50.00'));
        $this->assertSame('6.25',$cost->quote('2.5','99.00','2.50')['gl_amount']);
        $this->assertSame('variant',$cost->quote('2.5','99.00','2.50')['cost_source']);
        $this->assertSame('0.01',$cost->quote('0.002','2.50')['gl_amount']);
    }

    public function test_missing_zero_and_subcent_costs_never_post(): void
    {
        $cost = new ProductionCost(new AccountingDecimal());
        foreach ([['1',null,null],['1','50','0'],['0','50',null],['0.0001','0.01',null],['1.12345','50',null],['-1','50',null]] as $args) {
            try {
                $cost->quote(...$args);
                $this->fail('Invalid production estimate accepted');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }

    public function test_new_mapping_is_optional_for_existing_profiles(): void
    {
        $catalog = new AccountingMappingCatalog(new AccountingDomainRegistry());
        $this->assertArrayNotHasKey('production_wip',$catalog->roles());
        $this->assertSame('asset',$catalog->category('production_wip'));
        $this->assertNull($catalog->control('production_wip'));
        $this->assertSame(['current_asset'],$catalog->statements('production_wip'));
        $this->assertSame(['valuation'=>[]],(new AccountingSourceEventRegistry())->definition('production_receipt','posted'));
    }
}
