<?php
declare(strict_types=1);
namespace App\Http\Controllers\ERP\Inventory;
use App\Http\Controllers\Controller;
use App\Models\{Company,Product,ProductionReceipt,User,Warehouse};
use App\Services\ERP\Accounting\{AccountingBusinessDate,AccountingMappingService};
use App\Services\ERP\Accounting\Reports\{AccountingLedgerReader,AccountingProfitLossContract};
use App\Services\ERP\Manufacturing\{BomMath,ManufacturingBomService as Service,MaterialIssueAccountingAdapter};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
final class ManufacturingBomController extends Controller {
    public function __construct(private readonly Service $s){}
    private function actor(Request $r): User {$u=$r->user();abort_unless($u instanceof User&&$u->can(Service::PERM.'view'),403);return $u;}
    private function companies(User $u) {return Company::query()->when(!$u->hasRole('super-admin'),fn($q)=>$q->whereIn('id',$u->employee()->select('company_id')))->orderBy('name')->get(['id','name','currency_code','status']);}
    private function company(User $u,int $id,string $action='view'): Company {$this->s->authorize($u,$id,$action);return Company::query()->findOrFail($id);}
    private function access(User $u): array {return ['manage'=>$u->can(Service::PERM.'manage'),'report'=>$u->can(Service::PERM.'report'),'review'=>$u->can(Service::PERM.'review'),'profit'=>$u->can('erp.profit-loss.view'),'receipts'=>$u->can('erp.production-receipts.view'),'journals'=>$u->can('erp.journal-entries.view')];}
    private function bomQuery(int $c){return DB::table('manufacturing_boms as b')->join('products as p','p.id','=','b.product_id')->leftJoin('product_variants as v','v.id','=','b.product_variant_id')->join('units as u','u.id','=','b.unit_id')->where('b.company_id',$c)->select('b.*','p.name as product_name','v.name as variant_name','u.short_name as unit_name');}
    public function index(Request $r) {
        $u=$this->actor($r);$d=$r->validate(['company_id'=>'nullable|integer|min:1','search'=>'nullable|string|max:100']);$companies=$this->companies($u);$id=(int)($d['company_id']??($companies->count()===1?$companies->first()->id:0));
        $products=[];$warehouses=[];$boms=null;$truncated=false;
        if($id){
            $this->company($u,$id);$boms=$this->bomQuery($id)->orderByDesc('b.id')->paginate(25)->withQueryString();
            if($u->can(Service::PERM.'manage')){
                $products=Product::query()->where('company_id',$id)->where('is_active',true)->where('track_inventory',true)->where('product_type','physical')->whereHas('unit',fn($q)=>$q->where('company_id',$id)->where('is_active',true))
                    ->when(!empty($d['search']),fn($q)=>$q->where(fn($x)=>$x->where('name','like','%'.$d['search'].'%')->orWhere('product_code','like','%'.$d['search'].'%')))
                    ->with(['unit:id,short_name,decimal_places','variants'=>fn($q)=>$q->where('is_active',true)->select('id','product_id','name','selling_price')])->orderBy('name')->limit(251)->get(['id','name','product_code','has_variants','unit_id','selling_price']);
                $truncated=$products->count()>250;$products=$products->take(250)->values();$warehouses=Warehouse::query()->where('company_id',$id)->where('is_active',true)->orderBy('name')->get(['id','name']);
            }
        }
        return Inertia::render('ERP/Inventory/ManufacturingBoms/Index',['companies'=>$companies,'companyId'=>$id,'boms'=>$boms,'products'=>$products,'warehouses'=>$warehouses,'search'=>$d['search']??'','truncated'=>$truncated,'permissions'=>$this->access($u)]);
    }
    public function publish(Request $r){$u=$this->actor($r);$id=$this->s->publish($u,$r->all());$b=DB::table('manufacturing_boms')->find($id);return redirect('/erp/inventory/manufacturing-boms/'.$id.'?company_id='.$b->company_id)->with('success','BOM version published for future manufacturing orders.');}
    public function show(Request $r,int $bom){
        $u=$this->actor($r);$c=(int)$r->validate(['company_id'=>'required|integer|min:1'])['company_id'];$this->company($u,$c);
        $b=$this->bomQuery($c)->where('b.id',$bom)->first()??abort(404);
        $lines=DB::table('manufacturing_bom_lines as l')->join('products as p','p.id','=','l.product_id')->leftJoin('product_variants as v','v.id','=','l.product_variant_id')->join('warehouses as w','w.id','=','l.warehouse_id')->join('units as u','u.id','=','l.unit_id')->where('l.company_id',$c)->where('l.bom_id',$bom)->orderBy('l.id')->get(['l.*','p.name as product_name','v.name as variant_name','w.name as warehouse_name','u.short_name as unit_name']);
        $orders=DB::table('manufacturing_order_boms as b')->join('manufacturing_orders as o','o.id','=','b.order_id')->where('b.company_id',$c)->where('b.bom_id',$bom)->orderByDesc('o.id')->limit(50)->get(['o.id','o.number','o.status','o.target_quantity']);
        return Inertia::render('ERP/Inventory/ManufacturingBoms/Detail',['bom'=>$b,'lines'=>$lines,'orders'=>$orders,'permissions'=>$this->access($u)]);
    }
    public function archive(Request $r,int $bom){$u=$this->actor($r);$c=(int)$r->validate(['company_id'=>'required|integer|min:1'])['company_id'];$this->s->archive($u,$c,$bom);return back()->with('success','BOM archived. Frozen orders retain this recipe.');}
    public function review(Request $r,int $receipt){
        $u=$this->actor($r);$c=(int)$r->validate(['company_id'=>'required|integer|min:1'])['company_id'];$co=$this->company($u,$c,'review');abort_unless($u->can('erp.production-receipts.view'),403);
        $data=DB::transaction(function()use($c,$co,$receipt){
            $r=ProductionReceipt::query()->where('company_id',$c)->findOrFail($receipt);$r->load('product:id,name','variant:id,name');
            if($r->status!=='draft'||$r->cost_source!=='bom_estimate')abort(404);
            $f=$this->s->receiptFrozen($r)??abort(404);[$link,$b]=$f;
            $date=app(AccountingBusinessDate::class)->today($co);$mapping=app(AccountingMappingService::class)->resolveForSource($co,$date,['production_wip']);$wip=$mapping['accounts']['production_wip'];
            $lines=DB::table('manufacturing_bom_lines as l')->join('products as p','p.id','=','l.product_id')->leftJoin('product_variants as v','v.id','=','l.product_variant_id')->join('warehouses as w','w.id','=','l.warehouse_id')->join('units as u','u.id','=','l.unit_id')
                ->leftJoin('inventory_balances as ib',function($q){$q->on('ib.company_id','=','l.company_id')->on('ib.product_id','=','l.product_id')->on('ib.warehouse_id','=','l.warehouse_id')->whereRaw('ib.variant_key=COALESCE(l.product_variant_id,0)');})
                ->where('l.company_id',$c)->where('l.bom_id',$b->id)->orderBy('l.id')->get(['l.*','p.name as product_name','v.name as variant_name','w.name as warehouse_name','u.short_name as unit_name','u.decimal_places','ib.quantity_on_hand','ib.quantity_reserved','ib.average_cost'])->map(function($l)use($r){
                    try{$required=app(BomMath::class)->materialQuantity($r->quantity,(string)$l->quantity_per_unit,(int)$l->decimal_places);}catch(ValidationException){$required=null;}
                    return [...(array)$l,'required'=>$required,'available'=>bcsub((string)($l->quantity_on_hand??'0'),(string)($l->quantity_reserved??'0'),4),'indicative_cost'=>$required!==null?bcmul($required,(string)($l->average_cost??'0'),4):null];
                });
            $used=DB::table('manufacturing_batch_allocations as x')->join('production_receipts as pr',function($q){$q->on('pr.id','=','x.receipt_id')->on('pr.company_id','=','x.company_id');})->where('x.company_id',$c)->where('x.receipt_id','!=',$receipt)->whereIn('pr.status',['draft','posted'])->groupBy('x.allocation_id')->selectRaw('x.allocation_id,SUM(x.amount) as used');
            $selected=DB::table('manufacturing_batch_allocations')->where('company_id',$c)->where('receipt_id',$receipt)->orderBy('id')->get(['allocation_id','amount']);
            $candidates=DB::table('manufacturing_cost_allocations as a')->join('journal_entries as j','j.id','=','a.journal_id')->leftJoinSub($used,'used',fn($q)=>$q->on('used.allocation_id','=','a.id'))->where('a.company_id',$c)->where('j.company_id',$c)->where('j.status','posted')->where('a.wip_account_id',$wip)->where('a.currency_code',$co->currency_code)->where('a.accounting_date','<=',$date)->whereNotExists(fn($q)=>$q->selectRaw('1')->from('journal_entries as rev')->whereColumn('rev.company_id','a.company_id')->whereColumn('rev.reverses_journal_id','j.id')->where('rev.status','posted'))->whereNotExists(fn($q)=>$q->selectRaw('1')->from('production_receipts as legacy')->whereColumn('legacy.company_id','a.company_id')->where('legacy.status','posted')->whereIn('legacy.cost_source',['product','variant'])->whereColumn('legacy.document_date','>=','a.accounting_date')->whereColumn('legacy.posted_at','>=','j.posted_at'))->whereRaw('a.amount>COALESCE(used.used,0)')
                ->select('a.id','a.bucket','a.accounting_date','a.amount','j.number')->selectRaw('a.amount-COALESCE(used.used,0) as available');
            $allocations=(clone $candidates)->orderByDesc('a.id')->limit(250)->get()->merge((clone $candidates)->whereIn('a.id',$selected->pluck('allocation_id'))->get())->unique('id')->values();
            return ['receipt'=>$r,'bom'=>$b,'lines'=>$lines,'allocations'=>$allocations,'selected'=>$selected,'review'=>DB::table('manufacturing_batch_cost_reviews')->where('company_id',$c)->where('receipt_id',$receipt)->first(),'today'=>$date];
        });
        return Inertia::render('ERP/Inventory/ManufacturingBoms/Review',$data);
    }
    public function saveReview(Request $r,int $receipt){$u=$this->actor($r);$c=(int)$r->validate(['company_id'=>'required|integer|min:1'])['company_id'];$this->s->saveReview($u,$c,$receipt,$r->all());return redirect('/erp/inventory/production-receipts/'.$receipt)->with('success','Actual conversion cost review saved. Raw material valuation is recalculated at posting.');}
    public function issue(Request $r,int $issue){
        $u=$this->actor($r);$c=(int)$r->validate(['company_id'=>'required|integer|min:1'])['company_id'];$co=$this->company($u,$c);
        $data=DB::transaction(function()use($c,$co,$issue,$u){
            $i=DB::table('manufacturing_material_issues')->where('company_id',$c)->where('id',$issue)->first()??abort(404);
            $r=ProductionReceipt::query()->where('company_id',$c)->findOrFail($i->receipt_id);
            app(MaterialIssueAccountingAdapter::class)->forReceipt($co,$r);
            $lines=DB::table('manufacturing_material_issue_lines as i')->join('manufacturing_bom_lines as l','l.id','=','i.bom_line_id')->join('products as p','p.id','=','l.product_id')->leftJoin('product_variants as v','v.id','=','l.product_variant_id')->join('warehouses as w','w.id','=','l.warehouse_id')->join('units as u','u.id','=','l.unit_id')->where('i.company_id',$c)->where('i.issue_id',$issue)->orderBy('i.id')->get(['i.*','p.name as product_name','v.name as variant_name','w.name as warehouse_name','u.short_name as unit_name']);
            $allocs=DB::table('manufacturing_batch_allocations as x')->join('manufacturing_cost_allocations as a','a.id','=','x.allocation_id')->where('x.company_id',$c)->where('x.receipt_id',$i->receipt_id)->get(['x.amount','a.bucket','a.journal_id','a.accounting_date']);
            $j=$u->can('erp.journal-entries.view')?DB::table('accounting_source_effects')->where('company_id',$c)->where('source_kind','manufacturing_material_issue')->where('source_id',$issue)->value('journal_entry_id'):null;
            return ['issue'=>[...(array)$i,'variance'=>bcsub((string)$i->actual_amount,(string)$i->estimated_amount,2),'reference_margin'=>bcsub((string)$i->reference_revenue,(string)$i->actual_amount,2)],'lines'=>$lines,'allocations'=>$allocs,'receipt'=>$r,'journalId'=>$j,'permissions'=>$this->access($u)];
        });
        return Inertia::render('ERP/Inventory/ManufacturingBoms/Issue',$data);
    }
    public function report(Request $r){
        $u=$this->actor($r);abort_unless($u->can(Service::PERM.'report'),403);$d=$r->validate(['company_id'=>'nullable|integer|min:1','month'=>'nullable|date_format:Y-m']);$companies=$this->companies($u);$id=(int)($d['company_id']??($companies->count()===1?$companies->first()->id:0));
        $data=null;$month=$d['month']??'';
        if($id){
            $co=$this->company($u,$id,'report');$today=app(AccountingBusinessDate::class)->today($co);$month=$month?:substr($today,0,7);$from=$month.'-01';$to=min($today,CarbonImmutable::parse($from)->endOfMonth()->toDateString());
            if($from>$today||$from<'1900-01-01')throw ValidationException::withMessages(['month'=>'Select a current or past month.']);
            $data=DB::transaction(function()use($co,$id,$u,$from,$to){
                Company::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                $q=DB::table('manufacturing_material_issues as i')->join('production_receipts as r',function($j){$j->on('r.id','=','i.receipt_id')->on('r.company_id','=','i.company_id');})->join('products as p','p.id','=','r.product_id')->leftJoin('product_variants as v','v.id','=','r.product_variant_id')->join('units as un','un.id','=','r.unit_id')->join('manufacturing_order_boms as ob','ob.id','=','i.order_bom_id')->join('manufacturing_orders as o','o.id','=','ob.order_id')->where('i.company_id',$id)->where('i.status','posted')->where('r.status','posted')->whereBetween('i.document_date',[$from,$to]);
                $rows=(clone $q)->select('i.*','r.number as receipt_number','p.name as product_name','v.name as variant_name','un.short_name as unit_name','o.number as order_number')->orderByDesc('i.id')->paginate(30)->withQueryString();
                $rows->through(fn($i)=>[...(array)$i,'variance'=>bcsub((string)$i->actual_amount,(string)$i->estimated_amount,2),'reference_margin'=>bcsub((string)$i->reference_revenue,(string)$i->actual_amount,2)]);
                $totals=[];foreach((clone $q)->select('i.currency_code','i.estimated_amount','i.actual_amount','i.gl_amount','i.conversion_amount','i.reference_revenue')->cursor() as $i){
                    $a=$totals[$i->currency_code]??array_fill_keys(['estimated','actual','materials','conversion','reference_revenue'],'0.00');
                    foreach(['estimated'=>'estimated_amount','actual'=>'actual_amount','materials'=>'gl_amount','conversion'=>'conversion_amount','reference_revenue'=>'reference_revenue'] as $k=>$f)$a[$k]=bcadd($a[$k],(string)$i->$f,2);
                    $a['variance']=bcsub($a['actual'],$a['estimated'],2);$a['reference_margin']=bcsub($a['reference_revenue'],$a['actual'],2);$totals[$i->currency_code]=$a;
                }
                $profit=null;if($u->can('erp.profit-loss.view')){$source=app(AccountingLedgerReader::class)->profitSource($u,$id,['from'=>$from,'to'=>$to]);$profit=['currency'=>$source['currency'],...app(AccountingProfitLossContract::class)->project($source['accounts'],$source['period_opening_movements'])];}
                return ['rows'=>$rows,'totals'=>$totals,'profit'=>$profit,'from'=>$from,'to'=>$to];
            });
        }
        return Inertia::render('ERP/Inventory/ManufacturingBoms/Report',['companies'=>$companies,'companyId'=>$id,'month'=>$month,'data'=>$data,'permissions'=>$this->access($u)]);
    }
}
