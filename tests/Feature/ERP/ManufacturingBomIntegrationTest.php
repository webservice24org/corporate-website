<?php

declare(strict_types=1);

namespace Tests\Feature\ERP;

use App\Models\Accounting\Account;
use App\Models\Accounting\AccountGroup;
use App\Models\Accounting\AccountingCashAccount;
use App\Models\Accounting\AccountingCutover;
use App\Models\Accounting\AccountingMappingVersion;
use App\Models\Accounting\AccountingSourceEffect;
use App\Models\Accounting\JournalEntryLine;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Models\CustomerReceiptAllocation;
use App\Models\Employee;
use App\Models\InventoryBalance;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesCreditNote;
use App\Models\SalesDelivery;
use App\Models\SalesDeliveryItem;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\SalesStockReservation;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ERP\Accounting\AccountingAccountService;
use App\Services\ERP\Accounting\AccountingCalendarService;
use App\Services\ERP\Accounting\AccountingCashAccountService;
use App\Services\ERP\Accounting\AccountingMappingCatalog;
use App\Services\ERP\Accounting\AccountingMappingService;
use App\Services\ERP\Accounting\AccountingSetupService;
use App\Services\ERP\Accounting\Source\AccountingSourceOrchestrator;
use App\Services\ERP\Accounting\Source\AccountingSourceReconciliation;
use App\Services\ERP\Sales\CustomerReceiptService;
use App\Services\ERP\Sales\SalesCreditNoteService;
use App\Services\ERP\Sales\SalesDeliveryService;
use App\Services\ERP\Sales\SalesInvoiceBalanceService;
use App\Services\ERP\Sales\SalesInvoiceService;
use App\Services\ERP\Sales\SalesOrderService;
use App\Services\ERP\Sales\SalesQuotationService;
use App\Services\ERP\Sales\SalesReservationService;
use App\Services\ERP\Sales\SalesReturnService;
use Carbon\CarbonImmutable;
use Database\Seeders\AccountingPermissionSeeder;
use Database\Seeders\SalesPermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class ManufacturingBomIntegrationTest extends TestCase
{
    use RefreshDatabase { refreshDatabase as private refreshIsolatedDatabase; }

    public function refreshDatabase(): void
    {
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:' || config('database.connections.sqlite.url')) {
            throw new \LogicException('Production integration tests require an isolated SQLite :memory: database.');
        }
        $this->refreshIsolatedDatabase();
    }

    private AccountingCashAccount $cash;

    private AccountingCashAccount $bank;

    private Company $company;

    private Customer $customer;

    private Unit $unit;

    private Product $product;

    private Warehouse $warehouse;

    private User $creator;

    private User $approver;

    private User $actor;

    private AccountingMappingService $service;

    /** @var array<string, int> */
    private array $mapping;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(SalesPermissionSeeder::class);
        $this->seed(AccountingPermissionSeeder::class);
        $this->travelTo(CarbonImmutable::parse('2026-10-16 12:00:00', 'Asia/Dhaka'));
        $this->company = $this->newCompany('SALE-A');
        $this->creator = $this->admin();
        $this->approver = $this->admin();
        $this->actor = $this->creator;
        $this->customer = Customer::query()->create(['company_id' => $this->company->getKey(), 'name' => 'Sales customer', 'phone' => '01700000000', 'credit_limit' => '100000.00', 'is_active' => true]);
        $this->unit = Unit::query()->create(['company_id' => $this->company->getKey(), 'name' => 'Piece', 'short_name' => 'pc', 'decimal_places' => 0, 'is_active' => true]);
        $this->product = $this->product('Physical');
        $this->warehouse = $this->warehouse('DISPATCH-WH');
        // Synthetic accounting activation is isolated TEST setup, not a production cutover instruction.
        $this->product->forceFill(['cost_price' => '5.00'])->save();
        app(AccountingSetupService::class)->initialize($this->actor, (int) $this->company->getKey());
        $this->service = app(AccountingMappingService::class);
        $this->mapping = $this->chart($this->company);
        $this->publish();
        app(AccountingCashAccountService::class)->initialize($this->creator, (int) $this->company->getKey(), 'Receipt fixture finance account setup');
        $this->cash = AccountingCashAccount::query()->where('company_id', $this->company->getKey())->where('role', 'cash:MAIN')->firstOrFail();
        $this->bank = AccountingCashAccount::query()->where('company_id', $this->company->getKey())->where('role', 'bank:CURRENT')->firstOrFail();
        $calendar = app(AccountingCalendarService::class);
        $year = $calendar->saveYear($this->actor, ['company_id' => $this->company->getKey(), 'code' => 'FY26', 'name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'reason' => 'Sales integration fixture']);
        $calendar->savePeriod($this->actor, (int) $year->getKey(), ['company_id' => $this->company->getKey(), 'code' => 'OCT', 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-31', 'reason' => 'Sales integration fixture']);
        DB::table('accounting_company_settings')->where('company_id', $this->company->getKey())->update(['state' => 'enabled', 'activation_date' => '2026-10-01', 'activated_by' => $this->actor->getKey(), 'activated_at' => now()]);
        AccountingCutover::query()->create(['company_id' => $this->company->getKey(), 'cutover_date' => '2026-10-01', 'strategy' => 'snapshot', 'status' => 'activated', 'created_by' => $this->actor->getKey(), 'approved_by' => $this->approver->getKey(), 'approved_at' => now(), 'activated_by' => $this->actor->getKey(), 'activated_at' => now(), 'manifest_hash' => str_repeat('a', 64), 'reconciliation_hash' => str_repeat('b', 64), 'revision' => 1]);
    }

    private function admin(): User
    {
        $actor = User::factory()->create();
        $actor->assignRole('super-admin');

        return $actor;
    }

    private function product(string $name, string $type = 'physical', bool $tracked = true): Product
    {
        return Product::query()->create(['company_id' => $this->company->getKey(), 'unit_id' => $this->unit->getKey(), 'name' => $name, 'product_type' => $type, 'track_inventory' => $tracked, 'has_variants' => false, 'is_active' => true, 'selling_price' => '10.00']);
    }

    private function warehouse(string $code): Warehouse
    {
        return Warehouse::query()->create(['company_id' => $this->company->getKey(), 'code' => $code, 'name' => $code, 'is_active' => true]);
    }

    private function stock(Product $product, ?Warehouse $warehouse = null, ?ProductVariant $variant = null): InventoryBalance
    {
        return InventoryBalance::query()->create(['company_id' => $this->company->getKey(), 'warehouse_id' => ($warehouse ?? $this->warehouse)->getKey(), 'product_id' => $product->getKey(), 'product_variant_id' => $variant?->getKey(), 'variant_key' => $variant?->getKey() ?? 0, 'quantity_on_hand' => '10.0000', 'quantity_reserved' => '0.0000', 'average_cost' => '5.0000']);
    }

    /** @param list<array<string, mixed>>|null $items */
    private function order(?array $items = null, bool $confirmed = true): SalesOrder
    {
        $today = now('Asia/Dhaka')->toDateString();
        $quotes = app(SalesQuotationService::class);
        $quote = $quotes->save($this->creator, ['company_id' => $this->company->getKey(), 'customer_id' => $this->customer->getKey(), 'document_date' => $today, 'valid_until' => now('Asia/Dhaka')->addDays(30)->toDateString(), 'notes' => 'Source quotation terms', 'items' => $items ?? [['product_id' => $this->product->getKey(), 'quantity' => '6', 'unit_price' => '10', 'discount_percent' => '0', 'tax_percent' => '0']]]);
        foreach ([['submit', $this->creator], ['approve', $this->approver], ['send', $this->creator], ['accept', $this->creator]] as [$action, $actor]) {
            $quote = $quotes->transition($actor, (int) $quote->getKey(), $action, (int) $quote->getAttribute('revision'));
        }
        $orders = app(SalesOrderService::class);
        $order = $orders->create($this->creator, ['company_id' => $this->company->getKey(), 'sales_quotation_id' => $quote->getKey(), 'document_date' => $today]);
        if ($confirmed) {
            foreach ([['submit', $this->creator], ['approve', $this->approver], ['confirm', $this->creator]] as [$action, $actor]) {
                $order = $orders->transition($actor, (int) $order->getKey(), $action, (int) $order->getAttribute('revision'));
            }
        }

        return $order;
    }

    private function line(SalesOrder $order, ?Product $product = null): SalesOrderItem
    {
        return SalesOrderItem::query()->where('sales_order_id', $order->getKey())->where('product_id', ($product ?? $this->product)->getKey())->firstOrFail();
    }

    private function reserve(SalesOrder $order, string $quantity = '6', ?Product $product = null, ?Warehouse $warehouse = null): SalesStockReservation
    {
        $line = $this->line($order, $product);
        app(SalesReservationService::class)->allocate($this->creator, (int) $order->getKey(), ['sales_order_item_id' => $line->getKey(), 'warehouse_id' => ($warehouse ?? $this->warehouse)->getKey(), 'quantity' => $quantity, 'revision' => $order->fresh()->getAttribute('revision'), 'idempotency_key' => (string) Str::uuid()]);

        return SalesStockReservation::query()->where('sales_order_item_id', $line->getKey())->where('warehouse_id', ($warehouse ?? $this->warehouse)->getKey())->firstOrFail();
    }

    /** @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function payload(SalesOrder $order, array $items): array
    {
        return ['company_id' => $this->company->getKey(), 'sales_order_id' => $order->getKey(), 'document_date' => now('Asia/Dhaka')->toDateString(), 'notes' => 'Handle carefully', 'items' => $items];
    }

    private function draft(SalesOrder $order, SalesStockReservation $reservation, string $quantity = '6'): SalesDelivery
    {
        return app(SalesDeliveryService::class)->save($this->creator, $this->payload($order, [['sales_order_item_id' => $reservation->getAttribute('sales_order_item_id'), 'quantity' => $quantity, 'sales_stock_reservation_id' => $reservation->getKey()]]));
    }

    private function postDelivery(SalesDelivery $delivery, ?string $key = null): SalesDelivery
    {
        return app(SalesDeliveryService::class)->post($this->creator, (int) $delivery->getKey(), (int) $delivery->getAttribute('revision'), $key ?? (string) Str::uuid());
    }

    private function invalid(callable $operation, ?string $field = null): void
    {
        try {
            $operation();
            $this->fail('Expected a validation rejection.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
            if ($field !== null) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }
    }

    private function fulfillment(SalesOrder $order, string $quantity = '6'): SalesDelivery
    {
        return $this->postDelivery($this->draft($order, $this->reserve($order, $quantity), $quantity));
    }

    /** @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function invoicePayload(SalesOrder $order, array $items): array
    {
        return ['company_id' => $this->company->getKey(), 'sales_order_id' => $order->getKey(), 'document_date' => now('Asia/Dhaka')->toDateString(), 'due_date' => now('Asia/Dhaka')->addDays(14)->toDateString(), 'notes' => 'Invoice terms', 'items' => $items];
    }

    private function bill(SalesOrder $order, SalesDelivery $delivery, string $quantity = '6'): SalesInvoice
    {
        $source = SalesDeliveryItem::query()->where('sales_delivery_id', $delivery->getKey())->firstOrFail();

        return app(SalesInvoiceService::class)->save($this->creator, $this->invoicePayload($order, [['sales_delivery_item_id' => $source->getKey(), 'quantity' => $quantity]]));
    }

    private function issueInvoice(SalesInvoice $invoice, ?string $key = null): SalesInvoice
    {
        return app(SalesInvoiceService::class)->issue($this->creator, (int) $invoice->getKey(), (int) $invoice->getAttribute('revision'), $key ?? (string) Str::uuid());
    }

    private function newCompany(string $code): Company
    {
        return Company::query()->create(['name' => $code, 'code' => $code, 'status' => 'active', 'currency_code' => 'BDT', 'timezone' => 'Asia/Dhaka']);
    }

    /** @return array<string, int> */
    private function chart(Company $company): array
    {
        app(AccountingAccountService::class)->initializeGroups($this->actor, (int) $company->getKey());
        $catalog = app(AccountingMappingCatalog::class);
        $map = [];
        $number = 1000;
        foreach ([...$catalog->roles(), 'production_wip' => 'asset', 'cash:MAIN' => 'asset', 'bank:CURRENT' => 'asset'] as $role => $category) {
            $group = AccountGroup::query()->where('company_id', $company->getKey())->where('category', $category)->firstOrFail();
            $account = Account::query()->create(['company_id' => $company->getKey(), 'account_group_id' => $group->getKey(), 'code' => (string) $number++, 'name' => $role, 'normal_side' => $role === 'sales_allowances' ? 'debit' : $group->getAttribute('normal_side'), 'is_postable' => true, 'control_role' => $catalog->control($role), 'statement_role' => $catalog->statements($role)[0], 'cash_flow_role' => $catalog->cashRole($role) ? 'cash' : null, 'status' => 'active', 'revision' => 1]);
            $map[$role] = (int) $account->getKey();
        }

        return $map;
    }

    /** @param list<string> $permissions */
    private function staff(array $permissions): User
    {
        $user = User::factory()->create();
        Employee::query()->create(['company_id' => $this->company->getKey(), 'user_id' => $user->getKey(), 'employee_number' => 'MAP-'.$user->getKey(), 'first_name' => 'Finance', 'last_name' => 'User']);
        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function data(array $overrides = []): array
    {
        return ['company_id' => (int) $this->company->getKey(), 'base_version_id' => null, 'effective_from' => '2026-10-01', 'mappings' => $this->mapping, 'reason' => 'Approve initial company posting profile', ...$overrides];
    }

    /** @param array<string, mixed> $overrides */
    private function publish(array $overrides = []): AccountingMappingVersion
    {
        return $this->service->publish($this->actor, $this->data($overrides));
    }


    private function fundWip(string $amount = '50.00'): void
    {
        $journal = app(\App\Services\ERP\Accounting\AccountingJournalDraftService::class)->save($this->creator, [
            'company_id'=>$this->company->id,'accounting_date'=>'2026-10-16','document_date'=>'2026-10-16','currency_code'=>'BDT',
            'description'=>'Fixture — costs already accumulated','reason'=>'Fixture WIP funding','lines'=>[
                ['account_id'=>$this->mapping['production_wip'],'debit'=>$amount,'credit'=>'0.00'],
                ['account_id'=>$this->mapping['general_expense'],'debit'=>'0.00','credit'=>$amount],
            ],
        ]);
        $workflow = app(\App\Services\ERP\Accounting\AccountingJournalWorkflowService::class);
        $journal = $workflow->submit($this->creator,(int)$this->company->id,(int)$journal->id,['revision'=>$journal->revision,'reason'=>'Fixture submit']);
        $journal = $workflow->approve($this->approver,(int)$this->company->id,(int)$journal->id,['revision'=>$journal->revision,'reason'=>'Fixture approval']);
        app(\App\Services\ERP\Accounting\AccountingJournalPostingService::class)->post($this->creator,(int)$this->company->id,(int)$journal->id,['revision'=>$journal->revision,'reason'=>'Fixture post']);
    }

    private function production(string $batch, string $quantity = '10'): \App\Models\ProductionReceipt
    {
        return app(\App\Services\ERP\Manufacturing\ProductionReceiptService::class)->create($this->creator, [
            'company_id'=>$this->company->id,'warehouse_id'=>$this->warehouse->id,'product_id'=>$this->product->id,
            'batch_number'=>$batch,'quantity'=>$quantity,
        ]);
    }


    private function postedConversionAllocation(): int
    {
        $id=(int)$this->company->id;
        $actor=$this->creator;
        $this->actingAs($actor);
        $path='/erp/accounting/manufacturing-costs';
        $this->post($path.'/classify',['company_id'=>$id,'account_id'=>$this->mapping['general_expense'],'bucket'=>'factory_packaging'])->assertSessionHasNoErrors();
        $drafts=app(\App\Services\ERP\Accounting\AccountingJournalDraftService::class);
        $workflow=app(\App\Services\ERP\Accounting\AccountingJournalWorkflowService::class);
        $posting=app(\App\Services\ERP\Accounting\AccountingJournalPostingService::class);
        // Isolated synthetic payable represents a posted approved cost; no bank or control account bypass.
        $original=$drafts->save($actor,[
            'company_id'=>$id,'accounting_date'=>'2026-10-16','document_date'=>'2026-10-16','currency_code'=>'BDT',
            'description'=>'Fixture packaging accrued','reason'=>'Isolated test only','lines'=>[
                ['account_id'=>$this->mapping['general_expense'],'debit'=>'100.00','credit'=>'0.00'],
                ['account_id'=>$this->mapping['payroll_payable'],'debit'=>'0.00','credit'=>'100.00'],
            ],
        ]);
        $original=$workflow->submit($actor,$id,$original->id,['revision'=>$original->revision,'reason'=>'Submit source']);
        $original=$workflow->approve($this->approver,$id,$original->id,['revision'=>$original->revision,'reason'=>'Approve source']);
        $original=$posting->post($actor,$id,$original->id,['revision'=>$original->revision,'reason'=>'Post source']);
        $line=JournalEntryLine::query()->where('journal_entry_id',$original->id)->where('account_id',$this->mapping['general_expense'])->sole();
        $body=['company_id'=>$id,'source_line_id'=>$line->id,'amount'=>'100.00','reason'=>'Eligible packaging'];
        $this->post($path.'/allocate',$body)->assertSessionHasNoErrors();
        $a=DB::table('manufacturing_cost_allocations')->where('company_id',$id)->sole();
        $this->post($path.'/allocate',$body)->assertSessionHasErrors('costing');
        $this->assertSame(1,DB::table('manufacturing_cost_allocations')->count());
        $journal=\App\Models\Accounting\JournalEntry::query()->findOrFail($a->journal_id);
        $this->assertSame('draft',$journal->status);
        $journal=$workflow->submit($actor,$id,$journal->id,['revision'=>$journal->revision,'reason'=>'Submit reclassification']);
        $journal=$workflow->approve($this->approver,$id,$journal->id,['revision'=>$journal->revision,'reason'=>'Approve reclassification']);
        $journal=$posting->post($actor,$id,$journal->id,['revision'=>$journal->revision,'reason'=>'Post reclassification']);
        $this->assertSame('100.00',JournalEntryLine::query()->where('journal_entry_id',$journal->id)->where('account_id',$this->mapping['production_wip'])->sole()->debit);
        $this->assertSame('100.00',JournalEntryLine::query()->where('journal_entry_id',$journal->id)->where('account_id',$this->mapping['general_expense'])->sole()->credit);
        return (int)$a->id;
    }

    public function test_bom_material_issue_actual_cost_and_idempotency(): void
    {
        $c=(int)$this->company->id;$u=$this->actor;
        $bom=app(\App\Services\ERP\Manufacturing\ManufacturingBomService::class);
        $plan=app(\App\Services\ERP\Manufacturing\ProductionPlanningService::class);
        $receipt=app(\App\Services\ERP\Manufacturing\ProductionReceiptService::class);
        $raw=$this->product('Raw material');$balance=$this->stock($raw);
        $allocation=$this->postedConversionAllocation();
        $body=['company_id'=>$c,'title'=>'Recipe 1','product_id'=>$this->product->id,'estimated_conversion_unit'=>'1','reference_sale_unit'=>'20',
            'lines'=>[['product_id'=>$raw->id,'warehouse_id'=>$this->warehouse->id,'quantity_per_unit'=>'2','estimated_unit_cost'=>'4']]];
        $recipe=$bom->publish($u,$body);
        $this->invalid(fn()=>$this->production('STANDALONE','1'));
        $p=$plan->savePlan($u,['company_id'=>$c,'title'=>'BOM fixture','starts_on'=>'2026-10-01','ends_on'=>'2026-10-31','lines'=>[['warehouse_id'=>$this->warehouse->id,'product_id'=>$this->product->id,'target_quantity'=>'6']]]);
        $line=DB::table('production_plan_lines')->where('plan_id',$p)->first();
        $plan->transitionPlan($u,$c,$p,1,'release',null);
        $o=$plan->saveOrder($u,['company_id'=>$c,'plan_id'=>$p,'plan_line_id'=>$line->id,'target_quantity'=>'6','starts_on'=>'2026-10-15','ends_on'=>'2026-10-20','priority'=>'normal']);
        $plan->transitionOrder($u,$c,$o,1,'release',null,null);
        $plan->transitionOrder($u,$c,$o,2,'start',null,null);
        $this->assertSame($recipe,(int)DB::table('manufacturing_order_boms')->where('order_id',$o)->value('bom_id'));
        $bom->publish($u,[...$body,'title'=>'Recipe 2','lines'=>[['product_id'=>$raw->id,'warehouse_id'=>$this->warehouse->id,'quantity_per_unit'=>'3','estimated_unit_cost'=>'4']]]);
        $r=$plan->createReceipt($u,$c,$o,['batch_number'=>'BOM-1','quantity'=>'4']);
        $this->assertSame('bom_estimate',$r->cost_source);
        $this->assertSame('36.00',$r->gl_amount);
        $this->invalid(fn()=>$receipt->post($u,$r)); // review required
        $bom->saveReview($u,$c,(int)$r->id,['reason'=>'Actual packaging','allocations'=>[['allocation_id'=>$allocation,'amount'=>'8']]]);
        $r2=$plan->createReceipt($u,$c,$o,['batch_number'=>'BOM-2','quantity'=>'2']);
        $this->invalid(fn()=>$bom->saveReview($u,$c,(int)$r2->id,['reason'=>'Overallocated','allocations'=>[['allocation_id'=>$allocation,'amount'=>'93']]]));
        $bom->saveReview($u,$c,(int)$r2->id,['reason'=>'No additional conversion','allocations'=>[]]);
        $before=DB::table('journal_entries')->count();
        $r=$receipt->post($u,$r);
        $this->assertSame('bom_actual',$r->cost_source);
        $this->assertSame('48.00',$r->gl_amount);
        $this->assertSame('12.0000',$r->unit_cost);
        $this->assertSame('2.0000',$balance->fresh()->quantity_on_hand);
        $this->assertSame('4.0000',InventoryBalance::query()->where('product_id',$this->product->id)->sole()->quantity_on_hand);
        $this->assertSame($before+2,DB::table('journal_entries')->count());
        $this->assertSame(1,DB::table('manufacturing_material_issues')->count());
        $this->assertSame(1,DB::table('manufacturing_material_issue_lines')->count());
        $receipt->post($u,$r);$this->assertSame($before+2,DB::table('journal_entries')->count());
        $this->invalid(fn()=>$receipt->post($u,$r2)); // raw shortage; no extra movements/journals
        $this->assertSame('draft',$r2->fresh()->status);
        $this->assertSame('2.0000',$balance->fresh()->quantity_on_hand);
        $this->assertSame($before+2,DB::table('journal_entries')->count());
        $this->assertSame(1,DB::table('manufacturing_material_issues')->count());
        $receipt->cancel($u,$r2);
        $plan->transitionOrder($u,$c,$o,3,'close_short','Partial batch','4');
        $plan->transitionPlan($u,$c,$p,2,'close_short','Only four finished units');
    }
}
