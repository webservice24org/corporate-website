<?php
declare(strict_types=1);

namespace App\Services\ERP\Manufacturing;

use App\Models\Company;
use App\Models\Employee;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductionReceipt;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ERP\Accounting\Source\AccountingSourceCompanyScope;
use App\Services\ERP\Purchase\PurchaseCompanyAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Operational planning only. Every write is serialized by the same company
 * parent lock as Phase 1 receipt posting. The existing receipt service is the
 * sole stock/accounting writer; linked quantities are projected, never posted twice.
 */
final class ProductionPlanningService
{
    public const PERMISSION='erp.production-planning.';
    public function __construct(private readonly PurchaseCompanyAccess $access,private readonly AccountingSourceCompanyScope $scope,private readonly ProductionReceiptService $receipts) {}

    private function fail(string $message,string $field='planning'): never { throw ValidationException::withMessages([$field=>$message]); }
    public function authorize(User $actor,int $company,string $action='view'): void
    {
        $this->access->authorize($actor,$company,self::PERMISSION.'view');
        if($action!=='view')$this->access->authorize($actor,$company,self::PERMISSION.$action);
    }
    private function plan(int $company,int $id): object {
        return DB::table('production_plans')->where('company_id',$company)->where('id',$id)->lockForUpdate()->first()??abort(404);
    }
    private function order(int $company,int $id): object {
        return DB::table('manufacturing_orders')->where('company_id',$company)->where('id',$id)->lockForUpdate()->first()??abort(404);
    }
    private function line(int $company,int $plan,int $line): object {
        return DB::table('production_plan_lines')->where('company_id',$company)->where('plan_id',$plan)->where('id',$line)->lockForUpdate()->first()??abort(404);
    }
    private function revision(object $row,int $revision): void {
        if((int)$row->revision!==$revision)$this->fail('This document changed. Reload it before continuing.','revision');
    }
    private function log(User $actor,int $company,int $plan,?int $order,string $action,?string $reason,array $details=[]): void
    {
        DB::table('manufacturing_planning_logs')->insert(['company_id'=>$company,'plan_id'=>$plan,'order_id'=>$order,'actor_id'=>$actor->id,'action'=>$action,'reason'=>$reason,'details'=>json_encode($details,JSON_THROW_ON_ERROR),'created_at'=>now()]);
    }
    /** Validate current catalog and immutable base-unit identity within the company transaction. */
    private function catalog(int $company,int $warehouseId,int $productId,?int $variantId,mixed $qty,?int $expectedUnit=null): array
    {
        Warehouse::query()->where('company_id',$company)->where('is_active',true)->lockForUpdate()->findOrFail($warehouseId);
        $product=Product::query()->where('company_id',$company)->where('is_active',true)->lockForUpdate()->findOrFail($productId);
        if(!$product->isStockItem()||!$product->unit_id||(bool)$product->has_variants!==($variantId!==null))$this->fail('Choose a stocked physical product with its required variant and base unit.','product_id');
        if($variantId!==null)ProductVariant::query()->where('product_id',$productId)->where('is_active',true)->lockForUpdate()->findOrFail($variantId);
        $unit=Unit::query()->where('company_id',$company)->where('is_active',true)->lockForUpdate()->findOrFail($product->unit_id);
        if($expectedUnit!==null && $expectedUnit!==(int)$unit->id)$this->fail('The original product base unit changed. Cancel the unstarted order or short-close it for a reviewed new plan.','product_id');
        return ['unit_id'=>(int)$unit->id,'quantity'=>PlanningQuantities::quantity($qty,(int)$unit->decimal_places)];
    }
    private function currentLine(object $l,mixed $qty): string
    {
        return $this->catalog((int)$l->company_id,(int)$l->warehouse_id,(int)$l->product_id,$l->product_variant_id===null?null:(int)$l->product_variant_id,$qty,(int)$l->unit_id)['quantity'];
    }

