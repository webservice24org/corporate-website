<?php

declare(strict_types=1);

namespace App\Services\PageBuilder;

use App\Models\Company;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Inventory\ProductDescription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Only the builder may browse inventory. Visitors receive resolved, curated cards. */
final class ProductCatalog
{
    private const LIMIT = 24;

    public function companies(User $user): Collection
    {
        if (! $user->can('page-builder.edit') || ! $user->can('erp.products.view')) {
            return collect();
        }

        $companies = Company::query()->active();
        if (! $user->hasRole('super-admin')) {
            $companies->whereIn('id', $user->employee()->select('company_id'));
        }

        return $companies->orderBy('name')->get(['id', 'name']);
    }

    public function canEdit(User $user, array $settings): bool
    {
        if (! $user->can('page-builder.edit') || ! $user->can('erp.products.view')) {
            return false;
        }

        $company = (int) ($settings['source']['company'] ?? 0);

        return ! $company || $user->hasRole('super-admin')
            || $user->employee()->where('company_id', $company)->exists();
    }

    private function products(int $company): Builder
    {
        // SoftDeletes excludes archived records, even for saved manual selections.
        return Product::query()->where('company_id', $company)->where('is_active', true);
    }

    private function categories(int $company): Builder
    {
        return ProductCategory::query()->where('company_id', $company)->where('is_active', true);
    }

    private function title(Builder $query, string $term): Builder
    {
        $literal = strtr(trim($term), ['!' => '!!', '%' => '!%', '_' => '!_']);

        return $query->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", ["%{$literal}%"]);
    }

