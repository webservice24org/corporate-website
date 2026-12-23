<?php

declare(strict_types=1);

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\PageBuilder\ProductCatalog;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class ProductDetailsController extends Controller
{
    public function show(
        ProductCatalog $catalog,
        string $section,
        string $product,
        ?string $slug = null,
    ): Response|RedirectResponse {
        // Resolve within the published section before handling a bookmarked, older title.
        $props = $catalog->details((int) $section, (int) $product);
        abort_if($props === null, 404);

        $path = $props['product']['url'];
        if ($slug !== basename($path)) {
            return redirect()->to($path);
        }

        $props['orderUrl'] = route('website.orders.create', compact('section', 'product'), false);
        $props['signedIn'] = auth()->check();

        return Inertia::render('Frontend/ProductDetails', $props);
    }
}
