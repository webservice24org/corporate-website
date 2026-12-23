<?php

declare(strict_types=1);

namespace App\Http\Controllers\ERP\Sales;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\SalesQuotation;
use App\Models\SalesOrder;
use App\Models\SalesDelivery;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\WebsiteOrder;
use App\Services\ERP\Sales\SalesCompanyAccess;
use App\Services\ERP\Sales\SalesQuotationService;
use App\Services\ERP\Sales\WebsiteBuyerCustomer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class WebsiteOrderController extends Controller
{
    public function __construct(private SalesCompanyAccess $access, private SalesQuotationService $quotes, private WebsiteBuyerCustomer $websiteCustomers) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'status' => 'nullable|in:pending,reviewing,quotation,declined',
            'search' => 'nullable|string|max:80',
            'company_id' => 'nullable|integer|min:1',
        ]);
        $companies = $this->quotes->companies($request->user(), 'erp.sales-orders.view')->orderBy('name')->get(['id', 'name']);
        $orders = WebsiteOrder::query()->whereIn('company_id', $companies->modelKeys())
            ->when($filters['company_id'] ?? null, fn ($q, $company) => $q->where('company_id', $company))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['search'] ?? null, fn ($q, $term) => $q->where('reference', 'like', '%'.$term.'%'))
            ->latest('id')->simplePaginate(12)->withQueryString()
            ->through(fn (WebsiteOrder $order) => [
                ...$order->receipt(), ...$order->only(['id', 'company_id', 'buyer_email', 'dealer_id', 'depot_id', 'sales_quotation_id']),
                'subtotal' => $order->currency_code.' '.$order->subtotal,
                ...$this->progress($request->user(), $order),
            ]);

        return Inertia::render('ERP/Sales/Orders/Website', compact('orders', 'companies', 'filters'));
    }

    /** Link only documents inside the same company and quotation chain. */
    private function progress(User $actor, WebsiteOrder $website): array
    {
        $quote = null;
        $sale = null;
        $invoices = [];
        $posted = false;
        if ($website->sales_quotation_id !== null) {
            if ($actor->can('erp.sales-quotations.view')) {
                $quote = SalesQuotation::query()->where('company_id', $website->company_id)
                    ->whereKey($website->sales_quotation_id)->first(['id', 'number', 'status']);
            }
            $sale = SalesOrder::query()->where('company_id', $website->company_id)
                ->where('sales_quotation_id', $website->sales_quotation_id)->first(['id', 'number', 'status', 'confirmed_at']);
            if ($sale) {
                if ($actor->can('erp.sales-deliveries.view')) {
                    $posted = SalesDelivery::query()->where('company_id', $website->company_id)
                        ->where('sales_order_id', $sale->id)->where('status', 'posted')->whereNotNull('posted_at')->exists();
                }
                if ($actor->can('erp.sales-invoices.view')) {
                    $invoices = SalesInvoice::query()->where('company_id', $website->company_id)
                        ->where('sales_order_id', $sale->id)->latest('id')->get(['id', 'number', 'status']);
                }
            }
        }

        return ['quotation' => $quote, 'sales_order' => $sale,
            'has_posted_delivery' => $posted, 'invoices' => $invoices];
    }

    public function review(Request $request, int $id): RedirectResponse
    {
        $status = $request->validate(['status' => 'required|in:reviewing,declined'])['status'];
        $permission = $status === 'declined' ? 'erp.sales-orders.reject' : 'erp.sales-orders.edit';
        DB::transaction(function () use ($request, $id, $permission, $status): void {
            $order = $this->lock($request, $id, $permission);
            if ($status === 'reviewing' && $order->status !== 'pending') {
                throw ValidationException::withMessages(['status' => 'This website order is already under review.']);
            }
            $order->update(['status' => $status, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        }, 3);

        return back()->with('success', 'Website order updated.');
    }

    public function quotation(Request $request, int $id): RedirectResponse
    {
        $actor = $request->user();
        $quote = DB::transaction(function () use ($request, $actor, $id) {
            $order = $this->lock($request, $id, 'erp.sales-quotations.create');
            $data = $request->validate([
                'company_id' => 'required|integer', 'customer_id' => 'nullable|integer|min:1',
                'items' => 'required|array|list|size:1', 'items.0.product_id' => 'required|integer',
                'items.0.product_variant_id' => 'nullable|integer',
            ]);
            $item = $data['items'][0];
            $product = Product::query()->where('company_id', $order->company_id)->lockForUpdate()->findOrFail($order->product_id);
            if ((int) $data['company_id'] !== (int) $order->company_id
                || (int) $item['product_id'] !== (int) $order->product_id
                || (int) ($item['product_variant_id'] ?? 0) !== (int) $order->variant_id
                || (int) $product->unit_id !== (int) $order->unit_id) {
                throw ValidationException::withMessages(['items' => 'The company, product, variant and unit must match the website order.']);
            }
            $customer = $this->websiteCustomers->resolve($actor, $order, isset($data['customer_id']) ? (int) $data['customer_id'] : null);
            // A website buyer is the party; a lead or opportunity must not override the link.
            $quote = $this->quotes->save($actor, [...$request->all(), 'customer_id' => $customer->id,
                'lead_id' => null, 'opportunity_id' => null]);
            $order->update(['status' => 'quotation', 'sales_quotation_id' => $quote->id,
                'reviewed_by' => $actor->id, 'reviewed_at' => now()]);

            return $quote;
        }, 3);

        return redirect()->route('erp.sales.quotations.show', $quote->id)->with('success', 'Draft quotation linked to the website order.');
    }

    private function lock(Request $request, int $id, string $permission): WebsiteOrder
    {
        $actor = $request->user();
        $scope = $this->quotes->companies($actor, 'erp.sales-orders.view')->select('id');
        $order = WebsiteOrder::query()->whereIn('company_id', $scope)->lockForUpdate()->findOrFail($id);
        $this->access->authorize($actor, (int) $order->company_id, $permission, true);
        if (! in_array($order->status, ['pending', 'reviewing'], true) || $order->sales_quotation_id !== null) {
            throw ValidationException::withMessages(['status' => 'This website order has already been processed.']);
        }

        return $order;
    }
}
