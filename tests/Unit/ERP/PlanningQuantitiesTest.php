<?php
declare(strict_types=1);
namespace Tests\Unit\ERP;
use App\Services\ERP\Manufacturing\PlanningQuantities as Q;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
final class PlanningQuantitiesTest extends TestCase
{
    public function test_exact_quantity_and_reservations(): void
    {
        $this->assertSame('1.2000',Q::quantity('1.2',2));
        $this->assertSame('9.0000',Q::quantity('9.0000',0));
        $this->assertSame('2.0000',Q::reserve('10','3','5'));
        $this->assertSame('10',Q::orderCommitment('draft','10','0'));
        $this->assertSame('4',Q::orderCommitment('closed_short','10','4'));
        $this->assertSame('0.0000',Q::orderCommitment('cancelled','10','0'));
    }
    public function test_fraction_not_allowed_for_integer_unit(): void
    {
        $this->expectException(ValidationException::class);
        Q::quantity('1.1',0);
    }
    public function test_overreservation_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        Q::reserve('10','3','8');
    }
}
