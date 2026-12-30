<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Accounting\AccountingSourceEffect;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductionReceipt;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ERP\Manufacturing\ProductionReceiptService;
use App\Services\ERP\Purchase\PurchaseCompanyAccess;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class ProductionReceiptController extends Controller
{
    public function __construct(private readonly PurchaseCompanyAccess $access, private readonly ProductionReceiptService $service) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $companies = Company::query()->when(!$actor->hasRole('super-admin'), fn ($q) => $q->whereIn('id', $actor->employee()->select('company_id')))->orderBy('name')->get(['id','name','currency_code','status']);
        $filters = $request->validate(['company_id' => ['nullable','integer','min:1'], 'status' => ['nullable','in:draft,posted,cancelled'], 'search' => ['nullable','string','max:100'], 'month' => ['nullable','date_format:Y-m']]);
        $companyId = isset($filters['company_id']) ? (int) $filters['company_id'] : null;
        if ($companyId !== null) $this->access->authorize($actor, $companyId, 'erp.production-receipts.view');
        $query = ProductionReceipt::query()->whereIn('company_id', $companies->pluck('id'))->with(['product:id,name','variant:id,name','warehouse:id,name','company:id,name','unit:id,short_name']);
        if ($companyId !== null) $query->where('company_id', $companyId);
        if (!empty($filters['status'])) $query->where('status', $filters['status']);
        if (!empty($filters['search'])) $query->where(fn ($q) => $q->where('batch_number','like','%'.$filters['search'].'%')->orWhere('number','like','%'.$filters['search'].'%')->orWhereHas('product', fn ($p) => $p->where('name','like','%'.$filters['search'].'%')));
        if (!empty($filters['month'])) {
            $month = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $filters['month']);
            $query->whereBetween('document_date', [$month->toDateString(), $month->endOfMonth()->toDateString()]);
        }
        $totals = (clone $query)->where('status', 'posted')->reorder()->selectRaw('currency_code, COUNT(*) AS batches, SUM(gl_amount) AS total')->groupBy('currency_code')->toBase()->get();
        return Inertia::render('ERP/Inventory/ProductionReceipts/Index', [
            'totals' => $totals,
            'companies' => $companies, 'filters' => $filters, 'receipts' => $query->orderByDesc('id')->paginate(25)->withQueryString(),
            'canCreate' => $actor->can('erp.production-receipts.create'),
        ]);
    }

    public function create(Request $request): Response
    {
        $actor = $this->actor($request);
        $companies = Company::query()->where('status','active')->when(!$actor->hasRole('super-admin'), fn ($q) => $q->whereIn('id', $actor->employee()->select('company_id')))->orderBy('name')->get(['id','name','currency_code']);
        $selected = $request->validate(['company_id'=>['nullable','integer','min:1'],'search'=>['nullable','string','max:100']]);
        $companyId = isset($selected['company_id']) ? (int) $selected['company_id'] : ($companies->count() === 1 ? (int) $companies->first()->id : null);
        if ($companyId !== null) $this->access->authorize($actor, $companyId, 'erp.production-receipts.create');
        $products = $companyId === null ? [] : Product::query()->where('company_id',$companyId)->where('is_active',true)
            ->where('product_type','physical')->where('track_inventory',true)
            ->when(!empty($selected['search']), fn ($query) => $query->where(fn ($q) => $q->where('name','like','%'.$selected['search'].'%')->orWhere('product_code','like','%'.$selected['search'].'%')))
            ->with(['variants'=>fn ($q) => $q->where('is_active',true)->select('id','product_id','name','cost_price'), 'unit:id,short_name,decimal_places'])
            ->orderBy('name')->limit(200)->get(['id','name','product_code','unit_id','cost_price','has_variants'])->map(fn (Product $p) => [
                'id'=>$p->id, 'name'=>$p->name, 'product_code'=>$p->product_code, 'cost_price'=>$p->cost_price, 'has_variants'=>$p->has_variants, 'unit'=>$p->unit, 'variants'=>$p->variants,
            ]);
        return Inertia::render('ERP/Inventory/ProductionReceipts/Create', [
            'companies'=>$companies, 'companyId'=>$companyId, 'search'=>$selected['search'] ?? '',
            'products'=>$products,
            'warehouses'=>$companyId === null ? [] : Warehouse::query()->where('company_id',$companyId)->where('is_active',true)->orderBy('name')->get(['id','name','code']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'company_id'=>['required','integer','min:1'], 'warehouse_id'=>['required','integer','min:1'],
            'product_id'=>['required','integer','min:1'], 'product_variant_id'=>['nullable','integer','min:1'],
            'batch_number'=>['required','string','max:100','regex:/\S/u'], 'quantity'=>['required','string','regex:/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/'],
            'notes'=>['nullable','string','max:2000'],
        ]);
        $receipt = $this->service->create($this->actor($request), $data);
        return redirect()->route('erp.inventory.production-receipts.show',$receipt->id)->with('success','Production draft created. Stock and accounting are unchanged until posting.');
    }

    public function show(Request $request, int $receipt): Response
    {
        $actor = $this->actor($request);
        $document = $this->document($actor, $receipt, 'erp.production-receipts.view');
        $document->load(['product:id,name','variant:id,name','warehouse:id,name','company:id,name','unit:id,short_name']);
        $journalId = !$actor->can('erp.journal-entries.view') ? null : AccountingSourceEffect::query()->where('company_id',$document->company_id)
            ->where('source_kind','production_receipt')->where('source_id',$document->id)->where('event_kind','posted')->where('effect_kind','valuation')->value('journal_entry_id');
        return Inertia::render('ERP/Inventory/ProductionReceipts/Show', [
            'receipt'=>$document, 'journalId'=>$journalId, 'canPost'=>$actor->can('erp.production-receipts.post'), 'canCancel'=>$actor->can('erp.production-receipts.create'),
            'canMappings'=>$actor->can('erp.accounting-mappings.view'),
            'bomReviewUrl'=>$document->cost_source==='bom_estimate'&&$actor->can('erp.manufacturing-boms.view')&&$actor->can('erp.manufacturing-boms.review')?'/erp/inventory/manufacturing-boms/receipts/'.$document->id.'/review?company_id='.$document->company_id:null,
            'bomReviewed'=>$document->cost_source==='bom_estimate'&&\Illuminate\Support\Facades\DB::table('manufacturing_batch_cost_reviews')->where('company_id',$document->company_id)->where('receipt_id',$document->id)->exists(),
            'materialIssueId'=>$document->cost_source==='bom_actual'&&$actor->can('erp.manufacturing-boms.view')?\Illuminate\Support\Facades\DB::table('manufacturing_material_issues')->where('company_id',$document->company_id)->where('receipt_id',$document->id)->value('id'):null,
        ]);
    }

    public function post(Request $request, int $receipt): RedirectResponse
    {
        $actor = $this->actor($request);
        $document = $this->document($actor,$receipt,'erp.production-receipts.post');
        $this->service->post($actor,$document);
        return redirect()->route('erp.inventory.production-receipts.show',$receipt)->with('success','Production receipt posted. Finished stock and its WIP transfer journal are recorded.');
    }

    public function cancel(Request $request, int $receipt): RedirectResponse
    {
        $actor = $this->actor($request);
        $document = $this->document($actor,$receipt,'erp.production-receipts.create');
        $this->service->cancel($actor,$document);
        return redirect()->route('erp.inventory.production-receipts.show',$receipt)->with('success','Draft cancelled. No inventory or financial changes.');
    }

    private function document(User $actor, int $id, string $permission): ProductionReceipt
    {
        $document = ProductionReceipt::query()->when(!$actor->hasRole('super-admin'),fn ($q)=>$q->whereIn('company_id',$actor->employee()->select('company_id')))->findOrFail($id);
        $this->access->authorize($actor,(int)$document->company_id,$permission);
        return $document;
    }

    private function actor(Request $request): User
    {
        $actor=$request->user();
        abort_unless($actor instanceof User,403);
        return $actor;
    }
}