    public function savePlan(User $actor,array $input,?int $planId=null): int
    {
        $d=Validator::make($input,[
            'company_id'=>'required|integer|min:1','revision'=>$planId===null?'prohibited':'required|integer|min:1','title'=>'required|string|max:180','starts_on'=>'required|date_format:Y-m-d|after_or_equal:1900-01-01','ends_on'=>'required|date_format:Y-m-d|after_or_equal:starts_on','notes'=>'nullable|string|max:3000',
            'lines'=>'required|array|min:1|max:50','lines.*'=>'required|array:warehouse_id,product_id,product_variant_id,target_quantity',
            'lines.*.warehouse_id'=>'required|integer|min:1','lines.*.product_id'=>'required|integer|min:1','lines.*.product_variant_id'=>'nullable|integer|min:1','lines.*.target_quantity'=>'required|string',
        ])->validate();
        $company=(int)$d['company_id'];$this->authorize($actor,$company,'manage');
        return DB::transaction(function()use($actor,$d,$company,$planId){
            $this->scope->lock($actor,$company);
            $attributes=['title'=>trim($d['title']),'starts_on'=>$d['starts_on'],'ends_on'=>$d['ends_on'],'notes'=>$d['notes']??null,'updated_at'=>now()];
            if($attributes['title']==='')$this->fail('Enter a production plan title.','title');
            $lines=[];$seen=[];
            foreach($d['lines'] as $l){
                $warehouse=(int)$l['warehouse_id'];$product=(int)$l['product_id'];$variant=isset($l['product_variant_id'])?(int)$l['product_variant_id']:null;
                $key=$warehouse.':'.$product.':'.($variant??0);
                if(isset($seen[$key]))$this->fail('Combine repeated product / variant / warehouse targets into a single line.','lines');
                $seen[$key]=true;
                $c=$this->catalog($company,$warehouse,$product,$variant,$l['target_quantity']);
                $lines[]=['company_id'=>$company,'warehouse_id'=>$warehouse,'product_id'=>$product,'product_variant_id'=>$variant,'unit_id'=>$c['unit_id'],'target_quantity'=>$c['quantity']];
            }
            $before=[];
            if($planId===null){
                $id=DB::table('production_plans')->insertGetId(['company_id'=>$company,'number'=>'PP-'.Str::ulid(),'created_by'=>$actor->id,'status'=>'draft','revision'=>1,'created_at'=>now(),...$attributes]);
            }else{
                $p=$this->plan($company,$planId);$this->revision($p,(int)$d['revision']);
                if($p->status!=='draft'||DB::table('manufacturing_orders')->where('company_id',$company)->where('plan_id',$planId)->exists())$this->fail('Only a draft plan without orders may be edited.');
                $id=$planId;$before=['title'=>$p->title,'starts_on'=>$p->starts_on,'ends_on'=>$p->ends_on,'notes'=>$p->notes,'lines'=>DB::table('production_plan_lines')->where('company_id',$company)->where('plan_id',$id)->get()->all()];
                DB::table('production_plans')->where('company_id',$company)->where('id',$id)->update([...$attributes,'revision'=>$p->revision+1]);
                DB::table('production_plan_lines')->where('company_id',$company)->where('plan_id',$id)->delete();
            }
            foreach($lines as $line)DB::table('production_plan_lines')->insert([...$line,'plan_id'=>$id,'created_at'=>now(),'updated_at'=>now()]);
            $this->log($actor,$company,(int)$id,null,$planId===null?'plan_created':'plan_updated',null,['before'=>$before,'after'=>[...$attributes,'lines'=>$lines]]);
            return (int)$id;
        });
    }

