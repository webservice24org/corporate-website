<?php
declare(strict_types=1);
namespace App\Http\Controllers\ERP\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ERP\Accounting\AccountingBusinessDate;
use App\Services\ERP\Manufacturing\PlanningQuantities;
use App\Services\ERP\Manufacturing\ProductionPlanningService as Service;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

final class ProductionPlanningController extends Controller
{
    public function __construct(private readonly Service $service,private readonly AccountingBusinessDate $dates) {}
    private function actor(Request $r): User { $u=$r->user();abort_unless($u instanceof User && $u->can(Service::PERMISSION.'view'),403);return $u; }
    private function companies(User $u) { return Company::query()->when(!$u->hasRole('super-admin'),fn($q)=>$q->whereIn('id',$u->employee()->select('company_id'))); }
    private function scope(User $u,string $table) { return DB::table($table)->whereIn('company_id',$this->companies($u)->select('id')); }
    private function find(User $u,string $table,int $id): object {
        $row=$this->scope($u,$table)->where('id',$id)->first()??abort(404);
        $this->service->authorize($u,(int)$row->company_id);
        return $row;
    }
    private function permissions(User $u): array {
        return ['manage'=>$u->can(Service::PERMISSION.'manage'),'release'=>$u->can(Service::PERMISSION.'release'),'receive'=>$u->can(Service::PERMISSION.'receive')&&$u->can('erp.production-receipts.create')&&$u->can('erp.production-receipts.view'),'receipts'=>$u->can('erp.production-receipts.view'),'costs'=>$u->can('erp.manufacturing-costs.manage')&&$u->can('erp.profit-loss.view')];
    }
    private function companyOptions(User $u,bool $active=false) { return $this->companies($u)->when($active,fn($q)=>$q->where('status','active'))->orderBy('name')->get(['id','name','currency_code','timezone','status']); }
    private function datesFor(User $u): array {
        return $this->companies($u)->get()->mapWithKeys(fn($c)=>[$c->id=>$this->dates->today($c)])->all();
    }
    private function lineQuery() {
        return DB::table('production_plan_lines as l')->join('products as product','product.id','=','l.product_id')
            ->leftJoin('product_variants as variant','variant.id','=','l.product_variant_id')
            ->join('warehouses as w','w.id','=','l.warehouse_id')->join('units as u','u.id','=','l.unit_id')
            ->select('l.*','product.name as product_name','variant.name as variant_name','w.name as warehouse_name','u.short_name as unit_name','u.decimal_places');
    }
    private function orderQuery(User $actor) {
        return DB::table('manufacturing_orders as o')->join('production_plans as p',function($j){$j->on('p.id','=','o.plan_id')->on('p.company_id','=','o.company_id');})
            ->join('production_plan_lines as l',function($j){$j->on('l.id','=','o.plan_line_id')->on('l.plan_id','=','o.plan_id')->on('l.company_id','=','o.company_id');})
            ->join('companies as c','c.id','=','o.company_id')->join('products as product','product.id','=','l.product_id')->leftJoin('product_variants as variant','variant.id','=','l.product_variant_id')
            ->join('warehouses as w','w.id','=','l.warehouse_id')->join('units as u','u.id','=','l.unit_id')
            ->whereIn('o.company_id',$this->companies($actor)->select('id'))
            ->select('o.*','p.title as plan_title','p.number as plan_number','c.name as company_name','product.name as product_name','variant.name as variant_name','w.name as warehouse_name','u.short_name as unit_name','u.decimal_places','l.product_id','l.product_variant_id','l.warehouse_id','l.unit_id');
    }
    private function filters(Request $r,User $actor,bool $orders=false): array {
        $statuses=$orders?'draft,released,in_progress,completed,closed_short,cancelled':'draft,released,completed,closed_short,cancelled';
        $f=$r->validate(['company_id'=>'nullable|integer|min:1','status'=>'nullable|in:'.$statuses,'search'=>'nullable|string|max:100','from'=>'nullable|date_format:Y-m-d','to'=>'nullable|date_format:Y-m-d','priority'=>'nullable|in:low,normal,high,urgent','plan_id'=>'nullable|integer|min:1']);
        if(isset($f['company_id']))$this->service->authorize($actor,(int)$f['company_id']);
        if(isset($f['from'],$f['to'])&&$f['from']>$f['to'])throw ValidationException::withMessages(['to'=>'End of schedule filter must not precede start.']);
        if($orders && isset($f['plan_id']))$this->find($actor,'production_plans',(int)$f['plan_id']);
        return $f;
    }

