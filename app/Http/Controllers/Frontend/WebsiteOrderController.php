<?php

declare(strict_types=1);

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\WebsiteOrder;
use App\Services\Storefront\WebsiteCheckout;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class WebsiteOrderController extends Controller
{
    public function create(Request $request, WebsiteCheckout $checkout, string $section, string $product): Response
    {
        return Inertia::render('Frontend/Orders/Create', $checkout->form($request->user(), (int) $section, (int) $product));
    }

    public function store(Request $request, WebsiteCheckout $checkout, string $section, string $product): RedirectResponse
    {
        $order = $checkout->place($request->user(), (int) $section, (int) $product, $request->all());

        $basket = $request->session()->get('website_basket', []);
        unset($basket[$section.'-'.$product]);
        $request->session()->put('website_basket', $basket);

        return redirect()->route('website.orders.show', $order->reference)->with('success', 'Order received for review.');
    }

    private function owned(Request $request): Builder
    {
        // Share only the outcome of downstream ERP documents with the original buyer.
        return WebsiteOrder::query()->where('website_orders.user_id', $request->user()->id)
            ->leftJoin('sales_quotations as quote', function (JoinClause $join): void {
                $join->on('quote.id', '=', 'website_orders.sales_quotation_id')
                    ->on('quote.company_id', '=', 'website_orders.company_id');
            })->leftJoin('sales_orders as sale', function (JoinClause $join): void {
                $join->on('sale.sales_quotation_id', '=', 'quote.id')->on('sale.company_id', '=', 'quote.company_id');
            })->select('website_orders.*', 'quote.status as quote_status', 'sale.status as sale_status');
    }

    public function index(Request $request): Response
    {
        $orders = $this->owned($request)->latest('website_orders.id')
            ->simplePaginate(10)->through(fn (WebsiteOrder $order) => $order->receipt());

        return Inertia::render('Frontend/Orders/History', ['orders' => $orders]);
    }

    public function show(Request $request, string $reference): Response
    {
        $order = $this->owned($request)->where('website_orders.reference', $reference)->firstOrFail();

        return Inertia::render('Frontend/Orders/History', ['order' => $order->receipt()]);
    }
}
