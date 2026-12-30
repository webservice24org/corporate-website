<?php
declare(strict_types=1);
namespace App\Services\ERP\Manufacturing;
use App\Models\{Company,ManufacturingMaterialIssue,ProductionReceipt,StockMovement,User};
use App\Services\ERP\Accounting\{AccountingCanonicalPayload,AccountingDecimal};
use App\Services\ERP\Accounting\Source\{AccountingPreparedSourceEvent,AccountingSourceAdapter,AccountingSourceEffectPlan,AccountingSourceOrchestrator};
use App\Services\ERP\Purchase\PurchaseCompanyAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
final class MaterialIssueAccountingAdapter implements AccountingSourceAdapter {
    public function __construct(private readonly PurchaseCompanyAccess $access,private readonly AccountingDecimal $decimal,private readonly ManufacturingBomService $bom,private readonly AccountingCanonicalPayload $canonical){}
    public function authorize(User $actor,Company $company,int $sourceId,string $eventKind,string $eventToken): void {
        $this->access->authorize($actor,(int)$company->id,'erp.production-receipts.post');
        if($eventKind!=='posted'||$eventToken!=='original')$this->fail();
    }
    public function prepare(User $actor,Company $company,int $sourceId,string $eventKind,string $eventToken): AccountingPreparedSourceEvent {
        if($eventKind!=='posted'||$eventToken!=='original')$this->fail();return $this->event($company,$sourceId);
    }
    public function verify(Company $company,int $id): void {
        $i=ManufacturingMaterialIssue::query()->where('company_id',$company->id)->findOrFail($id);
        $r=ProductionReceipt::query()->where('company_id',$company->id)->findOrFail($i->receipt_id);
        if($r->status!=='posted'||$r->cost_source!=='bom_actual'||$r->gl_amount!==$i->actual_amount||!$r->stock_movement_id)$this->fail();
        app(AccountingSourceOrchestrator::class)->verifyProductionReceipt($this->event($company,$id));
    }
    public function forReceipt(Company $company,ProductionReceipt $r): ManufacturingMaterialIssue {
        $i=ManufacturingMaterialIssue::query()->where('company_id',$company->id)->where('receipt_id',$r->id)->first()??$this->fail();
        if($r->status!=='posted'||$r->cost_source!=='bom_actual'||$i->actual_amount!==$r->gl_amount||$i->quantity!==$r->quantity||(int)$i->posted_by!==(int)$r->posted_by||$i->posted_at->getTimestamp()!==$r->posted_at->getTimestamp()||$i->document_date->format('Y-m-d')!==$r->document_date->format('Y-m-d'))$this->fail();
        $this->verify($company,(int)$i->id);return $i;
    }
    private function event(Company $company,int $id): AccountingPreparedSourceEvent {
        $c=(int)$company->id;$i=ManufacturingMaterialIssue::query()->where('company_id',$c)->findOrFail($id);
        $r=ProductionReceipt::query()->where('company_id',$c)->findOrFail($i->receipt_id);
        $f=$this->bom->receiptFrozen($r);if(!$f)$this->fail();[$link,$b]=$f;
        if((int)$link->id!==(int)$i->order_bom_id||$i->status!=='posted'||!$i->posted_at||!$i->posted_by||$i->quantity!==$r->quantity||$i->currency_code!==$r->currency_code||bcadd($i->gl_amount,$i->conversion_amount,2)!==$i->actual_amount||!hash_equals($i->review_hash,$this->bom->reviewHash($r)))$this->fail();
        if($r->status==='posted'&&($r->cost_source!=='bom_actual'||$r->gl_amount!==$i->actual_amount))$this->fail();
        if(!in_array($r->status,['draft','posted'],true))$this->fail();
        $recipes=$this->bom->lines($c,(int)$b->id,true)->keyBy('id');
        $rows=DB::table('manufacturing_material_issue_lines')->where('company_id',$c)->where('issue_id',$id)->orderBy('id')->get();
        $moves=StockMovement::query()->where('company_id',$c)->where('reference_type',ManufacturingMaterialIssue::class)->where('reference_id',$id)->get()->keyBy('id');
        if($rows->count()!==$recipes->count()||$moves->count()!==$rows->count()||$rows->isEmpty())$this->fail();
        $facts=[];$ids=[];$sum='0.0000';
        foreach($rows as $row){
            $l=$recipes->get($row->bom_line_id);$m=$moves->get($row->stock_movement_id);
            if(!$l||!$m||$m->movement_type!==StockMovement::TYPE_MANUFACTURING_CONSUMPTION||$m->direction!==StockMovement::DIRECTION_OUT||(int)$m->warehouse_id!==(int)$l->warehouse_id||(int)$m->product_id!==(int)$l->product_id||(int)$m->product_variant_id!==(int)$l->product_variant_id||$m->reference_number!==$i->number||(int)$m->created_by!==(int)$i->posted_by||!$m->occurred_at||$m->occurred_at->getTimestamp()!==$i->posted_at->getTimestamp())$this->fail();
            $q=bcadd((string)$row->quantity,'0',4);$cost=bcadd((string)$row->unit_cost,'0',4);$total=bcadd((string)$row->total_cost,'0',4);
            if(bccomp(bcmul($i->quantity,(string)$l->quantity_per_unit,8),$q,8)!==0||$m->quantity!==$q||$m->unit_cost!==$cost||$m->total_cost!==$total||bcmul($q,$cost,4)!==$total||bcsub($m->balance_before,$q,4)!==$m->balance_after)$this->fail();
            $sum=bcadd($sum,$total,4);$ids[]=(int)$m->id;
            $facts[]=['source_line_id'=>(int)$row->id,'warehouse_id'=>(int)$l->warehouse_id,'product_id'=>(int)$l->product_id,'product_variant_id'=>$l->product_variant_id===null?null:(int)$l->product_variant_id,'unit_id'=>(int)$l->unit_id,'quantity'=>$q,'cost'=>$cost,'total'=>$this->decimal->roundedCost($total)];
        }
        if($sum!==$i->material_source_cost||$this->decimal->roundedCost($sum)!==$i->gl_amount||bccomp($i->gl_amount,'0',2)<=0)$this->fail();
        $date=$i->document_date->format('Y-m-d');$amount=$i->gl_amount;
        $proof=$this->canonical->hash(['receipt'=>(int)$r->id,'order_bom'=>(int)$link->id,'snapshot'=>$link->snapshot_hash,'review'=>$i->review_hash,'conversion'=>$i->conversion_amount,'estimate'=>$i->estimated_amount,'actual'=>$i->actual_amount,'revenue'=>$i->reference_revenue,'posted_by'=>(int)$i->posted_by,'posted_at'=>$i->posted_at->getTimestamp()]);
        $source=['source_number'=>$i->number,'currency_code'=>$i->currency_code,'recognition_date'=>$date,'source_quantity'=>$i->quantity,'source_cost'=>$sum,'amount'=>$amount,'movement_ids'=>$ids,'line_facts'=>$facts,'evidence_hash'=>$proof];
        $lines=[['role'=>'production_wip','debit'=>$amount,'credit'=>'0.00','source_line_type'=>'manufacturing_material_issue','source_line_id'=>$id],['role'=>'inventory','debit'=>'0.00','credit'=>$amount,'source_line_type'=>'manufacturing_material_issue','source_line_id'=>$id]];
        return new AccountingPreparedSourceEvent($c,'manufacturing_material_issue',$id,'posted','original',$i->currency_code,$date,$date,$date,$source,[new AccountingSourceEffectPlan('valuation',$lines,['gl_amount'=>$amount])]);
    }
    private function fail(): never {throw ValidationException::withMessages(['source_integrity'=>'Manufacturing material issue or its linked immutable BOM, receipt, movement or journal evidence does not agree.']);}
}