    /** Linked receipts are immutable under V2 and may only be posted/cancelled by its native workflow. */
    public function progress(object $order,?object $line=null,bool $lock=false): array
    {
        $line??=DB::table('production_plan_lines')->where('company_id',$order->company_id)->where('plan_id',$order->plan_id)->where('id',$order->plan_line_id)->first()??abort(404);
        $rows=DB::table('manufacturing_order_receipts as link')->join('production_receipts as r','r.id','=','link.receipt_id')
            ->where('link.company_id',$order->company_id)->where('link.order_id',$order->id)->orderBy('r.id')->when($lock,fn($q)=>$q->lockForUpdate())
            ->get(['r.id','r.company_id','r.number','r.batch_number','r.warehouse_id','r.product_id','r.product_variant_id','r.unit_id','r.quantity','r.status','r.document_date','r.currency_code','r.gl_amount','r.stock_movement_id','r.posted_at','r.posted_by']);
        $posted='0.0000';$draft='0.0000';$postedValue=[];
        foreach($rows as $r){
            if((int)$r->company_id!==(int)$order->company_id||(int)$r->product_id!==(int)$line->product_id||(int)$r->warehouse_id!==(int)$line->warehouse_id||(int)$r->unit_id!==(int)$line->unit_id||($r->product_variant_id===null?null:(int)$r->product_variant_id)!==($line->product_variant_id===null?null:(int)$line->product_variant_id))$this->fail('A linked receipt does not match the order identity. Review the document.');
            $q=PlanningQuantities::quantity((string)$r->quantity,4);
            if($r->status==='posted'){
                if(!$r->stock_movement_id||!$r->posted_at||!$r->posted_by)$this->fail('A posted receipt lacks native posting evidence.');
                $posted=bcadd($posted,$q,4);$postedValue[$r->currency_code]=bcadd($postedValue[$r->currency_code]??'0.00',(string)$r->gl_amount,2);
            }elseif(in_array($r->status,['draft','cancelled'],true)){
                if($r->stock_movement_id||$r->posted_at||$r->posted_by)$this->fail('An unposted receipt has unexpected posting evidence.');
                if($r->status==='draft')$draft=bcadd($draft,$q,4);
            }else $this->fail('A linked receipt has an unknown status.');
        }
        $remaining=PlanningQuantities::available((string)$order->target_quantity,$posted);
        $available=PlanningQuantities::reserve((string)$order->target_quantity,$posted,$draft);
        if(in_array($order->status,['draft','released'],true)&&(bccomp($draft,'0',4)!==0||bccomp($posted,'0',4)!==0))$this->fail('An unstarted order unexpectedly has active receipt quantities.');
        if(in_array($order->status,PlanningQuantities::TERMINAL,true) && bccomp($draft,'0',4)!==0)$this->fail('A terminal order still has unposted receipt drafts.');
        return ['posted'=>$posted,'draft'=>$draft,'remaining'=>$remaining,'available'=>$available,'receipts'=>$rows,'posted_value'=>$postedValue,'percent'=>(int)bcdiv(bcmul($posted,'100',4),(string)$order->target_quantity,0)];
    }

    public function lineProgress(object $line,?int $excludeOrder=null,bool $lock=false): array
    {
        $orders=DB::table('manufacturing_orders')->where('company_id',$line->company_id)->where('plan_id',$line->plan_id)->where('plan_line_id',$line->id)->orderBy('id')->when($lock,fn($q)=>$q->lockForUpdate())->get();
        $committed='0.0000';$posted='0.0000';$open=0;
        foreach($orders as $order){
            if($excludeOrder!==null && (int)$order->id===$excludeOrder)continue;
            $p=$this->progress($order,$line,$lock);
            $committed=bcadd($committed,PlanningQuantities::orderCommitment($order->status,(string)$order->target_quantity,$p['posted']),4);
            $posted=bcadd($posted,$p['posted'],4);
            if(in_array($order->status,PlanningQuantities::ACTIVE,true))$open++;
        }
        return ['committed'=>$committed,'posted'=>$posted,'remaining'=>PlanningQuantities::available((string)$line->target_quantity,$committed),'unproduced'=>PlanningQuantities::available((string)$line->target_quantity,$posted),'open_orders'=>$open,'orders'=>$orders->count()];
    }

