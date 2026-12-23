<?php

use App\Models\{Company, InventoryBalance, OpeningStock, Product, StockMovement, StockTransfer, User, Warehouse};
use App\Services\Inventory\{InventoryService, StockTransferService, InventoryCleanup};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Database\Seeders\InventoryCleanupPermissionSeeder;

function testRemovalFixture(): array
{
    $company = Company::create(['name' => 'Test deletion', 'code' => 'TD-'.Str::random(10), 'status' => 'active']);
    $unitId = DB::table('units')->insertGetId(['company_id' => $company->id, 'name' => 'Pieces', 'short_name' => 'pcs', 'decimal_places' => 4, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $warehouse = Warehouse::create(['company_id' => $company->id, 'name' => 'Source', 'code' => 'S-'.Str::random(10), 'is_active' => true]);
    $destination = Warehouse::create(['company_id' => $company->id, 'name' => 'Destination', 'code' => 'D-'.Str::random(10), 'is_active' => true]);
    $product = Product::create(['company_id' => $company->id, 'unit_id' => $unitId, 'name' => 'Test product', 'product_type' => 'physical', 'track_inventory' => true, 'has_variants' => false, 'allow_negative_stock' => false, 'is_active' => true]);
    Role::findOrCreate('super-admin', 'web');
    app(InventoryCleanupPermissionSeeder::class)->run();
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');
    return compact('company', 'warehouse', 'destination', 'product', 'admin');
}

function testRemovalOpening(array $f, Warehouse $warehouse, string $qty, string $cost): OpeningStock
{
    $source = OpeningStock::create([
        'company_id' => $f['company']->id, 'warehouse_id' => $warehouse->id,
        'document_number' => 'OS-TEST-'.Str::random(10), 'document_date' => now()->toDateString(),
        'status' => 'draft', 'total_items' => 1, 'total_quantity' => $qty, 'total_value' => bcmul($qty, $cost, 4),
        'created_by' => $f['admin']->id,
    ]);
    $source->items()->create(['product_id' => $f['product']->id, 'product_variant_id' => null, 'quantity' => $qty, 'unit_cost' => $cost, 'total_cost' => bcmul($qty, $cost, 4)]);
    test()->actingAs($f['admin'])->post('/erp/inventory/opening-stocks/'.$source->id.'/post')->assertRedirect()->assertSessionHasNoErrors();
    return $source->fresh();
}

function testRemovalTransfer(array $f, string $quantity): StockTransfer
{
    $source = StockTransfer::create([
        'company_id' => $f['company']->id, 'source_warehouse_id' => $f['warehouse']->id,
        'destination_warehouse_id' => $f['destination']->id, 'document_number' => 'ST-TEST-'.Str::random(10),
        'transfer_date' => now()->toDateString(), 'status' => 'draft', 'created_by' => $f['admin']->id,
    ]);
    $source->items()->create(['product_id' => $f['product']->id, 'product_variant_id' => null, 'variant_key' => 0, 'quantity' => $quantity]);
    return app(StockTransferService::class)->post($source, $f['admin']->id);
}

function testRemovalMovement($source): StockMovement
{
    return StockMovement::query()->where('reference_type', $source::class)->where('reference_id', $source->id)->firstOrFail();
}

function testRemovalBalance(array $f, Warehouse $warehouse): InventoryBalance
{
    return InventoryBalance::query()->where('company_id', $f['company']->id)->where('warehouse_id', $warehouse->id)
        ->where('product_id', $f['product']->id)->where('variant_key', 0)->firstOrFail();
}

function testRemovalPayload(array $override = []): array
{
    return array_replace(['operation' => 'delete_test', 'reason' => 'Confirmed test transaction only', 'confirmation' => 'DELETE TEST DATA'], $override);
}

it('undoes complete transfers newest first and restores original weighted costs and opening quantities', function () {
    $f = testRemovalFixture();
    $opening = testRemovalOpening($f, $f['warehouse'], '104', '1450');
    $destination = testRemovalOpening($f, $f['destination'], '20', '1000');
    $first = testRemovalTransfer($f, '50');
    $firstBalance = testRemovalBalance($f, $f['destination'])->average_cost;
    $second = testRemovalTransfer($f, '10');
    $secondMovement = testRemovalMovement($second);
    $firstMovement = testRemovalMovement($first);
    app(InventoryCleanup::class)->perform($f['admin'], 'movement', $secondMovement->id, 'archive', 'Test archive');
    app(InventoryCleanup::class)->perform($f['admin'], 'transfer', $second->id, 'archive', 'Test archive');
    $this->actingAs($f['admin'])->post('/erp/inventory/cleanup/movement/'.$firstMovement->id, testRemovalPayload())->assertSessionHasErrors('cleanup');
    expect(testRemovalBalance($f, $f['warehouse'])->quantity_on_hand)->toBe('44.0000');
    expect(testRemovalBalance($f, $f['destination'])->quantity_on_hand)->toBe('80.0000');

    $this->post('/erp/inventory/cleanup/movement/'.$secondMovement->id, testRemovalPayload())->assertRedirect()->assertSessionHasNoErrors();
    expect($second->fresh())->toBeNull();
    expect(StockMovement::query()->where('reference_type', StockTransfer::class)->where('reference_id', $second->id)->count())->toBe(0);
    expect(testRemovalBalance($f, $f['warehouse'])->quantity_on_hand)->toBe('54.0000');
    expect(testRemovalBalance($f, $f['destination'])->quantity_on_hand)->toBe('70.0000');
    expect(testRemovalBalance($f, $f['destination'])->average_cost)->toBe($firstBalance);
    $this->assertDatabaseMissing('inventory_cleanup_archives', ['target_type' => 'movement', 'target_id' => $secondMovement->id]);
    $this->assertDatabaseMissing('inventory_cleanup_archives', ['target_type' => 'transfer', 'target_id' => $second->id]);
    $this->assertDatabaseHas('inventory_cleanup_events', ['target_type' => 'transfer', 'target_id' => $second->id, 'operation' => 'delete_test']);
    $this->assertDatabaseMissing('stock_transfer_items', ['stock_transfer_id' => $second->id]);

    $this->post('/erp/inventory/cleanup/movement/'.$firstMovement->id, testRemovalPayload())->assertRedirect()->assertSessionHasNoErrors();
    expect(testRemovalBalance($f, $f['warehouse'])->quantity_on_hand)->toBe('104.0000');
    expect(testRemovalBalance($f, $f['destination'])->quantity_on_hand)->toBe('20.0000');
    expect(testRemovalBalance($f, $f['destination'])->average_cost)->toBe('1000.0000');
    $this->post('/erp/inventory/cleanup/movement/'.testRemovalMovement($opening)->id, testRemovalPayload())->assertRedirect()->assertSessionHasNoErrors();
    $this->post('/erp/inventory/cleanup/movement/'.testRemovalMovement($destination)->id, testRemovalPayload())->assertRedirect()->assertSessionHasNoErrors();
    expect(testRemovalBalance($f, $f['warehouse'])->quantity_on_hand)->toBe('0.0000');
    expect(testRemovalBalance($f, $f['warehouse'])->average_cost)->toBe('0.0000');
    expect(testRemovalBalance($f, $f['warehouse'])->last_movement_at)->toBeNull();
    expect(StockMovement::query()->where('company_id', $f['company']->id)->count())->toBe(0);
    expect(DB::table('journal_entries')->where('company_id', $f['company']->id)->count())->toBe(0);
});

it('denies staff even with the permission and requires exact typed confirmation', function () {
    $f = testRemovalFixture();
    $opening = testRemovalOpening($f, $f['warehouse'], '10', '100');
    $movement = testRemovalMovement($opening);
    $staff = User::factory()->create();
    $staff->givePermissionTo('erp.stock-movements.delete', 'erp.opening-stocks.delete');
    $this->actingAs($staff)->post('/erp/inventory/cleanup/movement/'.$movement->id, testRemovalPayload())->assertForbidden();
    $this->actingAs($f['admin'])->post('/erp/inventory/cleanup/movement/'.$movement->id, testRemovalPayload(['confirmation' => 'DELETE']))->assertSessionHasErrors('cleanup');
    expect($movement->fresh())->not->toBeNull();
    expect(DB::table('inventory_cleanup_events')->where('operation', 'delete_test')->count())->toBe(0);
});

it('blocks referenced sales movements, reservations, mismatched balance and activated accounting', function () {
    $f = testRemovalFixture();
    $opening = testRemovalOpening($f, $f['warehouse'], '10', '100');
    $movement = testRemovalMovement($opening);
    $balance = testRemovalBalance($f, $f['warehouse']);
    $balance->forceFill(['quantity_reserved' => '1'])->save();
    $this->actingAs($f['admin'])->post('/erp/inventory/cleanup/movement/'.$movement->id, testRemovalPayload())->assertSessionHasErrors('cleanup');
    $balance->forceFill(['quantity_reserved' => '0', 'average_cost' => '99'])->save();
    $this->post('/erp/inventory/cleanup/movement/'.$movement->id, testRemovalPayload())->assertSessionHasErrors('cleanup');
    $balance->forceFill(['average_cost' => '100'])->save();

    $unlinked = app(InventoryService::class)->stockOut($f['warehouse'], $f['product'], '1', StockMovement::TYPE_SALE, '100');
    $this->post('/erp/inventory/cleanup/movement/'.$unlinked->id, testRemovalPayload())->assertSessionHasErrors('cleanup');
    expect($unlinked->fresh())->not->toBeNull();

    DB::table('accounting_company_settings')->insert([
        'company_id' => $f['company']->id, 'state' => 'enabled', 'functional_currency' => 'BDT',
        'configured_by' => $f['admin']->id, 'activated_by' => $f['admin']->id, 'activated_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->post('/erp/inventory/cleanup/movement/'.$movement->id, testRemovalPayload())->assertSessionHasErrors('cleanup');
    expect($opening->fresh())->not->toBeNull();
    expect(DB::table('inventory_cleanup_events')->where('operation', 'delete_test')->count())->toBe(0);
});