    public function plans(Request $r) {
        $actor=$this->actor($r);$f=$this->filters($r,$actor);
        $q=DB::table('production_plans as p')->join('companies as c','c.id','=','p.company_id')->whereIn('p.company_id',$this->companies($actor)->select('id'))
            ->select('p.*','c.name as company_name')
            ->selectSub(DB::table('production_plan_lines as l')->whereColumn('l.plan_id','p.id')->whereColumn('l.company_id','p.company_id')->selectRaw('COUNT(*)'),'line_count')
            ->selectSub(DB::table('manufacturing_orders as o')->whereColumn('o.plan_id','p.id')->whereColumn('o.company_id','p.company_id')->selectRaw('COUNT(*)'),'order_count');
        foreach(['company_id','status'] as $key)if(!empty($f[$key]))$q->where('p.'.$key,$f[$key]);
        if(!empty($f['search']))$q->where(fn($x)=>$x->where('p.title','like','%'.$f['search'].'%')->orWhere('p.number','like','%'.$f['search'].'%'));
        if(!empty($f['from']))$q->where('p.ends_on','>=',$f['from']);if(!empty($f['to']))$q->where('p.starts_on','<=',$f['to']);
        $today=$this->datesFor($actor);
        $plans=$q->orderByDesc('p.id')->paginate(25)->withQueryString();
        $plans->through(fn($p)=>[...(array)$p,'overdue'=>in_array($p->status,['draft','released'],true)&&$p->ends_on<($today[$p->company_id]??$p->ends_on)]);
        return Inertia::render('ERP/Inventory/ProductionPlanning/Plans',['plans'=>$plans,'companies'=>$this->companyOptions($actor),'filters'=>$f,'permissions'=>$this->permissions($actor)]);
    }
    public function orders(Request $r) {
        $actor=$this->actor($r);$f=$this->filters($r,$actor,true);$today=$this->datesFor($actor);
        $q=$this->orderQuery($actor);
        foreach(['company_id','status','priority','plan_id'] as $key)if(!empty($f[$key]))$q->where('o.'.$key,$f[$key]);
        if(!empty($f['search']))$q->where(fn($x)=>$x->where('o.number','like','%'.$f['search'].'%')->orWhere('p.title','like','%'.$f['search'].'%')->orWhere('product.name','like','%'.$f['search'].'%')->orWhere('o.work_centre','like','%'.$f['search'].'%'));
        if(!empty($f['from']))$q->where('o.ends_on','>=',$f['from']);if(!empty($f['to']))$q->where('o.starts_on','<=',$f['to']);
        $page=DB::transaction(function()use($q,$today){
            $page=$q->orderBy('o.starts_on')->orderByDesc('o.id')->paginate(25)->withQueryString();
            $page->through(function($o)use($today){$p=$this->service->progress($o);return [...(array)$o,'posted'=>$p['posted'],'draft'=>$p['draft'],'remaining'=>$p['remaining'],'percent'=>$p['percent'],'overdue'=>in_array($o->status,PlanningQuantities::ACTIVE,true)&&$o->ends_on<($today[$o->company_id]??$o->ends_on)];});
            return $page;
        });
        return Inertia::render('ERP/Inventory/ProductionPlanning/Orders',['orders'=>$page,'companies'=>$this->companyOptions($actor),'filters'=>$f,'permissions'=>$this->permissions($actor)]);
    }

