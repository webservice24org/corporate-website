<?php

declare(strict_types=1);

namespace App\Services\ERP\Sales;

use App\Models\Customer;
use App\Models\Dealer;
use App\Models\Depot;
use App\Models\District;
use App\Models\Division;
use App\Models\Upazila;
use App\Models\User;
use App\Models\WebsiteOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WebsiteBuyerCustomer
{
    public function __construct(private readonly SalesCompanyAccess $access) {}

    /** Read-only preview; no CRM records are created when opening the form. */
    public function preview(User $actor, WebsiteOrder $order): array
    {
        $this->access->authorize($actor, (int) $order->company_id, 'erp.sales-customers.select');
        $identity = $this->identity($order);
        $link = $this->links($identity)->first();
        $customer = $link ? Customer::query()->where('company_id', $order->company_id)
            ->where('is_active', true)->find($link->customer_id) : null;

        return [
            'customer_id' => $customer?->id,
            'customer_link_blocked' => $link !== null && $customer === null,
            'can_create_customer' => $actor->can('erp.customers.create'),
            'can_link_customer' => $actor->can('erp.customers.edit'),
        ];
    }

    /** Must run within the website order transaction, before the quotation is created. */
    public function resolve(User $actor, WebsiteOrder $order, ?int $selected): Customer
    {
        $this->access->authorize($actor, (int) $order->company_id, 'erp.sales-customers.select', true);
        $identity = $this->identity($order);
        // The company write lock serializes first-time linking across orders for the same buyer.
        $link = $this->links($identity)->lockForUpdate()->first();
        if ($link !== null) {
            if ($selected !== null && (int) $link->customer_id !== $selected) {
                $this->invalid('This buyer is already linked to a different CRM customer. Reload the quotation form.');
            }

            return $this->activeCustomer($order, (int) $link->customer_id);
        }

        if ($selected !== null) {
            if (! $actor->can('erp.customers.edit')) {
                $this->invalid('Ask an authorized CRM administrator to link this buyer to an existing customer.');
            }
            $customer = $this->activeCustomer($order, $selected);
            if (DB::table('website_buyer_customers')->where('customer_id', $selected)->exists()) {
                $this->invalid('This CRM customer is already linked to another website buyer.');
            }
        } else {
            if (! $actor->can('erp.customers.create')) {
                $this->invalid('Ask an authorized CRM administrator to create or link a customer for this buyer.');
            }
            $partner = $order->buyer_type !== 'general-customer';
            $customer = Customer::query()->create([
                'company_id' => $order->company_id,
                'customer_type' => $partner ? 'company' : 'individual',
                'name' => $order->buyer_name,
                'business_name' => $partner ? $order->buyer_name : null,
                'contact_person' => $order->recipient,
                'phone' => $order->phone,
                'email' => $order->buyer_email,
                'credit_limit' => '0.00',
                'payment_terms_days' => 0,
                'is_active' => true,
            ]);
            // Preserve the first order delivery address without inventing a billing address.
            // If geography was removed since the order was placed, keep its historical names in the text.
            $division = Division::query()->find($order->division_id);
            $district = $division ? District::query()->where('division_id', $division->id)->find($order->district_id) : null;
            $upazila = $district ? Upazila::query()->where('district_id', $district->id)->find($order->upazila_id) : null;
            $customer->addresses()->create([
                'address_type' => 'shipping', 'label' => 'Website delivery address',
                'division_id' => $division?->id, 'district_id' => $district?->id, 'upazila_id' => $upazila?->id,
                'address' => $upazila ? $order->address : implode(', ', [$order->address, $order->upazila_name, $order->district_name, $order->division_name]),
                'is_primary' => true,
            ]);
        }

        DB::table('website_buyer_customers')->insert([
            ...$identity, 'customer_id' => $customer->id, 'linked_by' => $actor->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $customer;
    }

    private function identity(WebsiteOrder $order): array
    {
        $company = (int) $order->company_id;
        $buyerId = match ($order->buyer_type) {
            'depot' => Depot::query()->where('company_id', $company)->where('is_active', true)
                ->whereHas('applications', fn ($q) => $q->where('company_id', $company)->where('status', 'approved'))
                ->whereKey($order->depot_id)->value('id'),
            'dealer' => Dealer::query()->where('company_id', $company)->where('is_active', true)
                ->whereHas('applications', fn ($q) => $q->where('company_id', $company)->where('status', 'approved'))
                ->whereHas('depot', fn ($q) => $q->where('company_id', $company)->where('is_active', true)
                    ->whereHas('applications', fn ($a) => $a->where('company_id', $company)->where('status', 'approved')))
                ->whereKey($order->dealer_id)->value('id'),
            'general-customer' => User::query()->whereKey($order->user_id)->value('id'),
            default => null,
        };
        if (! $buyerId) {
            $this->invalid('The website buyer is missing or no longer eligible. Review the original buyer account before creating a quotation.');
        }

        return ['company_id' => $company, 'buyer_type' => $order->buyer_type, 'buyer_id' => (int) $buyerId];
    }

    private function links(array $identity): \Illuminate\Database\Query\Builder
    {
        return DB::table('website_buyer_customers')->where($identity);
    }

    private function activeCustomer(WebsiteOrder $order, int $customerId): Customer
    {
        $customer = Customer::query()->where('company_id', $order->company_id)
            ->where('is_active', true)->lockForUpdate()->find($customerId);
        if (! $customer) {
            $this->invalid('The CRM customer is not active in this company. Ask an administrator to review the customer record.');
        }

        return $customer;
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['customer_id' => $message]);
    }
}
