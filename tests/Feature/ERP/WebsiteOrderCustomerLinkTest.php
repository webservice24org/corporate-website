<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\{Company, Customer, Dealer, DealerApplication, Depot, DepotApplication, District, Division, Product, SalesQuotation, Unit, Upazila, User, WebsiteOrder};
use Database\Seeders\SalesPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class WebsiteOrderCustomerLinkTest extends TestCase
{
    use RefreshDatabase;

    public static function buyerTypes(): array
    {
        return [['depot'], ['dealer'], ['general-customer']];
    }

    #[DataProvider('buyerTypes')]
    public function test_website_draft_creates_and_reuses_the_correct_customer(string $type): void
    {
        [$admin, $order] = $this->fixture($type);
        $payload = $this->payload($order);
        $create = '/erp/sales/quotations/create?website_order='.$order->id;
        $post = '/erp/sales/website-orders/'.$order->id.'/quotation';
        $this->actingAs($admin)->get($create)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('ERP/Sales/Quotations/Form')->where('websiteOrder.customer_id', null)
            ->where('websiteOrder.can_create_customer', true));
        $this->assertDatabaseCount('customers', 0);

        // A failed quotation must not leave an orphan CRM customer or link.
        $bad = $payload;
        $bad['items'][0]['quantity'] = '0';
        $this->from($create)->post($post, $bad)->assertSessionHasErrors();
        $this->assertDatabaseCount('website_buyer_customers', 0);
        $this->assertDatabaseCount('customers', 0);
        $this->assertSame('pending', $order->fresh()->status);

        $this->from($create)->post($post, $payload)->assertSessionHasNoErrors()->assertRedirect();
        $quote = SalesQuotation::findOrFail($order->fresh()->sales_quotation_id);
        $customer = Customer::findOrFail($quote->customer_id);
        $this->assertSame('draft', $quote->status);
        $this->assertSame($order->buyer_name, $customer->name);
        $this->assertSame('Website delivery address', $quote->shipping_address_snapshot['label']);
        $this->assertDatabaseCount('website_buyer_customers', 1);
        $this->assertDatabaseCount('customers', 1);

        $second = $this->anotherOrder($order);
        $this->get('/erp/sales/quotations/create?website_order='.$second->id)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('websiteOrder.customer_id', $customer->id)->has('catalog.customers', 1));
        $this->post('/erp/sales/website-orders/'.$second->id.'/quotation', $this->payload($second))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($customer->id, SalesQuotation::findOrFail($second->fresh()->sales_quotation_id)->customer_id);
        $this->assertDatabaseCount('customers', 1);
        $this->assertDatabaseCount('website_buyer_customers', 1);

        $this->post($post, $payload)->assertSessionHasErrors('status');
        $this->assertDatabaseCount('sales_quotations', 2);
    }

    public function test_existing_customer_link_and_cross_company_or_wrong_buyer_rejection(): void
    {
        [$admin, $order] = $this->fixture('depot');
        $otherCompany = Company::create(['name' => 'Other', 'code' => 'WBC-OTHER', 'currency_code' => 'BDT', 'status' => 'active']);
        $other = Customer::create(['company_id' => $otherCompany->id, 'name' => 'Different company', 'phone' => '01700000000']);
        $existing = Customer::create(['company_id' => $order->company_id, 'name' => 'CRM depot', 'phone' => '01700000000']);
        $wrong = Customer::create(['company_id' => $order->company_id, 'name' => 'Different customer', 'phone' => '01700000001']);
        $post = '/erp/sales/website-orders/'.$order->id.'/quotation';
        $this->actingAs($admin)->post($post, [...$this->payload($order), 'customer_id' => $other->id])->assertSessionHasErrors('customer_id');
        $this->post($post, [...$this->payload($order), 'customer_id' => $existing->id])->assertSessionHasNoErrors()->assertRedirect();
        $second = $this->anotherOrder($order);
        $this->post('/erp/sales/website-orders/'.$second->id.'/quotation', [...$this->payload($second), 'customer_id' => $wrong->id])
            ->assertSessionHasErrors('customer_id');
        $this->assertSame('pending', $second->fresh()->status);
        $this->assertDatabaseCount('website_buyer_customers', 1);
        $this->assertDatabaseCount('customers', 3);
    }

    public function test_submitted_website_quote_validity_extension_preserves_link_and_requires_resubmission(): void
    {
        [$admin, $order] = $this->fixture('depot');
        $this->actingAs($admin)->post('/erp/sales/website-orders/'.$order->id.'/quotation', $this->payload($order))
            ->assertSessionHasNoErrors()->assertRedirect();
        $quote = SalesQuotation::findOrFail($order->fresh()->sales_quotation_id);
        $base = '/erp/sales/quotations/'.$quote->id;
        $this->post($base.'/submit', ['revision' => $quote->revision])->assertSessionHasNoErrors()->assertRedirect();
        $quote->refresh();
        $this->assertSame('submitted', $quote->status);
        $revision = $quote->revision;
        $old = $quote->valid_until->format('Y-m-d');
        $new = now()->addDays(60)->toDateString();
        $payload = ['revision' => $revision, 'valid_until' => $new, 'reason' => 'Buyer needs more time'];
        $oldItemIds = $quote->items()->pluck('id')->all();
        $oldTotal = $quote->grand_total;

        $this->actingAs(User::findOrFail($order->user_id))->post($base.'/extend-validity', $payload)->assertForbidden();
        $this->actingAs($admin)->from($base)->post($base.'/extend-validity', [...$payload, 'revision' => $revision - 1])->assertSessionHasErrors('revision');
        $this->post($base.'/extend-validity', [...$payload, 'valid_until' => $old])->assertSessionHasErrors('valid_until');
        $this->post($base.'/extend-validity', [...$payload, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->assertSame('submitted', $quote->fresh()->status);
        $this->assertSame($old, $quote->fresh()->valid_until->format('Y-m-d'));

        $this->post($base.'/extend-validity', $payload)->assertSessionHasNoErrors()->assertRedirect($base);
        $revised = $quote->fresh();
        $this->assertSame('draft', $revised->status);
        $this->assertSame($new, $revised->valid_until->format('Y-m-d'));
        $this->assertNull($revised->submitted_at);
        $this->assertSame($revision + 1, $revised->revision);
        $this->assertSame($quote->number, $revised->number);
        $this->assertSame($quote->customer_id, $revised->customer_id);
        $this->assertSame($oldTotal, $revised->grand_total);
        $this->assertSame($oldItemIds, $revised->items()->pluck('id')->all());
        $this->assertSame($revised->id, $order->fresh()->sales_quotation_id);
        $this->assertDatabaseCount('website_buyer_customers', 1);

        $event = \App\Models\SalesDocumentEvent::query()->where('document_type', 'quotation')->where('document_id', $quote->id)->latest('id')->firstOrFail();
        $this->assertSame('edit', $event->action);
        $this->assertSame($old, $event->before_payload['valid_until']);
        $this->assertSame($new, $event->after_payload['changes']['valid_until']);
        $this->assertStringContainsString('Buyer needs more time', $event->reason);

        $this->post($base.'/submit', ['revision' => $revised->revision])->assertSessionHasNoErrors()->assertRedirect();
        $revised->refresh();
        $approver = User::factory()->create();
        $approver->assignRole(Role::findOrCreate('super-admin', 'web'));
        $this->actingAs($approver)->post($base.'/approve', ['revision' => $revised->revision])->assertSessionHasNoErrors()->assertRedirect();
        $revised->refresh();
        $this->assertSame('approved', $revised->status);
        $this->post($base.'/extend-validity', [...$payload, 'revision' => $revised->revision, 'valid_until' => now()->addDays(90)->toDateString()])
            ->assertSessionHasErrors('status');
        $this->assertSame('approved', $revised->fresh()->status);
        $this->assertSame($new, $revised->fresh()->valid_until->format('Y-m-d'));
    }

    private function anotherOrder(WebsiteOrder $order): WebsiteOrder
    {
        $copy = $order->fresh()->replicate();
        $copy->forceFill(['reference' => 'WEB-'.Str::upper(Str::random(12)), 'submission_id' => (string) Str::uuid(),
            'status' => 'pending', 'sales_quotation_id' => null, 'reviewed_by' => null, 'reviewed_at' => null])->save();

        return $copy;
    }

    private function payload(WebsiteOrder $order): array
    {
        return ['company_id' => $order->company_id, 'customer_id' => '',
            'document_date' => now()->toDateString(), 'valid_until' => now()->addDays(30)->toDateString(),
            'items' => [['product_id' => $order->product_id, 'quantity' => '10', 'unit_price' => '250', 'discount_percent' => '0', 'tax_percent' => '0']]];
    }

    private function fixture(string $type): array
    {
        $this->seed(SalesPermissionSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        $buyer = User::factory()->create();
        $buyer->assignRole(Role::findOrCreate($type, 'web'));
        $company = Company::create(['name' => 'Website buyer', 'code' => 'WBC-A', 'currency_code' => 'BDT', 'status' => 'active']);
        $unit = Unit::create(['company_id' => $company->id, 'name' => 'Liter', 'short_name' => 'L', 'is_active' => true]);
        $product = Product::create(['company_id' => $company->id, 'unit_id' => $unit->id, 'name' => 'Block care', 'selling_price' => '250.00', 'is_active' => true, 'has_variants' => false]);
        $division = Division::create(['name' => 'Division', 'is_active' => true]);
        $district = District::create(['division_id' => $division->id, 'name' => 'District', 'is_active' => true]);
        $upazila = Upazila::create(['district_id' => $district->id, 'name' => 'Upazila', 'is_active' => true]);
        $depot = $dealer = null;
        if ($type !== 'general-customer') {
            $depot = Depot::create(['company_id' => $company->id, 'division_id' => $division->id, 'district_id' => $district->id,
                'name' => 'Faruk Traders', 'manager_user_id' => $type === 'depot' ? $buyer->id : null, 'is_active' => true]);
            $application = ['company_id' => $company->id, 'depot_id' => $depot->id, 'business_name' => 'Business',
                'proprietor_name' => 'Buyer', 'phone' => '01700000000', 'business_address' => 'Address', 'status' => 'approved'];
            DepotApplication::withoutEvents(fn () => DepotApplication::create($application));
            if ($type === 'dealer') {
                $dealer = Dealer::create(['company_id' => $company->id, 'depot_id' => $depot->id, 'upazila_id' => $upazila->id, 'business_name' => 'Dealer', 'manager_user_id' => $buyer->id, 'is_active' => true]);
                DealerApplication::withoutEvents(fn () => DealerApplication::create([...$application, 'dealer_id' => $dealer->id,
                    'upazila_id' => $upazila->id, 'public_token' => (string) Str::uuid()]));
            }
        }
        $order = WebsiteOrder::create([
            'reference' => 'WEB-'.Str::upper(Str::random(12)), 'submission_id' => (string) Str::uuid(),
            'user_id' => $buyer->id, 'buyer_email' => $buyer->email, 'company_id' => $company->id,
            'buyer_type' => $type, 'buyer_name' => $dealer?->business_name ?? $depot?->name ?? $buyer->name,
            'depot_id' => $depot?->id, 'dealer_id' => $dealer?->id, 'section_id' => 1,
            'product_id' => $product->id, 'product_name' => $product->name, 'unit_id' => $unit->id, 'unit_name' => 'L',
            'quantity' => '10', 'currency_code' => 'BDT', 'price_visible' => true, 'unit_price' => '250', 'subtotal' => '2500',
            'recipient' => 'Buyer', 'phone' => '01700000000', 'address' => 'Order address',
            'division_id' => $division->id, 'division_name' => $division->name, 'district_id' => $district->id, 'district_name' => $district->name,
            'upazila_id' => $upazila->id, 'upazila_name' => $upazila->name, 'status' => 'pending',
        ]);

        return [$admin, $order];
    }
}
