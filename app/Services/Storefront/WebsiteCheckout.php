<?php

declare(strict_types=1);

namespace App\Services\Storefront;

use App\Models\Company;
use App\Models\District;
use App\Models\Division;
use App\Models\Product;
use App\Models\Unit;
use App\Models\Upazila;
use App\Models\User;
use App\Models\WebsiteOrder;
use App\Services\Inventory\ProductPricing;
use App\Services\ERP\Sales\SalesQuotationMath;
use App\Services\PageBuilder\ProductCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class WebsiteCheckout
{
    public function __construct(
        private readonly ProductCatalog $catalog,
        private readonly BuyerAccount $accounts,
        private readonly SalesQuotationMath $math,
    ) {}

    /** Re-run the published section rules on both the order form and final submission. */
    private function selection(User $user, int $section, int $id, bool $writing): array
    {
        $query = Product::query()->where('is_active', true);
        $product = ($writing ? $query->lockForUpdate() : $query)->findOrFail($id);
        $details = $this->catalog->details($section, $id);
        abort_if($details === null, 404);
        $company = Company::query()->active()->when($writing, fn ($q) => $q->sharedLock())
            ->findOrFail($product->company_id);
        $unit = Unit::query()->where('company_id', $company->id)->where('is_active', true)
            ->when($writing, fn ($q) => $q->lockForUpdate())->find($product->unit_id);
        $variants = $product->has_variants
            ? $product->variants()->where('is_active', true)->orderBy('name')
                ->when($writing, fn ($q) => $q->lockForUpdate())->get(['id', 'name', ...ProductPricing::SALES_COLUMNS])
            : collect();
        $accounts = $this->accounts->options($user, (int) $company->id);
        $visible = isset($details['product']['price']);

        return compact('product', 'details', 'company', 'unit', 'variants', 'accounts', 'visible');
    }

    public function form(User $user, int $section, int $id): array
    {
        $s = $this->selection($user, $section, $id, false);
        $product = $s['product'];
        $unit = $s['unit'];
        $card = $s['details']['product'];
        $problem = match (true) {
            ! $s['accounts'] => 'This login has no eligible buyer account for this company. If you represent a depot or dealer, ask the company to check your role and approved account link.',
            ! $unit => 'This product has no active sales unit. Please contact the sales team.',
            $product->has_variants && $s['variants']->isEmpty() => 'There are no active variants available for this product.',
            default => null,
        };
        $props = [
            'problem' => $problem,
            'item' => [
                'name' => $product->name, 'url' => $card['url'], 'image' => $card['image'] ?? null,
                'company' => $s['company']->name, 'currency' => $s['company']->currency_code,
                'price' => $s['visible'] ? $product->selling_price : null,
            ],
        ];
        if ($problem !== null) {
            return $props;
        }

        $prices = $product->only(ProductPricing::SALES_COLUMNS);
        $accountPrices = function (?array $variant = null) use ($s, $prices): array {
            $result = [];
            foreach ($s['accounts'] as $account) {
                $result[$account['key']] = $s['visible']
                    ? ProductPricing::sale($prices, $variant, $account['type']) : null;
            }
            return $result;
        };

        return [
            ...$props,
            'accountPrices' => $accountPrices(),
            'submissionId' => (string) Str::uuid(),
            'orderUrl' => route('website.orders.store', ['section' => $section, 'product' => $id], false),
            'accounts' => array_map(fn ($buyer) => array_intersect_key($buyer, array_flip(['key', 'type', 'name'])), $s['accounts']),
            'contact' => ['name' => $user->name, 'phone' => $user->profile?->phone ?? ''],
            'unit' => ['id' => $unit->id, 'name' => $unit->name, 'short' => $unit->short_name,
                'places' => min(4, (int) $unit->decimal_places)],
            'variants' => $s['variants']->map(fn ($v) => ['id' => $v->id, 'name' => $v->name,
                'prices' => $accountPrices($v->only(ProductPricing::SALES_COLUMNS))])->values()->all(),
            'divisions' => Division::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'districts' => District::query()->where('is_active', true)->orderBy('name')->get(['id', 'division_id', 'name']),
            'upazilas' => Upazila::query()->where('is_active', true)->orderBy('name')->get(['id', 'district_id', 'name']),
        ];
    }

    public function place(User $user, int $section, int $id, array $input): WebsiteOrder
    {
        $data = Validator::make($input, [
            'submission_id' => ['required', 'uuid'],
            'account' => ['required', 'string', 'max:40'],
            'unit_id' => ['required', 'integer', 'min:1'],
            'variant_id' => ['nullable', 'integer', 'min:1'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:10000', 'regex:/\A[0-9]{1,5}(?:\.[0-9]{1,4})?\z/'],
            'displayed_price' => ['nullable', 'string', 'max:40'],
            'recipient' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:30', 'regex:/\A\+?[0-9](?:[ ()-]*[0-9]){6,14}\z/'],
            'division_id' => ['required', 'integer', 'min:1'],
            'district_id' => ['required', 'integer', 'min:1'],
            'upazila_id' => ['required', 'integer', 'min:1'],
            'address' => ['required', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'phone.regex' => 'Enter a valid phone number, including the area or operator code.',
            'quantity.regex' => 'Enter a positive number with up to four decimal places.',
        ])->validate();

        return DB::transaction(function () use ($user, $section, $id, $data): WebsiteOrder {
            // Serialize retries for this login and reload roles before resolving business ownership.
            $buyer = User::query()->lockForUpdate()->findOrFail($user->id);
            $existing = WebsiteOrder::query()->where('user_id', $buyer->id)->where('submission_id', $data['submission_id'])->first();
            if ($existing) {
                abort_unless((int) $existing->section_id === $section && (int) $existing->product_id === $id, 409);

                return $existing;
            }
            $s = $this->selection($buyer, $section, $id, true);
            $account = collect($s['accounts'])->firstWhere('key', '===', $data['account']);
            abort_unless($account, 403, 'This buyer account is unavailable.');
            $unit = $s['unit'];
            if (! $unit || (int) $unit->id !== (int) $data['unit_id']) {
                throw ValidationException::withMessages(['unit_id' => 'Select the current sales unit for this product.']);
            }
            $places = min(4, (int) $unit->decimal_places);
            $quantity = (string) $data['quantity'];
            if (strlen(explode('.', $quantity, 2)[1] ?? '') > $places) {
                throw ValidationException::withMessages(['quantity' => $places === 0
                    ? 'This unit requires a whole number.' : "This unit allows up to {$places} decimal places."]);
            }

            $product = $s['product'];
            $variantId = $data['variant_id'] ?? null;
            $variant = $variantId ? $s['variants']->firstWhere('id', (int) $variantId) : null;
            if (($product->has_variants && ! $variant) || (! $product->has_variants && $variantId !== null)) {
                throw ValidationException::withMessages(['variant_id' => 'Select a current variant of this product.']);
            }

            $division = Division::query()->where('is_active', true)->sharedLock()->find($data['division_id']);
            $district = District::query()->where('is_active', true)->where('division_id', $data['division_id'])
                ->sharedLock()->find($data['district_id']);
            $upazila = Upazila::query()->where('is_active', true)->where('district_id', $data['district_id'])
                ->sharedLock()->find($data['upazila_id']);
            if (! $division || ! $district || ! $upazila) {
                $field = ! $division ? 'division_id' : (! $district ? 'district_id' : 'upazila_id');
                throw ValidationException::withMessages([$field => 'Select an active division, district and upazila that belong together.']);
            }

            $price = ProductPricing::sale($product->only(ProductPricing::SALES_COLUMNS), $variant?->only(ProductPricing::SALES_COLUMNS), $account['type']);
            $shown = $s['visible'] ? $s['company']->currency_code.' '.$price : null;
            if (($data['displayed_price'] ?? null) !== $shown) {
                throw ValidationException::withMessages(['displayed_price' => 'The price has changed. Reload the page and review the current price.']);
            }
            try {
                $amounts = $this->math->line($quantity, (string) $price, '0', '0');
            } catch (ValidationException) {
                throw ValidationException::withMessages(['quantity' => 'This order exceeds the supported sales range. Please contact sales.']);
            }

            return WebsiteOrder::query()->create([
                'reference' => 'WEB-'.strtoupper(Str::random(12)), 'submission_id' => $data['submission_id'],
                'user_id' => $buyer->id, 'buyer_email' => $buyer->email, 'company_id' => $s['company']->id,
                'buyer_type' => $account['type'], 'buyer_name' => $account['name'],
                'depot_id' => $account['depot_id'], 'dealer_id' => $account['dealer_id'],
                'section_id' => $section, 'product_id' => $id, 'product_name' => $product->name,
                'variant_id' => $variant?->id, 'variant_name' => $variant?->name,
                'unit_id' => $unit->id, 'unit_name' => $unit->short_name, 'quantity' => $amounts['quantity'],
                'currency_code' => $s['company']->currency_code, 'price_visible' => $s['visible'],
                'unit_price' => $price, 'subtotal' => $amounts['subtotal'],
                'recipient' => $data['recipient'], 'phone' => $data['phone'], 'address' => $data['address'],
                'division_id' => $division->id, 'division_name' => $division->name,
                'district_id' => $district->id, 'district_name' => $district->name,
                'upazila_id' => $upazila->id, 'upazila_name' => $upazila->name,
                'notes' => $data['notes'] ?? null, 'status' => 'pending',
            ]);
        }, 3);
    }
}
