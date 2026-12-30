<?php
declare(strict_types=1);
namespace Tests\Unit\ERP;
use App\Services\ERP\Manufacturing\ManufacturingCostBuckets;
use PHPUnit\Framework\TestCase;
final class ManufacturingCostBucketsTest extends TestCase
{
    public function test_only_factory_categories_are_capitalizable(): void
    {
        foreach(ManufacturingCostBuckets::LABELS as $key=>$label){
            self::assertSame(str_starts_with($key,'factory_'),ManufacturingCostBuckets::factory($key));
            self::assertNotSame('',$label);
        }
        self::assertFalse(ManufacturingCostBuckets::factory('factory_invalid'));
        self::assertFalse(ManufacturingCostBuckets::factory('loan_principal'));
        self::assertFalse(ManufacturingCostBuckets::factory('office_salary'));
    }
}