    private function catalog(User $actor,?int $company,string $search,array $selected=[]): array
    {
        if($company===null)return ['products'=>[],'warehouses'=>[],'truncated'=>false];
        $this->service->authorize($actor,$company,'manage');
        $query=Product::query()->where('company_id',$company)->where('is_active',true)->where('product_type','physical')->where('track_inventory',true)
            ->whereHas('unit',fn($q)=>$q->where('company_id',$company)->where('is_active',true));
        $products=(clone $query)->when($search!=='',fn($q)=>$q->where(fn($x)=>$x->where('name','like','%'.$search.'%')->orWhere('product_code','like','%'.$search.'%')))
            ->with(['variants'=>fn($q)=>$q->where('is_active',true)->select('id','product_id','name'),'unit:id,short_name,decimal_places'])->orderBy('name')->limit(251)->get(['id','name','product_code','unit_id','has_variants']);
        $truncated=$products->count()>250;$products=$products->take(250);
        if($selected)$products=$products->merge((clone $query)->whereIn('id',$selected)->with(['variants'=>fn($q)=>$q->where('is_active',true)->select('id','product_id','name'),'unit:id,short_name,decimal_places'])->get(['id','name','product_code','unit_id','has_variants']))->unique('id')->values();
        return ['products'=>$products->values(),'warehouses'=>Warehouse::query()->where('company_id',$company)->where('is_active',true)->orderBy('name')->get(['id','name','code']),'truncated'=>$truncated];
    }
    private function planForm(Request $r,?int $id=null) {
        $actor=$this->actor($r);abort_unless($actor->can(Service::PERMISSION.'manage'),403);
        $d=$r->validate(['company_id'=>'nullable|integer|min:1','search'=>'nullable|string|max:100']);
        $companies=$this->companyOptions($actor,true);$p=$id===null?null:$this->find($actor,'production_plans',$id);
        if($p && $p->status!=='draft')abort(403,'Only draft plans can be edited.');
        $company=$p?(int)$p->company_id:(isset($d['company_id'])?(int)$d['company_id']:($companies->count()===1?(int)$companies->first()->id:null));
        if($company!==null)$this->service->authorize($actor,$company,'manage');
        $lines=$p?DB::table('production_plan_lines')->where('company_id',$company)->where('plan_id',$id)->orderBy('id')->get():collect();
        $selected=$lines->pluck('product_id')->all();
        return Inertia::render('ERP/Inventory/ProductionPlanning/PlanForm',['plan'=>$p,'lines'=>$lines,'companyId'=>$company,'companies'=>$companies,'search'=>$d['search']??'','today'=>$company===null?null:$this->dates->today(Company::query()->findOrFail($company)),...$this->catalog($actor,$company,$d['search']??'',$selected)]);
    }
    public function createPlan(Request $r){return $this->planForm($r);}
    public function editPlan(Request $r,int $plan){return $this->planForm($r,$plan);}
    public function storePlan(Request $r) {
        $id=$this->service->savePlan($this->actor($r),$r->all());return redirect()->route('erp.inventory.production-plans.show',$id)->with('success','Draft production plan created.');
    }
    public function updatePlan(Request $r,int $plan) {
        $actor=$this->actor($r);$p=$this->find($actor,'production_plans',$plan);
        $this->service->savePlan($actor,[...$r->all(),'company_id'=>(int)$p->company_id],$plan);
        return redirect()->route('erp.inventory.production-plans.show',$plan)->with('success','Draft plan updated.');
    }
    private function logs(int $company,int $plan,?int $order=null) {
        return DB::table('manufacturing_planning_logs as l')->join('users as u','u.id','=','l.actor_id')->where('l.company_id',$company)->where('l.plan_id',$plan)
            ->when($order!==null,fn($q)=>$q->where('l.order_id',$order))->orderByDesc('l.id')->limit(50)->get(['l.id','l.action','l.reason','l.created_at','u.name as actor_name']);
    }
    public function showPlan(Request $r,int $plan) {
        $actor=$this->actor($r);
        $data=DB::transaction(function()use($actor,$plan){
            $p=$this->find($actor,'production_plans',$plan);$company=Company::query()->findOrFail($p->company_id);
            $lines=$this->lineQuery()->where('l.company_id',$p->company_id)->where('l.plan_id',$plan)->orderBy('l.id')->get()->map(fn($l)=>[...(array)$l,...$this->service->lineProgress($l)]);
            $orders=$this->orderQuery($actor)->where('o.company_id',$p->company_id)->where('o.plan_id',$plan)->orderByDesc('o.id')->limit(25)->get();
            return ['plan'=>[...(array)$p,'company_name'=>$company->name],'lines'=>$lines,'orders'=>$orders,'today'=>$this->dates->today($company),'logs'=>$this->logs((int)$p->company_id,$plan)];
        });
        return Inertia::render('ERP/Inventory/ProductionPlanning/PlanShow',[...$data,'permissions'=>$this->permissions($actor)]);
    }
    public function changePlan(Request $r,int $plan,string $action) {
        $actor=$this->actor($r);$p=$this->find($actor,'production_plans',$plan);$d=$r->validate(['revision'=>'required|integer|min:1','reason'=>'nullable|string|max:2000']);
        $this->service->transitionPlan($actor,(int)$p->company_id,$plan,(int)$d['revision'],$action,$d['reason']??null);
        return redirect()->route('erp.inventory.production-plans.show',$plan)->with('success','Plan status updated.');
    }

