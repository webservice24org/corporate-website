<?php
declare(strict_types=1);
namespace App\Services\ERP\Manufacturing;
use App\Models\{Company,InventoryBalance,ManufacturingMaterialIssue,Product,ProductVariant,ProductionReceipt,StockMovement,Unit,User,Warehouse};
use App\Models\Accounting\JournalEntry;
use App\Services\ERP\Accounting\{AccountingBusinessDate,AccountingCanonicalPayload,AccountingDecimal,AccountingJournalEvidence,AccountingMappingService};
use App\Services\ERP\Accounting\Source\{AccountingSourceCompanyScope,AccountingSourceOrchestrator};
use App\Services\ERP\Accounting\Source\Purchase\AccountingInventoryContext;
use App\Services\ERP\Purchase\PurchaseCompanyAccess;
use App\Services\Inventory\InventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ManufacturingBomService {
    public const PERM='erp.manufacturing-boms.';
    public function __construct(private readonly PurchaseCompanyAccess $access,private readonly AccountingSourceCompanyScope $scope,private readonly AccountingDecimal $decimal,private readonly BomMath $math,private readonly AccountingCanonicalPayload $canonical){}
    private function fail(string $m,string $field='bom'): never {throw ValidationException::withMessages([$field=>$m]);}
    public function authorize(User $actor,int $c,string $action='view'): void {$this->access->authorize($actor,$c,self::PERM.'view');if($action!=='view')$this->access->authorize($actor,$c,self::PERM.$action);}
    private function product(int $c,int $id,?int $variant): array {
        $p=Product::query()->where('company_id',$c)->where('is_active',true)->lockForUpdate()->findOrFail($id);
        if(!$p->isStockItem()||!$p->unit_id||(bool)$p->has_variants!==($variant!==null))$this->fail('Select an active physical tracked product with the required variant.');
        $v=$variant===null?null:ProductVariant::query()->where('product_id',$id)->where('is_active',true)->lockForUpdate()->findOrFail($variant);
        $u=Unit::query()->where('company_id',$c)->where('is_active',true)->lockForUpdate()->findOrFail($p->unit_id);
        return [$p,$v,$u];
    }
    private function active(int $c,int $p,?int $v) {
        $rows=DB::table('manufacturing_boms')->where('company_id',$c)->where('product_id',$p)->where('product_variant_id',$v)->where('status','active')->lockForUpdate()->get();
        if($rows->count()>1)$this->fail('Multiple active BOM versions exist. Review before production.');
        return $rows->first();
    }
    public function lines(int $c,int $bom,bool $lock=false) {
        return DB::table('manufacturing_bom_lines')->where('company_id',$c)->where('bom_id',$bom)->orderBy('id')->when($lock,fn($q)=>$q->lockForUpdate())->get();
    }
    /** Normalize only immutable recipe fields, ignoring lifecycle timestamps. */
    public function hash(object $b): string {
        $head=['id'=>(int)$b->id,'company'=>(int)$b->company_id,'product'=>(int)$b->product_id,'variant'=>$b->product_variant_id===null?null:(int)$b->product_variant_id,'unit'=>(int)$b->unit_id,'currency'=>$b->currency_code,'material'=>bcadd((string)$b->estimated_material_unit,'0',4),'conversion'=>bcadd((string)$b->estimated_conversion_unit,'0',4),'sale'=>bcadd((string)$b->reference_sale_unit,'0',4)];
        $lines=$this->lines((int)$b->company_id,(int)$b->id,true)->map(fn($l)=>['id'=>(int)$l->id,'product'=>(int)$l->product_id,'variant'=>$l->product_variant_id===null?null:(int)$l->product_variant_id,'unit'=>(int)$l->unit_id,'warehouse'=>(int)$l->warehouse_id,'ratio'=>bcadd((string)$l->quantity_per_unit,'0',4),'estimate'=>bcadd((string)$l->estimated_unit_cost,'0',4)])->all();
        if(!$lines)$this->fail('The BOM has no components.');
        return $this->canonical->hash(['header'=>$head,'lines'=>$lines]);
    }
    public function publish(User $actor,array $input): int {
        $d=Validator::make($input,['company_id'=>'required|integer|min:1','product_id'=>'required|integer|min:1','product_variant_id'=>'nullable|integer|min:1','title'=>'required|string|max:180','estimated_conversion_unit'=>'required|string','reference_sale_unit'=>'required|string','lines'=>'required|array|min:1|max:50','lines.*'=>'array:product_id,product_variant_id,warehouse_id,quantity_per_unit,estimated_unit_cost','lines.*.product_id'=>'required|integer|min:1','lines.*.product_variant_id'=>'nullable|integer|min:1','lines.*.warehouse_id'=>'required|integer|min:1','lines.*.quantity_per_unit'=>'required|string','lines.*.estimated_unit_cost'=>'required|string'])->validate();
        $c=(int)$d['company_id'];$this->authorize($actor,$c,'manage');
        return DB::transaction(function()use($actor,$c,$d){
            $co=$this->scope->lock($actor,$c);$pid=(int)$d['product_id'];$vid=isset($d['product_variant_id'])?(int)$d['product_variant_id']:null;
            [,, $unit]=$this->product($c,$pid,$vid);$rows=[];$seen=[];$estimated='0.0000';
            foreach($d['lines'] as $l){
                $p=(int)$l['product_id'];$v=isset($l['product_variant_id'])?(int)$l['product_variant_id']:null;$w=(int)$l['warehouse_id'];
                if($p===$pid)$this->fail('Finished product cannot be its own raw material.');
                $key=$p.':'.($v??0).':'.$w;if(isset($seen[$key]))$this->fail('Combine duplicate raw product, variant and warehouse lines.');$seen[$key]=true;
                [,, $u]=$this->product($c,$p,$v);Warehouse::query()->where('company_id',$c)->where('is_active',true)->lockForUpdate()->findOrFail($w);
                $ratio=PlanningQuantities::quantity($l['quantity_per_unit'],4);$estimate=$this->decimal->source($l['estimated_unit_cost']);
                $estimated=$this->decimal->source(bcadd($estimated,bcmul($ratio,$estimate,4),4));
                $rows[]=['company_id'=>$c,'product_id'=>$p,'product_variant_id'=>$v,'unit_id'=>$u->id,'warehouse_id'=>$w,'quantity_per_unit'=>$ratio,'estimated_unit_cost'=>$estimate,'created_at'=>now(),'updated_at'=>now()];
            }
            $conversion=$this->decimal->source($d['estimated_conversion_unit']);$sale=$this->decimal->source($d['reference_sale_unit']);
            if(bccomp(bcadd($estimated,$conversion,4),'0',4)<=0)$this->fail('Set a positive estimated manufacturing unit cost.');
            if(bccomp($sale,'0',4)<=0)$this->fail('Enter a positive reference selling price for projected profitability.','reference_sale_unit');
            $old=$this->active($c,$pid,$vid);if($old)DB::table('manufacturing_boms')->where('company_id',$c)->where('id',$old->id)->update(['status'=>'archived','archived_at'=>now(),'updated_at'=>now()]);
            $id=DB::table('manufacturing_boms')->insertGetId(['company_id'=>$c,'product_id'=>$pid,'product_variant_id'=>$vid,'unit_id'=>$unit->id,'number'=>'BOM-'.Str::ulid(),'title'=>trim($d['title']),'currency_code'=>$co->currency_code,'estimated_material_unit'=>$estimated,'estimated_conversion_unit'=>$conversion,'reference_sale_unit'=>$sale,'status'=>'active','created_by'=>$actor->id,'published_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
            foreach($rows as $r)DB::table('manufacturing_bom_lines')->insert([...$r,'bom_id'=>$id]);
            return (int)$id;
        });
    }
    public function archive(User $actor,int $c,int $id): void {
        $this->authorize($actor,$c,'manage');DB::transaction(function()use($actor,$c,$id){
            $this->scope->lock($actor,$c);$b=DB::table('manufacturing_boms')->where('company_id',$c)->where('id',$id)->lockForUpdate()->first()??abort(404);
            if($b->status!=='active')$this->fail('This BOM is already archived.');
            DB::table('manufacturing_boms')->where('company_id',$c)->where('id',$id)->update(['status'=>'archived','archived_at'=>now(),'updated_at'=>now()]);
        });
    }
    /** Called exclusively under the Phase 4 release/start company lock. */
    public function freeze(User $actor,int $c,object $o,object $l): void {
        if(DB::table('manufacturing_order_boms')->where('company_id',$c)->where('order_id',$o->id)->lockForUpdate()->first())return;
        $b=$this->active($c,(int)$l->product_id,$l->product_variant_id===null?null:(int)$l->product_variant_id);if(!$b)return;
        if((int)$b->unit_id!==(int)$l->unit_id)$this->fail('BOM and plan base units no longer agree.');
        if(DB::table('manufacturing_order_receipts')->where('company_id',$c)->where('order_id',$o->id)->lockForUpdate()->first())$this->fail('An existing receipt prevents switching costing methods.');
        DB::table('manufacturing_order_boms')->insert(['company_id'=>$c,'order_id'=>$o->id,'bom_id'=>$b->id,'snapshot_hash'=>$this->hash($b),'created_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
    }
    /** Receipt-only internal resolution; verify a versioned order identity and immutable recipe. */
    public function frozen(int $c,int $order): ?array {
        $link=DB::table('manufacturing_order_boms')->where('company_id',$c)->where('order_id',$order)->lockForUpdate()->first();if(!$link)return null;
        $b=DB::table('manufacturing_boms')->where('company_id',$c)->where('id',$link->bom_id)->lockForUpdate()->first()??abort(404);
        if(!hash_equals((string)$link->snapshot_hash,$this->hash($b)))$this->fail('Frozen BOM evidence has changed. Review the order.');
        return [$link,$b];
    }
    public function draftQuote(Company $co,int $p,?int $v,string $qty,?int $order): ?array {
        $c=(int)$co->id;$f=$order===null?null:$this->frozen($c,$order);
        if(!$f){if($this->active($c,$p,$v))$this->fail('This product has an active BOM. Release a new manufacturing order and create its linked receipt.');return null;}
        [$link,$b]=$f;
        if((int)$b->product_id!==$p||($b->product_variant_id===null?null:(int)$b->product_variant_id)!==$v||$b->currency_code!==$co->currency_code)$this->fail('Order BOM product or currency does not match.');
        $unit=bcadd((string)$b->estimated_material_unit,(string)$b->estimated_conversion_unit,4);
        $quote=app(ProductionCost::class)->quote($qty,$unit);
        return [...$quote,'cost_source'=>'bom_estimate'];
    }
    public function receiptFrozen(ProductionReceipt $r): ?array {
        $c=(int)$r->company_id;
        $l=DB::table('manufacturing_order_receipts')->where('company_id',$c)->where('receipt_id',$r->id)->lockForUpdate()->first();
        if(!$l)return null;
        return $this->frozen($c,(int)$l->order_id);
    }
    public function reviewHash(ProductionReceipt $r): string {
        $review=DB::table('manufacturing_batch_cost_reviews')->where('company_id',$r->company_id)->where('receipt_id',$r->id)->lockForUpdate()->first()??$this->fail('Review and assign actual conversion costs before posting.');
        $allocs=DB::table('manufacturing_batch_allocations')->where('company_id',$r->company_id)->where('receipt_id',$r->id)->orderBy('allocation_id')->lockForUpdate()->get()->map(fn($a)=>['id'=>(int)$a->allocation_id,'amount'=>bcadd((string)$a->amount,'0',2)])->all();
        return $this->canonical->hash(['reason'=>$review->reason,'actor'=>(int)$review->reviewed_by,'allocations'=>$allocs]);
    }
    private function allocation(int $c,int $id,string $date,int $wip,string $currency): object {
        $a=DB::table('manufacturing_cost_allocations')->where('company_id',$c)->where('id',$id)->lockForUpdate()->first()??$this->fail('Unknown Phase 3 allocation.');
        $j=JournalEntry::query()->where('company_id',$c)->lockForUpdate()->findOrFail($a->journal_id);
        if(!ManufacturingCostBuckets::factory($a->bucket)||$j->status!=='posted'||!$j->posted_at||!$j->posted_by||$j->entry_kind!=='manual'||$a->accounting_date>$date||$a->currency_code!==$currency||(int)$a->wip_account_id!==$wip||$j->accounting_date->format('Y-m-d')!==$a->accounting_date||$j->currency_code!==$currency||DB::table('journal_entries')->where('company_id',$c)->where('reverses_journal_id',$j->id)->where('status','posted')->lockForUpdate()->first())$this->fail('Select an unreversed posted WIP allocation in this currency, account and date.');
        // Legacy receipts did not attribute conversion WIP by allocation. Do not
        // pretend an older pooled allocation is unused merely because no BOM row claims it.
        if(ProductionReceipt::query()->where('company_id',$c)->where('status','posted')->whereIn('cost_source',['product','variant'])->where('document_date','>=',$a->accounting_date)->where('posted_at','>=',$j->posted_at)->lockForUpdate()->first())$this->fail('A legacy production receipt may already have consumed this pooled allocation. Reconcile historical WIP or use a newly posted allocation.');
        app(AccountingJournalEvidence::class)->verify($j);
        $lines=DB::table('journal_entry_lines')->where('company_id',$c)->where('journal_entry_id',$j->id)->orderBy('id')->lockForUpdate()->get();
        if($lines->count()!==2||!$lines->contains(fn($x)=>(int)$x->account_id===$wip&&bccomp((string)$x->debit,(string)$a->amount,2)===0&&bccomp((string)$x->credit,'0',2)===0)||!$lines->contains(fn($x)=>(int)$x->account_id===(int)$a->expense_account_id&&bccomp((string)$x->credit,(string)$a->amount,2)===0&&bccomp((string)$x->debit,'0',2)===0))$this->fail('Allocated WIP does not agree with its posted journal.');
        return $a;
    }
    private function used(int $c,int $allocation,int $except): string {
        $rows=DB::table('manufacturing_batch_allocations as a')->join('production_receipts as r',function($q){$q->on('r.id','=','a.receipt_id')->on('r.company_id','=','a.company_id');})->where('a.company_id',$c)->where('a.allocation_id',$allocation)->where('a.receipt_id','!=',$except)->whereIn('r.status',['draft','posted'])->select('a.amount')->lockForUpdate()->get();
        $sum='0.00';foreach($rows as $row)$sum=bcadd($sum,(string)$row->amount,2);return $sum;
    }
    public function saveReview(User $actor,int $c,int $id,array $input): void {
        $this->authorize($actor,$c,'review');$this->access->authorize($actor,$c,'erp.production-receipts.view');
        $d=Validator::make($input,['reason'=>'required|string|max:1600','allocations'=>'present|array|max:50','allocations.*'=>'array:allocation_id,amount','allocations.*.allocation_id'=>'required|integer|min:1|distinct','allocations.*.amount'=>'required|string'])->validate();
        DB::transaction(function()use($actor,$c,$id,$d){
            $co=$this->scope->lock($actor,$c);$r=ProductionReceipt::query()->where('company_id',$c)->lockForUpdate()->findOrFail($id);
            if($r->status!=='draft'||$r->cost_source!=='bom_estimate'||!$this->receiptFrozen($r))$this->fail('This receipt is not a reviewable BOM draft.');
            if(trim($d['reason'])==='')$this->fail('Provide the cost review reason.','reason');
            $date=app(AccountingBusinessDate::class)->today($co);$wip=(int)app(AccountingMappingService::class)->resolveForSource($co,$date,['production_wip'])['accounts']['production_wip'];
            $rows=[];foreach($d['allocations'] as $l){
                $a=$this->allocation($c,(int)$l['allocation_id'],$date,$wip,$co->currency_code);$amount=$this->decimal->money($l['amount']);
                if(bccomp($amount,'0',2)<=0||bccomp(bcadd($this->used($c,(int)$a->id,$id),$amount,2),(string)$a->amount,2)>0)$this->fail('Allocation amount exceeds its unused posted WIP balance.');
                $rows[]=['company_id'=>$c,'receipt_id'=>$id,'allocation_id'=>$a->id,'amount'=>$amount,'created_at'=>now(),'updated_at'=>now()];
            }
            DB::table('manufacturing_batch_allocations')->where('company_id',$c)->where('receipt_id',$id)->delete();
            foreach($rows as $row)DB::table('manufacturing_batch_allocations')->insert($row);
            DB::table('manufacturing_batch_cost_reviews')->updateOrInsert(['company_id'=>$c,'receipt_id'=>$id],['reason'=>trim($d['reason']),'reviewed_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
        });
    }
    public function wipBalance(int $c,int $wip,string $date): string {
        $rows=DB::table('journal_entry_lines as l')->join('journal_entries as j',function($q){$q->on('j.id','=','l.journal_entry_id')->on('j.company_id','=','l.company_id');})->where('j.company_id',$c)->where('j.status','posted')->where('j.accounting_date','<=',$date)->where('l.account_id',$wip)->select('l.debit','l.credit')->lockForUpdate()->get();
        $balance='0.00';foreach($rows as $r)$balance=bcadd($balance,bcsub((string)$r->debit,(string)$r->credit,2),2);return $balance;
    }
    /** Post within receipt's transaction, before finished stock: all errors roll back issue, raw stock, receipt and both GL effects. */
    public function consume(User $actor,Company $co,ProductionReceipt $r,string $date,CarbonImmutable $instant,int $wip): array {
        $c=(int)$co->id;$f=$this->receiptFrozen($r);
        if(!$f||$r->cost_source!=='bom_estimate')$this->fail('Missing frozen BOM or estimated draft. Cancel and recreate from a released order.');
        [$link,$b]=$f;
        if((int)$b->product_id!==(int)$r->product_id||($b->product_variant_id===null?null:(int)$b->product_variant_id)!==($r->product_variant_id===null?null:(int)$r->product_variant_id)||(int)$b->unit_id!==(int)$r->unit_id||$b->currency_code!==$r->currency_code)$this->fail('Frozen product identity or currency differs.');
        $o=DB::table('manufacturing_orders')->where('company_id',$c)->where('id',$link->order_id)->lockForUpdate()->first()??abort(404);
        if($o->status!=='in_progress')$this->fail('Manufacturing order must be in production.');
        $hash=$this->reviewHash($r);$conversion='0.00';
        foreach(DB::table('manufacturing_batch_allocations')->where('company_id',$c)->where('receipt_id',$r->id)->orderBy('allocation_id')->lockForUpdate()->get() as $row){
            $a=$this->allocation($c,(int)$row->allocation_id,$date,$wip,$co->currency_code);$amount=$this->decimal->money((string)$row->amount);
            if(bccomp($amount,'0',2)<=0||bccomp(bcadd($this->used($c,(int)$a->id,(int)$r->id),$amount,2),(string)$a->amount,2)>0)$this->fail('Conversion allocation is overcommitted.');
            $conversion=$this->decimal->money(bcadd($conversion,$amount,2));
        }
        if(bccomp($this->wipBalance($c,$wip,$date),$conversion,2)<0)$this->fail('Insufficient existing WIP to cover assigned conversion costs. Reconcile posted allocations.');
        $items=[];$raw='0.0000';
        foreach($this->lines($c,(int)$b->id,true) as $l){
            [$p,$v,$u]=$this->product($c,(int)$l->product_id,$l->product_variant_id===null?null:(int)$l->product_variant_id);
            if((int)$u->id!==(int)$l->unit_id)$this->fail('Raw material base unit has changed.');
            $wh=Warehouse::query()->where('company_id',$c)->where('is_active',true)->lockForUpdate()->findOrFail($l->warehouse_id);
            $q=$this->math->materialQuantity($r->quantity,(string)$l->quantity_per_unit,(int)$u->decimal_places);
            $balance=InventoryBalance::query()->where('company_id',$c)->where('warehouse_id',$wh->id)->where('product_id',$p->id)->where('variant_key',$v?->id??0)->lockForUpdate()->first();
            if(!$balance||bccomp(bcsub((string)$balance->quantity_on_hand,(string)$balance->quantity_reserved,4),$q,4)<0)$this->fail('Insufficient unreserved raw material: '.$p->name.' at '.$wh->name.'. No stock was posted.');
            $cost=$this->decimal->source((string)$balance->average_cost);if(bccomp($cost,'0',4)<=0)$this->fail('Raw material has no positive inventory valuation: '.$p->name);
            $total=$this->decimal->source(bcmul($q,$cost,4));$raw=$this->decimal->source(bcadd($raw,$total,4));$items[]=[$l,$p,$v,$wh,$q,$cost,$total];
        }
        $material=$this->decimal->roundedCost($raw);if(bccomp($material,'0',2)<=0)$this->fail('Material issue must have positive GL value.');
        $actual=$this->decimal->money(bcadd($material,$conversion,2));$quote=$this->math->actualQuote($r->quantity,$actual);
        $estimated=$this->math->estimate($r->quantity,bcadd((string)$b->estimated_material_unit,(string)$b->estimated_conversion_unit,4));
        if($r->gl_amount!==$estimated)$this->fail('Draft estimate no longer matches the frozen BOM.');
        $issue=new ManufacturingMaterialIssue();$issue->forceFill(['company_id'=>$c,'receipt_id'=>$r->id,'order_bom_id'=>$link->id,'number'=>'MI-'.Str::ulid(),'document_date'=>$date,'currency_code'=>$r->currency_code,'status'=>'posted','quantity'=>$r->quantity,'material_source_cost'=>$raw,'gl_amount'=>$material,'conversion_amount'=>$conversion,'estimated_amount'=>$estimated,'actual_amount'=>$actual,'reference_revenue'=>$this->math->estimate($r->quantity,(string)$b->reference_sale_unit),'review_hash'=>$hash,'posted_by'=>$actor->id,'posted_at'=>$instant])->save();
        foreach($items as [$l,$p,$v,$wh,$q,$cost,$total]){
            $m=AccountingInventoryContext::run($c,'manufacturing_material_issue',(int)$issue->id,(int)$actor->id,fn()=>app(InventoryService::class)->stockOut($wh,$p,$q,StockMovement::TYPE_MANUFACTURING_CONSUMPTION,$cost,$v,ManufacturingMaterialIssue::class,(int)$issue->id,$issue->number,$instant,(int)$actor->id,'BOM issue for '.$r->number));
            if($m->quantity!==$q||$m->unit_cost!==$cost||$m->total_cost!==$total)$this->fail('Material movement value did not round-trip.');
            DB::table('manufacturing_material_issue_lines')->insert(['company_id'=>$c,'issue_id'=>$issue->id,'bom_line_id'=>$l->id,'stock_movement_id'=>$m->id,'quantity'=>$q,'unit_cost'=>$cost,'total_cost'=>$total,'created_at'=>now(),'updated_at'=>now()]);
        }
        $effect=app(AccountingSourceOrchestrator::class)->execute($actor,$c,'manufacturing_material_issue',(int)$issue->id,'posted','original');
        if($effect['mode']!=='recorded'||count($effect['effect_ids'])!==1)$this->fail('Raw material issue requires exactly one new valuation journal.');
        return $quote;
    }
}
