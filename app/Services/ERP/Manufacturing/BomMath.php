<?php
declare(strict_types=1);
namespace App\Services\ERP\Manufacturing;
use App\Services\ERP\Accounting\AccountingDecimal;
use Illuminate\Validation\ValidationException;
final class BomMath {
    public function __construct(private readonly AccountingDecimal $decimal){}
    public function materialQuantity(string $output,string $ratio,int $places): string {
        $exact=bcmul($output,$ratio,8);
        if($places<0||$places>4||bccomp(bcadd($exact,'0',$places),$exact,8)!==0||bccomp($exact,'0',8)<=0)
            throw ValidationException::withMessages(['quantity'=>'Batch quantity cannot consume the exact BOM quantity in the raw material base unit. Use a compatible batch quantity.']);
        return $this->decimal->source(bcadd($exact,'0',4));
    }
    public function estimate(string $qty,string $unit): string {return $this->decimal->roundedCost($this->decimal->source(bcmul($qty,$unit,4)));}
    public function actualQuote(string $qty,string $amount): array {
        $qty=$this->decimal->source($qty);$amount=$this->decimal->money($amount);
        if(bccomp($qty,'0',4)<=0||bccomp($amount,'0',2)<=0)throw ValidationException::withMessages(['cost'=>'Actual production amount and quantity must be positive.']);
        $raw=bcdiv($amount,$qty,9);
        $floor=$this->decimal->source(bcadd($raw,'0',4));
        foreach([$floor,bcadd($floor,'0.0001',4)] as $unit){
            $total=$this->decimal->source(bcmul($qty,$unit,4));
            if(bccomp($unit,'0',4)>0&&$this->decimal->roundedCost($total)===$amount)return ['quantity'=>$qty,'unit_cost'=>$unit,'total_cost'=>$total,'gl_amount'=>$amount,'cost_source'=>'bom_actual'];
        }
        throw ValidationException::withMessages(['cost'=>'Actual total cannot be represented using four-decimal stock unit cost. Split the batch into smaller separately costed receipts. No stock or journals were posted.']);
    }
}