    private function orderForm(Request $r,?int $id=null) {
        $actor=$this->actor($r);abort_unless($actor->can(Service::PERMISSION.'manage'),403);
        $d=$r->validate(['plan_id'=>$id===null?'required|integer|min:1':'nullable|integer','line_id'=>$id===null?'required|integer|min:1':'nullable|integer']);
        $o=$id===null?null:$this->find($actor,'manufacturing_orders',$id);
        if($o&&$o->status!=='draft')abort(403,'Only draft orders can be edited.');
        $p=$this->find($actor,'production_plans',(int)($o->plan_id??$d['plan_id']));
        if($p->status!=='released')abort(403,'Orders require a released plan.');
        $l=$this->lineQuery()->where('l.company_id',$p->company_id)->where('l.plan_id',$p->id)->where('l.id',(int)($o->plan_line_id??$d['line_id']))->first()??abort(404);
        $progress=$this->service->lineProgress($l,$id);
        $employees=Employee::query()->where('company_id',$p->company_id)->where('employment_status','active')->orderBy('employee_number')->get()->map(fn($e)=>['id'=>$e->id,'name'=>$e->full_name,'number'=>$e->employee_number]);
        return Inertia::render('ERP/Inventory/ProductionPlanning/OrderForm',['order'=>$o,'plan'=>$p,'line'=>[...(array)$l,...$progress],'employees'=>$employees]);
    }
    public function createOrder(Request $r){return $this->orderForm($r);}
    public function editOrder(Request $r,int $order){return $this->orderForm($r,$order);}
    public function storeOrder(Request $r) {
        $id=$this->service->saveOrder($this->actor($r),$r->all());return redirect()->route('erp.inventory.manufacturing-orders.show',$id)->with('success','Manufacturing order draft created. Its quantity is reserved against the plan.');
    }
    public function updateOrder(Request $r,int $order) {
        $actor=$this->actor($r);$o=$this->find($actor,'manufacturing_orders',$order);
        $this->service->saveOrder($actor,[...$r->all(),'company_id'=>(int)$o->company_id],$order);
        return redirect()->route('erp.inventory.manufacturing-orders.show',$order)->with('success','Draft order updated.');
    }
    public function showOrder(Request $r,int $order) {
        $actor=$this->actor($r);$perms=$this->permissions($actor);
        $data=DB::transaction(function()use($actor,$order,$perms){
            $o=$this->orderQuery($actor)->where('o.id',$order)->first()??abort(404);$this->service->authorize($actor,(int)$o->company_id);
            $p=$this->service->progress($o);$company=Company::query()->findOrFail($o->company_id);
            $e=$o->supervisor_id?Employee::query()->where('company_id',$o->company_id)->find($o->supervisor_id):null;
            $p['receipts']=$p['receipts']->map(fn($r)=>['id'=>$r->id,'batch_number'=>$r->batch_number,'number'=>$r->number,'quantity'=>$r->quantity,'status'=>$r->status,'document_date'=>$r->document_date,...($perms['receipts']?['gl_amount'=>$r->gl_amount,'currency_code'=>$r->currency_code]:[])]);
            if(!$perms['receipts'])unset($p['posted_value']);
            $bom=DB::table('manufacturing_order_boms as ob')->join('manufacturing_boms as b','b.id','=','ob.bom_id')->where('ob.company_id',$o->company_id)->where('ob.order_id',$o->id)->first(['b.id','b.number','b.title']);
            return ['order'=>[...(array)$o,'supervisor_name'=>$e?->full_name],'bom'=>$actor->can('erp.manufacturing-boms.view')?$bom:null,'progress'=>$p,'today'=>$this->dates->today($company),'logs'=>$this->logs((int)$o->company_id,(int)$o->plan_id,$order)];
        });
        return Inertia::render('ERP/Inventory/ProductionPlanning/OrderShow',[...$data,'permissions'=>$perms]);
    }
    public function changeOrder(Request $r,int $order,string $action) {
        $actor=$this->actor($r);$o=$this->find($actor,'manufacturing_orders',$order);
        $d=$r->validate(['revision'=>'required|integer|min:1','reason'=>'nullable|string|max:2000','expected_posted'=>'nullable|string|max:25']);
        $this->service->transitionOrder($actor,(int)$o->company_id,$order,(int)$d['revision'],$action,$d['reason']??null,$d['expected_posted']??null);
        return redirect()->route('erp.inventory.manufacturing-orders.show',$order)->with('success','Order status updated. No stock or ledger entry was created by this status change.');
    }
    public function receipt(Request $r,int $order) {
        $actor=$this->actor($r);$o=$this->find($actor,'manufacturing_orders',$order);
        $receipt=$this->service->createReceipt($actor,(int)$o->company_id,$order,$r->all());
        return redirect()->route('erp.inventory.production-receipts.show',$receipt->id)->with('success','Linked production batch draft created. Review and post it through the existing receipt workflow.');
    }
}