    public function transitionPlan(User $actor,int $company,int $id,int $revision,string $action,?string $reason): void
    {
        $this->authorize($actor,$company,'release');
        DB::transaction(function()use($actor,$company,$id,$revision,$action,$reason){
            $this->scope->lock($actor,$company);$p=$this->plan($company,$id);$this->revision($p,$revision);
            $lines=DB::table('production_plan_lines')->where('company_id',$company)->where('plan_id',$id)->orderBy('id')->lockForUpdate()->get();
            if($lines->isEmpty())$this->fail('A plan requires at least one production target.');
            $from=$p->status;$changes=[];
            if($action==='release'){
                if($from!=='draft')$this->fail('Only a draft plan may be released.');
                foreach($lines as $line)$this->currentLine($line,(string)$line->target_quantity);
                $changes=['status'=>'released','released_at'=>now(),'released_by'=>$actor->id];
            }elseif(in_array($action,['complete','close_short','cancel'],true)){
                if(!in_array($from,['draft','released'],true))$this->fail('This plan is already final.');
                if($action!=='cancel'&&$from!=='released')$this->fail('Release the plan before closing.');
                $short=false;$hasPosted=false;
                foreach($lines as $l){
                    $s=$this->lineProgress($l,null,true);
                    if($s['open_orders']>0)$this->fail('Close or cancel every open manufacturing order first.');
                    if(bccomp($s['unproduced'],'0',4)>0)$short=true;
                    if(bccomp($s['posted'],'0',4)>0)$hasPosted=true;
                }
                if($action==='cancel'&&$hasPosted)$this->fail('A plan with posted production cannot be cancelled.');
                if($action==='complete'&&$short)$this->fail('Not all plan targets were produced; use short close with a reason.');
                if($action==='close_short'&&(!$short||!$hasPosted))$this->fail('Use short close only for a partially fulfilled plan. Cancel an unused plan.');
                if($action!=='complete'&&trim((string)$reason)==='')$this->fail('A reason is required for cancellation or short closure.','reason');
                $changes=['status'=>match($action){'complete'=>'completed','close_short'=>'closed_short','cancel'=>'cancelled'},'closed_at'=>now(),'closed_by'=>$actor->id,'closure_reason'=>$reason];
            }else $this->fail('Unknown plan transition.');
            DB::table('production_plans')->where('company_id',$company)->where('id',$id)->update([...$changes,'revision'=>$revision+1,'updated_at'=>now()]);
            $this->log($actor,$company,$id,null,'plan_'.$action,$reason,['from'=>$from,'to'=>$changes['status']]);
        });
    }

