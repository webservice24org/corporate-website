<?php
declare(strict_types=1);
namespace Tests\Unit\ERP;
use App\Services\ERP\Manufacturing\BomMath;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
final class BomMathTest extends TestCase {
    public function test_exact_material_and_cost(): void {
        $m=app(BomMath::class);
        $this->assertSame('8.0000',$m->materialQuantity('4','2',0));
        $this->assertSame('1.5000',$m->materialQuantity('3','0.5',2));
        $this->assertSame('48.00',$m->actualQuote('4','48.00')['gl_amount']);
        $this->assertSame('12.0000',$m->actualQuote('4','48.00')['unit_cost']);
        $this->assertSame('36.00',$m->estimate('4','9'));
    }
    public function test_inexact_material_rejected(): void {
        $this->expectException(ValidationException::class);
        app(BomMath::class)->materialQuantity('3','0.5',0);
    }
    public function test_unrepresentable_financial_total_rejected(): void {
        $this->expectException(ValidationException::class);
        app(BomMath::class)->actualQuote('1000','100.01');
    }
}
