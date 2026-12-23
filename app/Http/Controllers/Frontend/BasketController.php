<?php
namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\PageBuilder\ProductCatalog;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class BasketController extends Controller
{
    public function index(Request $request, ProductCatalog $catalog)
    {
        $items = [];
        foreach ($request->session()->get('website_basket', []) as $key => $entry) {
            $details = $catalog->details($entry['section'], $entry['product']);
            $items[] = ['key' => $key, 'product' => $details['product'] ?? null,
                'orderUrl' => route('website.orders.create', $entry, false)];
        }
        return Inertia::render('Frontend/Orders/Basket', ['items' => $items]);
    }

    public function store(Request $request, ProductCatalog $catalog, string $section, string $product)
    {
        abort_if($catalog->details((int) $section, (int) $product) === null, 404);
        $basket = $request->session()->get('website_basket', []);
        $key = $section.'-'.$product;
        abort_if(count($basket) >= 100 && !isset($basket[$key]), 422, 'Basket is full.');
        $basket[$key] = ['section' => (int) $section, 'product' => (int) $product];
        $request->session()->put('website_basket', $basket);
        return $request->boolean('checkout')
            ? redirect()->route('website.orders.create', $basket[$key])
            : back()->with('success', 'Product added to your basket.');
    }

    public function destroy(Request $request, string $key)
    {
        $basket = $request->session()->get('website_basket', []);
        unset($basket[$key]);
        $request->session()->put('website_basket', $basket);
        return back();
    }
}
