<?php

namespace App\Http\Controllers\ERP\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\Company;
use App\Models\Product;
use App\Services\Inventory\ProductPricing;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Unit;
use App\Services\Inventory\ProductDescription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'product_type' => ['nullable', Rule::in(['physical', 'service'])],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        $products = Product::query()
            ->with([
                'company:id,name',
                'category:id,name',
                'brand:id,name',
                'unit:id,name,short_name',
            ])
            ->withCount('variants')
            ->when(
                $filters['company_id'] ?? null,
                fn ($query, $value) => $query->where('company_id', $value)
            )
            ->when(
                $filters['product_type'] ?? null,
                fn ($query, $value) => $query->where('product_type', $value)
            )
            ->when(
                ($filters['status'] ?? null) === 'active',
                fn ($query) => $query->where('is_active', true)
            )
            ->when(
                ($filters['status'] ?? null) === 'inactive',
                fn ($query) => $query->where('is_active', false)
            )
            ->when(
                $filters['search'] ?? null,
                fn ($query, $search) => $query->where(
                    fn ($nested) => $nested
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('product_code', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%")
                        ->orWhere('barcode', 'like', "%{$search}%")
                )
            )
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return Inertia::render('ERP/Inventory/Products/Index', [
            'products' => $products,
            'filters' => $filters,
            'companies' => Company::query()
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render(
            'ERP/Inventory/Products/Create',
            $this->options()
        );
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->data($request);

        $product = DB::transaction(function () use ($data, $request) {
            $variants = $data['variants'] ?? [];
            unset($data['variants']);

            $data = $this->normalize($data);
            $data = $this->handleImages($request, $data);

            $product = Product::create([
                ...$data,
                'created_by' => $request->user()?->id,
                'updated_by' => $request->user()?->id,
            ]);

            $this->syncVariants($product, $variants);

            return $product;
        });

        return redirect()
            ->route('erp.products.show', $product)
            ->with('success', 'Product created successfully.');
    }

    public function show(Product $product): Response
    {
        $product->load([
            'company:id,name',
            'category:id,name',
            'brand:id,name',
            'unit:id,name,short_name,decimal_places',
            'variants',
        ]);

        return Inertia::render('ERP/Inventory/Products/Show', [
            'product' => $product,
            'shortDescriptionHtml' => app(ProductDescription::class)->shortHtml($product->short_description),
            'descriptionHtml' => app(ProductDescription::class)->html($product->description),
        ]);
    }

    public function edit(Product $product): Response
    {
        $product->load('variants');
        // Only the edit response is converted; opening a form never changes the database.
        $product->description = app(ProductDescription::class)->html($product->description);
        $product->short_description = app(ProductDescription::class)->shortHtml($product->short_description);

        return Inertia::render('ERP/Inventory/Products/Edit', [
            'product' => $product,
            ...$this->options(),
        ]);
    }

    public function update(
        Request $request,
        Product $product
    ): RedirectResponse {
        $data = $this->data($request, $product);

        DB::transaction(function () use ($data, $request, $product) {
            $variants = $data['variants'] ?? [];
            unset($data['variants']);

            $data = $this->normalize($data);
            $data = $this->handleImages($request, $data, $product);

            $product->update([
                ...$data,
                'updated_by' => $request->user()?->id,
            ]);

            $this->syncVariants($product, $variants);
        });

        return redirect()
            ->route('erp.products.show', $product)
            ->with('success', 'Product updated successfully.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        $product->delete();

        return redirect()
            ->route('erp.products.index')
            ->with('success', 'Product archived successfully.');
    }

    private function data(
        Request $request,
        ?Product $product = null
    ): array {
        $companyId = $request->integer('company_id');

        $data = $request->validate([
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'product_category_id' => ['nullable', 'integer', 'exists:product_categories,id'],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'unit_id' => ['required', 'integer', 'exists:units,id'],
            'product_type' => ['required', Rule::in(['physical', 'service'])],
            'name' => ['required', 'string', 'max:200'],
            'product_code' => [
                'nullable',
                'string',
                'max:80',
                Rule::unique('products', 'product_code')
                    ->where(fn ($query) => $query->where('company_id', $companyId))
                    ->ignore($product?->id),
            ],
            'sku' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('products', 'sku')
                    ->where(fn ($query) => $query->where('company_id', $companyId))
                    ->ignore($product?->id),
            ],
            'barcode' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('products', 'barcode')
                    ->where(fn ($query) => $query->where('company_id', $companyId))
                    ->ignore($product?->id),
            ],
            'featured_image' => ['nullable', 'image', 'max:5120'],
            'gallery_images' => ['nullable', 'array', 'max:12'],
            'gallery_images.*' => ['image', 'max:5120'],
            'remove_featured_image' => ['nullable', 'boolean'],
            'remove_gallery_images' => ['nullable', 'array'],
            'remove_gallery_images.*' => ['string', 'max:500'],
            'short_description' => ['nullable', 'string', 'max:20000'],
            'description' => ['nullable', 'string', 'max:200000'],
            'purchase_price' => ['required', 'numeric', 'min:0'],
            'selling_price' => ['required', 'numeric', 'min:0', 'max:1000000', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'cost_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'depot_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'dealer_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'retail_seller_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'track_inventory' => ['required', 'boolean'],
            'allow_negative_stock' => ['required', 'boolean'],
            'reorder_level' => ['required', 'numeric', 'min:0'],
            'minimum_stock' => ['required', 'numeric', 'min:0'],
            'has_variants' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'variants' => ['array'],
            'variants.*.id' => ['nullable', 'integer'],
            'variants.*.name' => ['required_if:has_variants,true', 'nullable', 'string', 'max:180'],
            'variants.*.sku' => ['nullable', 'string', 'max:100'],
            'variants.*.barcode' => ['nullable', 'string', 'max:100'],
            'variants.*.attributes' => ['nullable', 'array'],
            'variants.*.purchase_price' => ['nullable', 'numeric', 'min:0'],
            'variants.*.selling_price' => ['nullable', 'numeric', 'min:0', 'max:1000000', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'variants.*.cost_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'variants.*.depot_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'variants.*.dealer_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'variants.*.retail_seller_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000', 'regex:/\A[0-9]+(?:\.[0-9]{1,2})?\z/'],
            'variants.*.is_active' => ['required', 'boolean'],
        ]);

        // Validate the full effective price schedule, including unchanged fields.
        $priceData = array_replace($product?->only(ProductPricing::SALES_COLUMNS) ?? [], $data);
        $priceVariants = [];
        if ($data['has_variants']) {
            $existing = $product?->variants()->get()->keyBy('id') ?? collect();
            foreach ($data['variants'] ?? [] as $index => $row) {
                $old = $existing->get($row['id'] ?? 0);
                $priceVariants[$index] = array_replace($old?->only(ProductPricing::SALES_COLUMNS) ?? [], $row);
            }
        }
        $priceErrors = ProductPricing::maximumErrors($priceData, $priceVariants);
        if ($priceErrors !== []) {
            throw ValidationException::withMessages($priceErrors);
        }

        if (! empty($data['product_category_id'])) {
            ProductCategory::whereKey($data['product_category_id'])
                ->where('company_id', $companyId)
                ->firstOrFail();
        }

        if (! empty($data['brand_id'])) {
            Brand::whereKey($data['brand_id'])
                ->where('company_id', $companyId)
                ->firstOrFail();
        }

        Unit::whereKey($data['unit_id'])
            ->where('company_id', $companyId)
            ->firstOrFail();

        if (array_key_exists('short_description', $data)) {
            $formatter = app(ProductDescription::class);
            $html = $formatter->shortHtml($data['short_description']);
            $plain = $formatter->textFromHtml($html);

            // Retain the original 1,000-character text limit while allowing HTML
            // markup. The TEXT column is bounded by bytes, not characters.
            if (Str::length($plain) > 1000 || strlen($html) > 60000) {
                throw ValidationException::withMessages([
                    'short_description' => 'The short description must not exceed 1,000 text characters or 60,000 formatted bytes.',
                ]);
            }

            $data['short_description'] = $plain === '' ? null : $html;
        }

        if (array_key_exists('description', $data)) {
            $data['description'] = $data['description'] === null
                ? null
                : app(ProductDescription::class)->html($data['description']);
        }

        return $data;
    }

    public function editorImage(Request $request): JsonResponse
    {
        // Match the permissions of the existing create and edit product forms.
        abort_unless(
            $request->user()->can('erp.products.create') || $request->user()->can('erp.products.edit'),
            403
        );
        $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
        ]);

        $path = $request->file('image')->store('products/editor', 'public');
        abort_unless($path, 500, 'Image storage failed.');

        // Editor images are public catalog assets. Keep them separate from featured/gallery images.
        return response()->json([
            'url' => '/storage/'.$path,
            'path' => $path,
            'temporary' => false,
        ], 201);
    }

    private function handleImages(
        Request $request,
        array $data,
        ?Product $product = null
    ): array {
        $existingGallery = $product !== null ? ($product->gallery_images ?? []) : [];
        $removeGallery = $data['remove_gallery_images'] ?? [];

        unset(
            $data['featured_image'],
            $data['gallery_images'],
            $data['remove_featured_image'],
            $data['remove_gallery_images']
        );

        if ($product && $request->boolean('remove_featured_image')) {
            if ($product->featured_image) {
                Storage::disk('public')->delete($product->featured_image);
            }

            $data['featured_image'] = null;
        }

        if ($request->hasFile('featured_image')) {
            if ($product?->featured_image) {
                Storage::disk('public')->delete($product->featured_image);
            }

            $data['featured_image'] = $request
                ->file('featured_image')
                ->store('products/featured', 'public');
        }

        if ($product) {
            foreach ($removeGallery as $path) {
                if (in_array($path, $existingGallery, true)) {
                    Storage::disk('public')->delete($path);
                }
            }

            $existingGallery = array_values(
                array_diff($existingGallery, $removeGallery)
            );
        }

        $newGallery = [];

        foreach ($request->file('gallery_images', []) as $image) {
            $newGallery[] = $image->store('products/gallery', 'public');
        }

        $gallery = [
            ...$existingGallery,
            ...$newGallery,
        ];

        $data['gallery_images'] = $gallery ?: null;

        return $data;
    }

    private function normalize(array $data): array
    {
        if ($data['product_type'] === 'service') {
            $data['track_inventory'] = false;
            $data['allow_negative_stock'] = false;
            $data['reorder_level'] = 0;
            $data['minimum_stock'] = 0;
        }

        return $data;
    }

    private function syncVariants(Product $product, array $rows): void
    {
        if (! $product->has_variants) {
            $product->variants()->delete();

            return;
        }

        $keep = [];

        foreach ($rows as $row) {
            $payload = [
                'name' => trim((string) $row['name']),
                'sku' => $row['sku'] ?? null,
                'barcode' => $row['barcode'] ?? null,
                'attributes' => $row['attributes'] ?? null,
                'purchase_price' => $row['purchase_price'] ?? null,
                'selling_price' => $row['selling_price'] ?? null,
                ...array_intersect_key($row, array_flip(['cost_price', 'depot_price', 'dealer_price', 'retail_seller_price'])),
                'is_active' => $row['is_active'],
            ];

            /** @var ProductVariant $variant */
            if (! empty($row['id'])) {
                $variant = $product->variants()
                    ->whereKey($row['id'])
                    ->firstOrFail();

                $variant->update($payload);
            } else {
                $variant = $product->variants()->create($payload);
            }

            $keep[] = $variant->getKey();
        }

        $product->variants()
            ->whereNotIn('id', $keep ?: [0])
            ->delete();
    }

    private function options(): array
    {
        return [
            'companies' => Company::orderBy('name')->get(['id', 'name']),
            'categories' => ProductCategory::where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'company_id', 'parent_id', 'name']),
            'brands' => Brand::where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'company_id', 'name']),
            'units' => Unit::where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'company_id', 'name', 'short_name', 'decimal_places']),
        ];
    }
}