    public function saveOrder(User $actor,array $input,?int $orderId=null): int
    {
        $d=Validator::make($input,[
            'company_id'=>'required|integer|min:1','plan_id'=>$orderId===null?'required|integer|min:1':'prohibited','plan_line_id'=>$orderId===null?'required|integer|min:1':'prohibited','revision'=>$orderId===null?'prohibited':'required|integer|min:1',
            'target_quantity'=>'required|string','starts_on'=>'required|date_format:Y-m-d|after_or_equal:1900-01-01','ends_on'=>'required|date_format:Y-m-d|after_or_equal:starts_on','priority'=>'required|in:low,normal,high,urgent','work_centre'=>'nullable|string|max:120','supervisor_id'=>'nullable|integer|min:1','notes'=>'nullable|string|max:3000',
        ])->validate();
        $company=(int)$d['company_id'];$this->authorize($actor,$company,'manage');
        return DB::transaction(function()use($actor,$company,$d,$orderId){
            $this->scope->lock($actor,$company);$existing=$orderId===null?null:$this->order($company,$orderId);
            if($existing){
                $this->revision($existing,(int)$d['revision']);
                if($existing->status!=='draft')$this->fail('Only draft manufacturing orders can be edited.');
            }
            $p=$this->plan($company,(int)($existing->plan_id??$d['plan_id']));
            if($p->status!=='released')$this->fail('Manufacturing orders require a released production plan.');
            $l=$this->line($company,(int)$p->id,(int)($existing->plan_line_id??$d['plan_line_id']));
            $quantity=$this->currentLine($l,$d['target_quantity']);$balance=$this->lineProgress($l,$orderId,true);
            if(bccomp($quantity,$balance['remaining'],4)>0)$this->fail('Order quantity exceeds the unallocated plan target ('.$balance['remaining'].').','target_quantity');
            if($d['starts_on']<$p->starts_on||$d['ends_on']>$p->ends_on)$this->fail('Order schedule must fit the released plan date range.','starts_on');
            $supervisor=isset($d['supervisor_id'])?(int)$d['supervisor_id']:null;
            if($supervisor!==null)Employee::query()->where('company_id',$company)->where('employment_status','active')->findOrFail($supervisor);
            $fields=['target_quantity'=>$quantity,'starts_on'=>$d['starts_on'],'ends_on'=>$d['ends_on'],'priority'=>$d['priority'],'work_centre'=>$d['work_centre']??null,'supervisor_id'=>$supervisor,'notes'=>$d['notes']??null,'updated_at'=>now()];
            if(!$existing)$id=DB::table('manufacturing_orders')->insertGetId(['company_id'=>$company,'plan_id'=>$p->id,'plan_line_id'=>$l->id,'number'=>'MO-'.Str::ulid(),'status'=>'draft','revision'=>1,'created_by'=>$actor->id,'created_at'=>now(),...$fields]);
            else{$id=$orderId;DB::table('manufacturing_orders')->where('company_id',$company)->where('id',$id)->update([...$fields,'revision'=>$existing->revision+1]);}
            $this->log($actor,$company,(int)$p->id,(int)$id,$existing?'order_updated':'order_created',null,['before'=>$existing,'after'=>$fields]);
            return (int)$id;
        });
    }

    public function transitionOrder(User $actor,int $company,int $id,int $revision,string $action,?string $reason,?string $expectedPosted): void
    {
        $this->authorize($actor,$company,$action==='start'?'manage':'release');
        DB::transaction(function()use($actor,$company,$id,$revision,$action,$reason,$expectedPosted){
            $this->scope->lock($actor,$company);$o=$this->order($company,$id);$this->revision($o,$revision);
            $p=$this->plan($company,(int)$o->plan_id);$l=$this->line($company,(int)$p->id,(int)$o->plan_line_id);
            if($p->status!=='released')$this->fail('The production plan is not released.');
            $progress=$this->progress($o,$l,true);$from=$o->status;$changes=[];
            if($action==='release'){
                if($from!=='draft')$this->fail('Only a draft order can be released.');
                $this->currentLine($l,(string)$o->target_quantity);
                if($o->supervisor_id)Employee::query()->where('company_id',$company)->where('employment_status','active')->findOrFail($o->supervisor_id);
                app(ManufacturingBomService::class)->freeze($actor,$company,$o,$l);
                $changes=['status'=>'released','released_at'=>now(),'released_by'=>$actor->id];
            }elseif($action==='start'){
                if($from!=='released')$this->fail('Release the order before starting production.');
                $this->currentLine($l,(string)$o->target_quantity);
                app(ManufacturingBomService::class)->freeze($actor,$company,$o,$l);
                $changes=['status'=>'in_progress','started_at'=>now(),'started_by'=>$actor->id];
            }elseif(in_array($action,['complete','close_short','cancel'],true)){
                if(!in_array($from,PlanningQuantities::ACTIVE,true))$this->fail('This order is already final.');
                if(bccomp($progress['draft'],'0',4)!==0)$this->fail('Post or cancel all linked receipt drafts before closing or cancelling this order.');
                if($expectedPosted===null||!preg_match('/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/',$expectedPosted)||bccomp($expectedPosted,$progress['posted'],4)!==0)$this->fail('Posted quantity changed. Reload before closing.');
                if($action==='cancel'&&bccomp($progress['posted'],'0',4)!==0)$this->fail('An order with posted production cannot be cancelled.');
                if($action==='complete'&&($from!=='in_progress'||bccomp($progress['remaining'],'0',4)!==0))$this->fail('Complete only after the entire target is posted.');
                if($action==='close_short'&&($from!=='in_progress'||bccomp($progress['posted'],'0',4)<=0||bccomp($progress['remaining'],'0',4)<=0))$this->fail('Short close requires a partially produced order.');
                if($action!=='complete'&&trim((string)$reason)==='')$this->fail('A reason is required for cancellation or short closure.','reason');
                $changes=['status'=>match($action){'complete'=>'completed','close_short'=>'closed_short','cancel'=>'cancelled'},'closed_at'=>now(),'closed_by'=>$actor->id,'closure_reason'=>$reason];
            }else $this->fail('Unknown order transition.');
            DB::table('manufacturing_orders')->where('company_id',$company)->where('id',$id)->update([...$changes,'revision'=>$revision+1,'updated_at'=>now()]);
            $this->log($actor,$company,(int)$p->id,$id,'order_'.$action,$reason,['from'=>$from,'to'=>$changes['status'],'posted'=>$progress['posted']]);
        });
    }