    /** Signed-in picker only. Return labels and IDs, never inventory models. */
    public function lookup(User $user, array $input): array
    {
        $data = Validator::make($input, [
            'company' => 'required|integer|min:1',
            'action' => 'required|in:categories,selected,id,title,preview',
            'term' => 'nullable|string|max:150',
            'ids' => 'sometimes|array|list|max:24',
            'ids.*' => 'integer|min:1|distinct',
            'page' => 'sometimes|integer|min:1|max:100000',
        ])->validate();
        $company = (int) $data['company'];
        abort_unless($this->companies($user)->contains('id', $company), 403);

        if ($data['action'] === 'categories') {
            return ['items' => $this->categories($company)->orderBy('name')->get(['id', 'name'])];
        }

        if ($data['action'] === 'preview') {
            $settings = $this->validateSettings($user, 'products-grid', $input['settings'] ?? [], true);
            abort_unless($settings['source']['company'] === $company, 422);

            return ['items' => $this->cards($settings)];
        }

        $query = $this->products($company);
        if ($data['action'] === 'selected') {
            return ['items' => $query->whereKey($data['ids'] ?? [])->get(['id', 'name'])
                ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name])->values()];
        }

        $term = trim($data['term'] ?? '');
        if ($data['action'] === 'id') {
            if (! preg_match('/^[1-9][0-9]{0,15}$/D', $term)) {
                return ['items' => [], 'more' => false];
            }
            $query->whereKey((int) $term);
        } elseif ($term !== '') {
            $this->title($query, $term);
        }

        $rows = $query->orderBy('name')->orderBy('id')
            ->offset(((int) ($data['page'] ?? 1) - 1) * 10)->limit(11)->get(['id', 'name']);

        return [
            'items' => $rows->take(10)->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name])->values(),
            'more' => $rows->count() > 10,
        ];
    }

    /** An inserted section starts empty. Never expand an incomplete selection to the full catalog. */
    public function validateSettings(User $user, string $variant, mixed $settings, bool $preview = false): array
    {
        abort_unless($user->can('page-builder.edit') && $user->can('erp.products.view'), 403);

        if (! in_array($variant, ['products-grid', 'products-list'], true) || ! is_array($settings)) {
            throw ValidationException::withMessages(['variant' => 'Choose a product design from the library.']);
        }

        $rules = [
            'source' => 'required|array:company,mode,categories,ids,title,sort,limit',
            'source.company' => 'nullable|integer|min:1',
            'source.mode' => 'required|in:category,manual,title',
            'source.categories' => 'sometimes|array|list|max:24',
            'source.categories.*' => 'integer|min:1|distinct',
            'source.ids' => 'sometimes|array|list|max:24',
            'source.ids.*' => 'integer|min:1|distinct',
            'source.title' => 'nullable|string|max:150',
            'source.sort' => 'required|in:newest,az,za',
            'source.limit' => 'required|integer|between:1,24',
            'eyebrow' => 'nullable|string|max:60',
            'title' => 'nullable|string|max:150',
            'subtitle' => 'nullable|string|max:400',
            'button_label' => 'nullable|string|max:60',
            'button_url' => ['nullable', 'string', 'max:2048', 'regex:~^(?:/(?!/)|#[\w-]|https?://[^/\s])[^\\\\\s]*$~iD'],
            'background_type' => 'in:image,color',
            'background_image' => 'nullable|string|max:2048',
            'text_alignment' => 'in:left,right,center',
            'container_width' => 'in:small,medium,large,xl,full',
            'columns' => 'in:1,2,3,4,5,6',
            'tablet_columns' => 'in:1,2,3,4',
            'mobile_columns' => 'in:1,2',
            'image_fit' => 'in:cover,contain',
            'image_ratio' => 'in:square,landscape,wide,portrait',
            'section_id' => 'nullable|string|max:150',
            'custom_class' => 'nullable|string|max:250',
        ];
        foreach (['show_price', 'show_category', 'show_brand', 'show_description', 'show_image',
                  'show_button', 'show_detail_summary', 'show_full_description', 'show_gallery', 'shadow', 'hide_desktop', 'hide_tablet', 'hide_mobile'] as $key) {
            $rules[$key] = 'boolean';
        }
        foreach (['title_color', 'text_color', 'accent_color', 'background_color', 'card_color',
                  'border_color', 'image_color', 'name_color', 'price_color'] as $key) {
            $rules[$key] = ['regex:/^#[a-f0-9]{6}$/iD'];
        }
        foreach (['title_font_size', 'text_font_size', 'name_size', 'gap', 'radius', 'card_padding',
                  'margin_top', 'margin_bottom', 'padding_top', 'padding_bottom', 'padding_horizontal'] as $key) {
            $rules[$key] = 'numeric|between:0,500';
        }

        $clean = Validator::make($settings, $rules, [
            'button_url.regex' => 'Use a path such as /contact, an anchor or a full https URL.',
        ])->validate();
        foreach ($rules as $key => $rule) {
            if ($rule === 'boolean' && isset($clean[$key])) {
                $clean[$key] = (bool) $clean[$key];
            }
        }
        $source = $clean['source'];
        $company = (int) ($source['company'] ?? 0);
        $mode = $source['mode'];
        $ids = array_map('intval', $source['ids'] ?? []);
        $categories = array_map('intval', $source['categories'] ?? []);
        $title = trim($source['title'] ?? '');
        $fail = static function (string $message): never {
            throw ValidationException::withMessages(['source' => $message]);
        };

        if (! $company && ($ids || $categories || $title !== '')) {
            $fail('Choose a company before selecting products.');
        }
        if ($company) {
            if (! $this->companies($user)->contains('id', $company)) {
                $fail('Select an active company you can manage.');
            }
            if ($mode === 'manual' && (! $ids || (! $preview &&
                $this->products($company)->whereKey($ids)->count() !== count($ids)))) {
                $fail('Choose active products from this company and remove any unavailable items.');
            }
            if ($mode === 'category' && (! $categories || (! $preview &&
                $this->categories($company)->whereKey($categories)->count() !== count($categories)))) {
                $fail('Select at least one active category from this company.');
            }
            if ($mode === 'title' && $title === '') {
                $fail('Enter a title to match.');
            }
        }

        if (! $preview && ($clean['show_button'] ?? false)
            && (blank($clean['button_label'] ?? '') || blank($clean['button_url'] ?? ''))) {
            $fail('Enter the card link label and destination, or turn off the link.');
        }

        $clean['source'] = [
            'company' => $company ?: null, 'mode' => $mode,
            'ids' => $mode === 'manual' ? $ids : [],
            'categories' => $mode === 'category' ? $categories : [],
            'title' => $mode === 'title' ? $title : '',
            'limit' => (int) $source['limit'], 'sort' => $source['sort'],
        ];

        return $clean;
    }

    public function cards(array $settings, ?int $sectionId = null): array
    {
        return array_values($this->cardsById($settings, $sectionId));
    }

    private function productUrl(int $sectionId, Product $product): string
    {
        $slug = preg_replace('/[^a-z0-9]+/', '-', Str::slug($product->name));
        $slug = trim(substr($slug, 0, 96), '-') ?: 'product';

        return "/products/{$sectionId}/{$product->id}/{$slug}";
    }

    /** Apply sort and limit before checking membership, including on direct page requests. */
    private function cardsById(array $settings, ?int $sectionId): array
    {
        $s = $settings['source'] ?? [];
        $companyId = (int) ($s['company'] ?? 0);
        if (! $companyId || ! ($company = Company::query()->active()->find($companyId, ['id', 'currency_code']))) {
            return [];
        }

        $query = $this->products($companyId);
        $limit = min(self::LIMIT, max(1, (int) ($s['limit'] ?? 6)));
        $manual = ($s['mode'] ?? '') === 'manual';
        if ($manual) {
            $ids = array_slice($s['ids'] ?? [], 0, self::LIMIT);
            $query->whereKey($ids);
        } elseif (($s['mode'] ?? '') === 'category') {
            $query->whereIn('product_category_id', $this->categories($companyId)
                ->whereKey($s['categories'] ?? [])->select('id'));
        } elseif (($s['mode'] ?? '') === 'title' && trim($s['title'] ?? '') !== '') {
            $this->title($query, $s['title']);
        } else {
            return [];
        }

        $columns = ['id', 'name'];
        if (($settings['show_image'] ?? false) === true) {
            $columns[] = 'featured_image';
        }
        if (($settings['show_price'] ?? false) === true) {
            $columns[] = 'selling_price';
        }
        if (($settings['show_description'] ?? false) === true) {
            $columns[] = 'short_description';
        }
        foreach (['category' => 'product_category_id', 'brand' => 'brand_id'] as $relation => $key) {
            if (($settings['show_'.$relation] ?? false) === true) {
                $columns[] = $key;
                $query->with([$relation => fn ($q) => $q->where('company_id', $companyId)
                    ->where('is_active', true)->select('id', 'name')]);
            }
        }

        if ($manual) {
            $byId = $query->get($columns)->keyBy('id');
            $products = collect($ids)->map(fn ($id) => $byId->get($id))->filter();
        } else {
            $sort = $s['sort'] ?? 'newest';
            if (in_array($sort, ['az', 'za'], true)) {
                $query->orderBy('name', $sort === 'az' ? 'asc' : 'desc');
            }
            $products = $query->orderByDesc('id')->limit($limit)->get($columns);
        }

        return $products->mapWithKeys(function (Product $p) use ($company, $sectionId): array {
            $card = ['name' => $p->name];
            if ($sectionId !== null) {
                $card['url'] = $this->productUrl($sectionId, $p);
            }
            if ($p->relationLoaded('category')) {
                $card['category'] = $p->category?->name;
            }
            if ($p->relationLoaded('brand')) {
                $card['brand'] = $p->brand?->name;
            }
            $attrs = $p->getAttributes();
            if (isset($attrs['featured_image']) && preg_match('~^products/featured/[a-zA-Z0-9_-]+\.[a-zA-Z0-9]+$~D', $attrs['featured_image'])) {
                $card['image'] = '/storage/'.$attrs['featured_image'];
            }
            if (isset($attrs['short_description'])) {
                $card['description'] = Str::limit(Str::squish(app(ProductDescription::class)->shortText($p->short_description)), 180);
            }
            if (isset($attrs['selling_price'])) {
                $card['price'] = $company->currency_code.' '.$p->selling_price;
            }

            return [$p->getKey() => $card];
        })->all();
    }

    private function anchor(array $settings, int $sectionId): string
    {
        $name = strtolower(trim((string) ($settings['section_id'] ?? '')));
        $name = preg_replace('/[^a-z0-9-_]/', '', preg_replace('/\s+/', '-', $name));

        return $name !== '' ? $name : 'product-section-'.$sectionId;
    }

    private function hiddenEverywhere(array $settings): bool
    {
        return ($settings['hide_mobile'] ?? false) && ($settings['hide_tablet'] ?? false)
            && ($settings['hide_desktop'] ?? false);
    }

    /** The card excerpt and the two details-page descriptions are independent. */
    public function withDetailDefaults(array $settings): array
    {
        return $settings + ['show_detail_summary' => true, 'show_full_description' => true];
    }

    /** No product model or source filter is exposed to the public response. */
    public function details(int $sectionId, int $productId): ?array
    {
        $section = PageSection::query()->where('type', 'products')
            ->whereIn('variant', ['products-grid', 'products-list'])
            ->where('is_active', true)->find($sectionId);
        if (! $section || $this->hiddenEverywhere($section->settings ?? [])) {
            return null;
        }

        $page = Page::query()->where('status', 'published')
            ->where(fn ($q) => $q->whereNull('published_at')->orWhere('published_at', '<=', Carbon::now()))
            ->where(fn ($q) => $q->where('is_home', true)->orWhere('template', 'builder'))
            ->find($section->page_id, ['id', 'title', 'slug', 'is_home']);
        if (! $page) {
            return null;
        }

        $settings = $this->withDetailDefaults($section->settings ?? []);
        // The listing truncates short descriptions. Read the selected product's complete text separately.
        $cards = $this->cardsById(array_replace($settings, ['show_description' => false]), $sectionId);
        if (! isset($cards[$productId])) {
            return null;
        }
        $product = $cards[$productId];
        unset($cards[$productId]);

        $columns = ['id'];
        if ($settings['show_detail_summary'] === true) {
            $columns[] = 'short_description';
        }
        if ($settings['show_full_description'] === true) {
            $columns[] = 'description';
        }
        if (($settings['show_gallery'] ?? false) === true) {
            $columns[] = 'gallery_images';
        }
        $images = isset($product['image']) ? [$product['image']] : [];
        if (count($columns) > 1) {
            $row = $this->products((int) $settings['source']['company'])->find($productId, $columns);
            if (! $row) {
                return null;
            }
            if (in_array('short_description', $columns, true) && filled($row->short_description)) {
                $formatter = app(ProductDescription::class);
                $product['summary_html'] = $formatter->shortHtml($row->short_description);
                $product['description'] = $formatter->textFromHtml($product['summary_html']);
            }
            if (in_array('description', $columns, true) && filled($row->description)) {
                $product['body_html'] = app(ProductDescription::class)->html($row->description);
                // Keep the existing plain body for SEO and older text-only consumers.
                $product['body'] = trim(html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</(?:p|div|h[1-6]|li|tr)>~i', "\n", $product['body_html'])), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
            if (in_array('gallery_images', $columns, true) && is_array($row->gallery_images)) {
                foreach (array_slice($row->gallery_images, 0, 12) as $path) {
                    if (is_string($path) && preg_match('~^products/gallery/[a-zA-Z0-9_-]+\.[a-zA-Z0-9]+$~D', $path)) {
                        $images[] = '/storage/'.$path;
                    }
                }
            }
        }
        $product['images'] = array_values(array_unique($images));

        $origin = $page->is_home ? '/' : '/'.rawurlencode($page->slug);
        $action = null;
        if (($settings['show_button'] ?? false) === true && filled($settings['button_label'] ?? null)) {
            $href = trim((string) ($settings['button_url'] ?? ''));
            if (preg_match('~^(?:/(?!/)|#[\w-]|https?://[^/\s])[^\\\\\s]*$~iD', $href)
                && ! str_contains($href, '\\')) {
                $action = [
                    'label' => (string) $settings['button_label'],
                    'href' => str_starts_with($href, '#') ? $origin.$href : $href,
                ];
            }
        }

        return [
            'product' => $product,
            'collection' => [
                'title' => ($settings['title'] ?? '') ?: $page->title,
                'href' => $origin.'#'.$this->anchor($settings, $sectionId),
                'accent' => $settings['accent_color'] ?? '#087662',
            ],
            'action' => $action,
            'related' => array_slice(array_values($cards), 0, 3),
        ];
    }

    public function published(Collection $sections): array
    {
        return $sections->map(function (PageSection $section): array {
            $result = $section->toArray();
            if ($section->type === 'products') {
                $settings = $section->settings ?? [];
                unset($result['settings']['source']);
                $sectionId = $section->getKey();
                if ($sectionId !== null) {
                    $result['settings']['section_id'] = $this->anchor($settings, $sectionId);
                }
                $result['settings']['cards'] = $section->is_active && ! $this->hiddenEverywhere($settings)
                    ? $this->cards($settings, $sectionId) : [];
            }

            return $result;
        })->values()->all();
    }
}
