<?php

use App\Models\{Company, InventoryBalance, InventoryReorderSetting, OpeningStock, Product, StockMovement, StockTransfer, User, Warehouse};
use App\Services\Inventory\InventoryCleanup;
use App\Services\Inventory\InventoryService;
use Database\Seeders\InventoryCleanupPermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

function cleanupFixture(): array
{
    $company = Company::create(['name' => 'Cleanup test', 'code' => 'CL-'.Str::random(10), 'status' => 'active']);
    $unitId = DB::table('units')->insertGetId(['company_id' => $company->id, 'name' => 'Pieces', 'short_name' => 'pcs', 'decimal_places' => 4, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $warehouse = Warehouse::create(['company_id' => $company->id, 'name' => 'Source', 'code' => 'S-'.Str::random(10), 'is_active' => true]);
    $destination = Warehouse::create(['company_id' => $company->id, 'name' => 'Destination', 'code' => 'D-'.Str::random(10), 'is_active' => true]);
    $product = Product::create(['company_id' => $company->id, 'unit_id' => $unitId, 'name' => 'Test product', 'product_type' => 'physical', 'track_inventory' => true, 'has_variants' => false, 'allow_negative_stock' => false, 'is_active' => true]);
    Role::findOrCreate('super-admin', 'web');
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');
    app(InventoryCleanupPermissionSeeder::class)->run();
    return compact('company', 'warehouse', 'destination', 'product', 'admin');
}

function cleanupIdentity(array $f): array
{
    return ['company_id' => $f['company']->id, 'warehouse_id' => $f['warehouse']->id, 'product_id' => $f['product']->id, 'product_variant_id' => null, 'variant_key' => 0];
}

it('requires Super Admin even when a staff member has the delete permission directly', function () {
    $f = cleanupFixture();
    $staff = User::factory()->create();
    $staff->givePermissionTo('erp.inventory-stock.delete', 'erp.opening-stocks.delete', 'erp.stock-transfers.delete');
    $balance = InventoryBalance::create(cleanupIdentity($f));
    $opening = OpeningStock::create(['company_id' => $f['company']->id, 'warehouse_id' => $f['warehouse']->id, 'document_number' => 'OS-TEST', 'document_date' => now()->toDateString(), 'status' => 'draft']);
    $transfer = StockTransfer::create(['company_id' => $f['company']->id, 'source_warehouse_id' => $f['warehouse']->id, 'destination_warehouse_id' => $f['destination']->id, 'document_number' => 'ST-TEST', 'transfer_date' => now()->toDateString(), 'status' => 'draft']);
    $this->actingAs($staff)->post('/erp/inventory/cleanup/balance/'.$balance->id, ['operation' => 'delete', 'reason' => 'Test removal'])->assertForbidden();
    $this->delete('/erp/inventory/opening-stocks/'.$opening->id, ['reason' => 'Test removal'])->assertForbidden();
    $this->delete('/erp/inventory/stock-transfers/'.$transfer->id, ['reason' => 'Test removal'])->assertForbidden();
    expect(DB::table('inventory_cleanup_events')->count())->toBe(0);
});

it('deletes an unused zero balance and records the reason without any ledger entries', function () {
    $f = cleanupFixture();
    $balance = InventoryBalance::create(cleanupIdentity($f));
    $journals = DB::table('journal_entries')->count();
    $this->actingAs($f['admin'])->post('/erp/inventory/cleanup/balance/'.$balance->id, ['operation' => 'delete', 'reason' => 'Unused test balance'])->assertRedirect();
    $this->assertDatabaseMissing('inventory_balances', ['id' => $balance->id]);
    $this->assertDatabaseHas('inventory_cleanup_events', ['target_type' => 'balance', 'target_id' => $balance->id, 'operation' => 'delete', 'actor_id' => $f['admin']->id, 'reason' => 'Unused test balance']);
    expect(DB::table('journal_entries')->count())->toBe($journals);
});

it('protects stocked balances and historical movements; archive and restore do not change inventory or accounting', function () {
    $f = cleanupFixture();
    $movement = app(InventoryService::class)->stockIn($f['warehouse'], $f['product'], '5.0000', StockMovement::TYPE_OPENING_STOCK, '12.0000');
    $balance = InventoryBalance::query()->where(cleanupIdentity($f))->firstOrFail();
    $journals = DB::table('journal_entries')->count();
    $attributes = $balance->getAttributes();
    $this->actingAs($f['admin'])->post('/erp/inventory/cleanup/balance/'.$balance->id, ['operation' => 'delete', 'reason' => 'Not safe'])->assertSessionHasErrors('cleanup');
    $this->post('/erp/inventory/cleanup/movement/'.$movement->id, ['operation' => 'delete', 'reason' => 'Not safe'])->assertSessionHasErrors('cleanup');
    $this->post('/erp/inventory/cleanup/movement/'.$movement->id, ['operation' => 'archive', 'reason' => 'Archive old history'])->assertRedirect();
    expect(InventoryCleanup::archived($movement, 'movement'))->toBeTrue();
    $this->post('/erp/inventory/cleanup/movement/'.$movement->id, ['operation' => 'restore', 'reason' => 'Restore history'])->assertRedirect();
    expect(InventoryCleanup::archived($movement, 'movement'))->toBeFalse();
    expect($balance->fresh()->getAttributes())->toBe($attributes);
    expect($movement->fresh())->not->toBeNull();
    expect(DB::table('journal_entries')->count())->toBe($journals);
});

it('deletes a real draft but blocks posted documents and prevents unreasoned deletion', function () {
    $f = cleanupFixture();
    $make = fn ($status, $number) => OpeningStock::create(['company_id' => $f['company']->id, 'warehouse_id' => $f['warehouse']->id, 'document_number' => $number, 'document_date' => now()->toDateString(), 'status' => $status, 'posted_at' => $status === 'posted' ? now() : null]);
    $draft = $make('draft', 'OS-DRAFT');
    $posted = $make('posted', 'OS-POSTED');
    $this->actingAs($f['admin'])->delete('/erp/inventory/opening-stocks/'.$draft->id)->assertSessionHasErrors('reason');
    $this->delete('/erp/inventory/opening-stocks/'.$posted->id, ['reason' => 'Incorrect deletion'])->assertSessionHasErrors('cleanup');
    $this->delete('/erp/inventory/opening-stocks/'.$draft->id, ['reason' => 'Unused draft'])->assertRedirect();
    expect($draft->fresh())->toBeNull();
    expect($posted->fresh())->not->toBeNull();
});

it('resets only a warehouse reorder override without deleting live stock', function () {
    $f = cleanupFixture();
    $balance = InventoryBalance::create(cleanupIdentity($f));
    $override = InventoryReorderSetting::create(cleanupIdentity($f) + ['reorder_level' => '10.0000', 'minimum_stock' => '5.0000']);
    $this->actingAs($f['admin'])->post('/erp/inventory/cleanup/reorder/'.$override->id, ['operation' => 'delete', 'reason' => 'Return to default thresholds'])->assertRedirect();
    expect($override->fresh())->toBeNull();
    expect($balance->fresh())->not->toBeNull();
});