    public function createReceipt(User $actor,int $company,int $id,array $input): ProductionReceipt
    {
        $this->authorize($actor,$company,'receive');
        $this->access->authorize($actor,$company,'erp.production-receipts.view');
        $this->access->authorize($actor,$company,'erp.production-receipts.create');
        $d=Validator::make($input,['quantity'=>'required|string','batch_number'=>['required','string','max:100','regex:/\S/u'],'notes'=>'nullable|string|max:1600'])->validate();
        return DB::transaction(function()use($actor,$company,$id,$d){
            $this->scope->lock($actor,$company);$o=$this->order($company,$id);
            $p=$this->plan($company,(int)$o->plan_id);$l=$this->line($company,(int)$p->id,(int)$o->plan_line_id);
            if($p->status!=='released'||$o->status!=='in_progress')$this->fail('Start a released manufacturing order before recording a batch.');
            $quantity=$this->currentLine($l,$d['quantity']);$progress=$this->progress($o,$l,true);
            if(bccomp($quantity,$progress['available'],4)>0)$this->fail('Quantity exceeds the unreserved order balance ('.$progress['available'].').','quantity');
            // Native V2 creates a draft only, validates cost, unit and batch uniqueness.
            // The surrounding transaction makes link creation and receipt creation atomic.
            $receipt=$this->receipts->create($actor,[
                'company_id'=>$company,'warehouse_id'=>(int)$l->warehouse_id,'product_id'=>(int)$l->product_id,'product_variant_id'=>$l->product_variant_id===null?null:(int)$l->product_variant_id,
                'batch_number'=>$d['batch_number'],'quantity'=>$quantity,'notes'=>'Manufacturing order '.$o->number.(!empty($d['notes'])?"\n".$d['notes']:''),
            ],$id);
            DB::table('manufacturing_order_receipts')->insert(['company_id'=>$company,'order_id'=>$id,'receipt_id'=>$receipt->id,'created_by'=>$actor->id,'created_at'=>now(),'updated_at'=>now()]);
            $this->log($actor,$company,(int)$p->id,$id,'receipt_draft_created',null,['receipt_id'=>$receipt->id,'quantity'=>$quantity,'batch_number'=>$receipt->batch_number]);
            return $receipt;
        });
    }
}
