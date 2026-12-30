<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\Sales;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\CustomerContact;
use App\Models\Lead;
use App\Models\Opportunity;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesDocumentEvent;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\User;
use App\Models\WebsiteOrder;
use App\Services\Inventory\ProductPricing;
use Illuminate\Support\Facades\DB;
use App\Services\ERP\Sales\SalesCompanyAccess;
use App\Services\ERP\Sales\SalesDocumentGuard;
use App\Services\ERP\Sales\SalesQuotationService;
use App\Services\ERP\Sales\WebsiteBuyerCustomer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class SalesQuotationController extends Controller
{
    public function __construct(private readonly SalesQuotationService $service, private readonly SalesCompanyAccess $access, private readonly WebsiteBuyerCustomer $websiteCustomers, private readonly SalesDocumentGuard $guard) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $filters = $request->validate(['company_id' => ['nullable', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:120'], 'status' => ['nullable', 'in:draft,submitted,approved,sent,accepted,rejected,expired,cancelled']]);
        $companies = $this->service->companies($actor, 'erp.sales-quotations.view')->orderBy('name')->get(['id', 'name', 'currency_code']);
        if (! empty($filters['company_id'])) {
            $this->access->authorize($actor, (int) $filters['company_id'], 'erp.sales-quotations.view');
        }
        $query = SalesQuotation::query()->whereIn('company_id', $companies->modelKeys())
            ->when(! empty($filters['company_id']), fn ($q) => $q->where('company_id', $filters['company_id']))
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(! empty($filters['search']), fn ($q) => $q->where('number', 'like', '%'.$filters['search'].'%'));

        return Inertia::render('ERP/Sales/Quotations/Index', ['quotations' => $query->latest('id')->paginate(20)->withQueryString(), 'companies' => $companies, 'filters' => $filters]);
    }

    public function create(Request $request): Response
    {
        $actor = $this->actor($request);
        $companies = $this->service->companies($actor, 'erp.sales-quotations.create')->where('status', 'active')->orderBy('name')->get(['id', 'name', 'currency_code']);
        $data = $request->validate(['company_id' => ['nullable', 'integer', 'min:1'], 'website_order' => ['nullable', 'integer', 'min:1']]);
        $companyId = isset($data['company_id']) ? (int) $data['company_id'] : $companies->first()?->getKey();

        $websiteOrder = null;
        $items = [];
        $source = null;
        if (! empty($data['website_order'])) {
            abort_unless($actor->can('erp.sales-quotations.view') && $actor->can('erp.sales-orders.view'), 403);
            $source = WebsiteOrder::query()->whereIn('company_id', $companies->modelKeys())
                ->whereIn('status', ['pending', 'reviewing'])->findOrFail($data['website_order']);
            $companyId = (int) $source->company_id;
            $websiteOrder = ['id' => $source->id, ...$source->receipt(), ...$this->websiteCustomers->preview($actor, $source)];
            $items[] = ['product_id' => $source->product_id, 'product_variant_id' => $source->variant_id,
                'quantity' => $source->quantity, 'unit_price' => $source->unit_price,
                'discount_percent' => '0', 'tax_percent' => '0', 'description' => null];
        }
        $catalog = $companyId === null ? $this->emptyCatalog()
            : $this->options($actor, (int) $companyId, '', null, $websiteOrder['customer_id'] ?? null, $source ? (int) $source->product_id : null);

        return Inertia::render('ERP/Sales/Quotations/Form', [
            'quotation' => null, 'companies' => $companies, 'items' => $items, 'defaultCompanyId' => $companyId,
            'catalog' => $catalog, 'websiteOrder' => $websiteOrder, 'today' => now()->toDateString(),
        ]);
    }

    public function edit(Request $request, int $quotation): Response
    {
        $actor = $this->actor($request);
        $document = $this->service->find($actor, $quotation, 'erp.sales-quotations.edit');
        abort_unless($document->getAttribute('status') === 'draft', 422);

        return Inertia::render('ERP/Sales/Quotations/Form', ['quotation' => $document, 'websiteBuyerLocked' => WebsiteOrder::query()->where('company_id', $document->getAttribute('company_id'))->where('sales_quotation_id', $document->getKey())->exists(), 'companies' => Company::query()->whereKey($document->getAttribute('company_id'))->get(['id', 'name', 'currency_code']), 'items' => $document->items()->orderBy('line_number')->get(), 'defaultCompanyId' => $document->getAttribute('company_id'), 'catalog' => $this->options($actor, (int) $document->getAttribute('company_id'), '', $document), 'today' => now()->toDateString()]);
    }

    public function catalog(Request $request): JsonResponse
    {
        $data = $request->validate(['company_id' => ['required', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:120'], 'customer_id' => ['nullable', 'integer', 'min:1']]);

        return response()->json($this->options($this->actor($request), (int) $data['company_id'], (string) ($data['search'] ?? ''), null, empty($data['customer_id']) ? null : (int) $data['customer_id']));
    }

    public function store(Request $request): RedirectResponse
    {
        $document = $this->service->save($this->actor($request), $request->all());

        return redirect()->route('erp.sales.quotations.show', $document->getKey())->with('success', 'Quotation created.');
    }

    public function update(Request $request, int $quotation): RedirectResponse
    {
        $document = $this->service->save($this->actor($request), $request->all(), $quotation);

        return redirect()->route('erp.sales.quotations.show', $document->getKey())->with('success', 'Quotation saved.');
    }

    public function show(Request $request, int $quotation): Response
    {
        return $this->display($request, $quotation, false);
    }

    public function print(Request $request, int $quotation): Response
    {
        return $this->display($request, $quotation, true);
    }

    public function extendValidity(Request $request, int $quotation): RedirectResponse
    {
        abort_unless($this->actor($request)->hasRole('super-admin'), 403);
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'valid_until' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:1900'],
        ]);
        $this->service->extendValidity($this->actor($request), $quotation, (int) $data['revision'], $data['valid_until'], $data['reason']);

        return redirect()->route('erp.sales.quotations.show', $quotation)->with('success', 'Validity extended. Submit the revised draft for approval.');
    }

    public function action(Request $request, int $quotation, string $action): RedirectResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1'], 'reason' => ['nullable', 'string', 'max:2000']]);
        if ($action === 'resolve-lead') {
            $this->service->resolveLead($this->actor($request), $quotation, (int) $data['revision']);
        } else {
            $this->service->transition($this->actor($request), $quotation, $action, (int) $data['revision'], $data['reason'] ?? null);
        }

        return redirect()->route('erp.sales.quotations.show', $quotation)->with('success', 'Quotation updated.');
    }

    private function display(Request $request, int $id, bool $printing): Response
    {
        $document = $this->service->find($this->actor($request), $id);
        $actor = $this->actor($request);
        $orderId = $actor->can('erp.sales-orders.view') ? SalesOrder::query()->where('company_id', $document->getAttribute('company_id'))->where('sales_quotation_id', $document->getKey())->value('id') : null;

        $approval = ['mode' => null, 'blocked_reason' => null];
        if ($document->getAttribute('status') === 'submitted') {
            $required = ['erp.sales-quotations.approve', 'erp.sales-customers.select'];
            if ($document->getAttribute('lead_id') !== null) {
                $required[] = 'erp.leads.view';
            }
            if ($document->getAttribute('opportunity_id') !== null) {
                $required[] = 'erp.opportunities.view';
            }
            $missing = array_values(array_filter($required, fn (string $permission) => ! $actor->can($permission)));
            if ($missing !== []) {
                $approval['blocked_reason'] = 'Approval requires permissions: '.implode(', ', $missing).'. Ask your administrator.';
            } elseif ($document->getAttribute('created_by') === null) {
                $approval['blocked_reason'] = 'This quotation has no identifiable creator. Ask an administrator to review its provenance.';
            } else {
                $approval['mode'] = $this->guard->quotationApprovalMode($actor, $document);
                if ($approval['mode'] === null) {
                    $approval['blocked_reason'] = $actor->hasRole('super-admin')
                        ? 'You created this quotation. Super Admin self-approval is disabled in ERP configuration.'
                        : 'A different authorized user must approve your quotation.';
                }
            }
        }

        return Inertia::render('ERP/Sales/Quotations/Show', ['quotation' => $document, 'approval' => $approval, 'salesOrderUrl' => $orderId === null ? null : '/erp/sales/orders/'.$orderId, 'items' => $document->items()->orderBy('line_number')->get(), 'events' => SalesDocumentEvent::query()->where('company_id', $document->getAttribute('company_id'))->where('document_type', 'quotation')->where('document_id', $id)->orderBy('id')->get(['id', 'action', 'actor_snapshot', 'reason', 'occurred_at', 'after_payload'])->map(fn (SalesDocumentEvent $event) => [
                ...$event->only(['id', 'action', 'actor_snapshot', 'reason', 'occurred_at']),
                'approval_mode' => $event->getAttribute('after_payload')['changes']['approval_mode'] ?? null,
            ]), 'printMode' => $printing]);
    }

    /** @return array<string, mixed> */
    private function options(User $actor, int $companyId, string $search, ?SalesQuotation $document, ?int $customerId = null, ?int $sourceProductId = null): array
    {
        $permission = $actor->can('erp.sales-quotations.create') ? 'erp.sales-quotations.create' : 'erp.sales-quotations.edit';
        $this->access->authorize($actor, $companyId, $permission);
        $this->access->authorize($actor, $companyId, 'erp.sales-customers.select');
        $customerId ??= $document?->getAttribute('customer_id') === null ? null : (int) $document->getAttribute('customer_id');
        $productIds = $document?->items()->pluck('product_id')->all() ?? [];
        if ($sourceProductId !== null) {
            $productIds[] = $sourceProductId;
        }
        $productQuery = Product::query()->where('company_id', $companyId)->where('is_active', true);
        $products = (clone $productQuery)->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))->orderBy('name')->limit(100)->get();
        $products = $products->merge((clone $productQuery)->whereIn('id', $productIds)->get())->unique('id')->values();
        $customers = Customer::query()->where('company_id', $companyId)->where('is_active', true)->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))->orderBy('name')->limit(100)->get(['id', 'name']);
        if ($customerId !== null) {
            $selected = Customer::query()->where('company_id', $companyId)->findOrFail($customerId, ['id', 'name']);
            $customers = $customers->merge([$selected])->unique('id')->values();
        }
        $leads = $actor->can('erp.leads.view') ? Lead::query()->where('company_id', $companyId)->where('is_active', true)->when($search !== '', fn ($q) => $q->where('contact_name', 'like', '%'.$search.'%'))->orderBy('contact_name')->limit(100)->get(['id', 'contact_name']) : collect();
        $opportunities = $actor->can('erp.opportunities.view') ? Opportunity::query()->where('company_id', $companyId)->where('is_active', true)->whereIn('party_type', [Customer::class, (new Customer)->getMorphClass()])->when($search !== '', fn ($q) => $q->where('title', 'like', '%'.$search.'%'))->orderBy('title')->limit(100)->get(['id', 'title']) : collect();
        if ($document !== null && $actor->can('erp.leads.view') && $document->getAttribute('lead_id') !== null) {
            $leads = $leads->merge(Lead::query()->where('company_id', $companyId)->where('is_active', true)->whereKey($document->getAttribute('lead_id'))->get(['id', 'contact_name']))->unique('id')->values();
        }
        if ($document !== null && $actor->can('erp.opportunities.view') && $document->getAttribute('opportunity_id') !== null) {
            $opportunities = $opportunities->merge(Opportunity::query()->where('company_id', $companyId)->where('is_active', true)->whereKey($document->getAttribute('opportunity_id'))->get(['id', 'title']))->unique('id')->values();
        }

        $buyerTiers = DB::table('website_buyer_customers')->where('company_id', $companyId)
            ->whereIn('customer_id', $customers->pluck('id'))->pluck('buyer_type', 'customer_id');

        return [
            'products' => $products->map(function (Product $product): array {
                $prices = $product->only(ProductPricing::SALES_COLUMNS);
                return [
                    'id' => $product->getKey(), 'name' => $product->name,
                    'selling_price' => $product->selling_price,
                    'prices' => ProductPricing::sales($prices),
                    'has_variants' => (bool) $product->has_variants,
                    'variants' => ProductVariant::query()->where('product_id', $product->getKey())
                        ->where('is_active', true)->get(['id', 'name', ...ProductPricing::SALES_COLUMNS])
                        ->map(fn (ProductVariant $variant): array => [
                            'id' => $variant->id, 'name' => $variant->name, 'selling_price' => $variant->selling_price,
                            'prices' => ProductPricing::sales($prices, $variant->only(ProductPricing::SALES_COLUMNS)),
                        ])->all(),
                ];
            })->all(),
            'customers' => $customers->map(fn (Customer $customer): array => [
                'id' => $customer->id, 'name' => $customer->name,
                'pricing_tier' => in_array($buyerTiers->get($customer->id), ProductPricing::TIERS, true)
                    ? $buyerTiers->get($customer->id) : 'general-customer',
            ])->values()->all(),
            'leads' => $leads->toArray(), 'opportunities' => $opportunities->toArray(),
            'contacts' => $customerId === null ? [] : CustomerContact::query()->where('customer_id', $customerId)->get(['id', 'name'])->toArray(),
            'addresses' => $customerId === null ? [] : CustomerAddress::query()->where('customer_id', $customerId)->get(['id', 'address_type', 'label', 'address'])->toArray(),
        ];
    }

    /** @return array<string, mixed> */
    private function emptyCatalog(): array
    {
        return ['products' => [], 'customers' => [], 'leads' => [], 'opportunities' => [], 'contacts' => [], 'addresses' => []];
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
