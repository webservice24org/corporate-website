<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\{Company, InventoryBalance, OpeningStock, SalesStockReservation, StockMovement, StockTransfer, User};
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Test-only undo of a complete, latest stock posting before accounting is in use.
 * Never edits a journal, rewrites an older movement, or removes a purchase/sale.
 */
final class InventoryTestDataCleanup
{
    public const CONFIRMATION = 'DELETE TEST DATA';

    public function delete(User $actor, int $movementId, string $reason, string $confirmation): void
    {
        InventoryCleanup::authorize($actor, 'movement');
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 1000 || $confirmation !== self::CONFIRMATION) {
            $this->deny('A reason and the exact confirmation DELETE TEST DATA are required.');
        }
        $companyId = (int) StockMovement::query()->findOrFail($movementId)->company_id;

        try {
            DB::transaction(function () use ($actor, $companyId, $movementId, $reason): void {
                // Serialize with inventory, accounting, reservation and alert services.
                Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
                $this->ensureAccountingUnused($companyId);
                $selected = StockMovement::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($movementId);
                [$source, $sourceType, $items, $movements] = $this->sourceGroup($actor, $selected);

                // Reject a partial/malformed document before touching any balance.
                $this->ensureNoLinkedLines($movements);
                $plans = [];
                foreach ($movements->sortBy(fn (StockMovement $m) => $this->position($m)) as $movement) {
                    $key = $this->position($movement);
                    if (isset($plans[$key])) $this->deny('Duplicate stock position in the posting; manual review required.');
                    $plans[$key] = $this->planBalance($movement);
                }

                // Persist a complete audit trail in the same transaction as the undo.
                foreach ($plans as $plan) {
                    $balance = $plan['balance'];
                    $this->audit($actor, $companyId, 'balance', (int) $balance->id, null, $reason, [
                        'before' => $balance->getAttributes(),
                        'after' => $plan['after'],
                        'removed_movement_id' => (int) $plan['movement']->id,
                    ]);
                    if (! $balance->forceFill($plan['after'])->save()) $this->deny('Balance update was rejected.');
                }
                foreach ($movements as $movement) {
                    $this->audit($actor, $companyId, 'movement', (int) $movement->id, $movement->reference_number, $reason, $movement->getAttributes() + [
                        'cleanup_archived' => InventoryCleanup::archived($movement, 'movement'),
                    ]);
                    $this->removeArchive('movement', (int) $movement->id);
                    if (! $movement->delete()) $this->deny('Movement deletion was rejected.');
                }
                if ($source !== null) {
                    $this->audit($actor, $companyId, $sourceType, (int) $source->id, $source->document_number, $reason, $source->getAttributes() + [
                        'items' => $items->map(fn (Model $item) => $item->getAttributes())->all(),
                        'movement_ids' => $movements->pluck('id')->all(),
                        'cleanup_archived' => InventoryCleanup::archived($source, $sourceType),
                    ]);
                    $this->removeArchive($sourceType, (int) $source->id);
                    // Document item foreign keys cascade; the complete item snapshots were retained.
                    if (! $source->delete()) $this->deny('Document deletion was rejected.');
                }
            }, 5);
        } catch (QueryException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23503'], true)) {
                $this->deny('A database dependency prevented deletion. Nothing was changed; review the linked records.');
            }
            throw $e;
        }
    }

    private function ensureAccountingUnused(int $companyId): void
    {
        $setting = DB::table('accounting_company_settings')->where('company_id', $companyId)->lockForUpdate()->first();
        if ($setting && (! in_array($setting->state, ['disabled', 'ready'], true)
                || $setting->activated_at !== null || $setting->cutover_locked_at !== null)) {
            $this->deny('Test deletion is disabled after accounting activation or cutover lock. Use an audited correction instead.');
        }
        if (DB::table('accounting_periods')->where('company_id', $companyId)->where('state', '!=', 'open')->exists()) {
            $this->deny('A financial period is not open. Test deletion is blocked.');
        }
        // Even a non-activated setup can contain manual accounting evidence.
        // Deliberately fail closed for companies with existing financial records.
        foreach (['journal_entries', 'accounting_source_effects', 'accounting_cutovers', 'accounting_cutover_sources',
            'accounting_purchase_events', 'accounting_sales_events', 'accounting_period_close_events'] as $table) {
            if (DB::table($table)->where('company_id', $companyId)->exists()) {
                $this->deny('Accounting records or reconciliation evidence already exist for this company. Test deletion is blocked; use an audited correction instead.');
            }
        }
    }

    /** @return array{?Model, string, Collection, Collection} */
    private function sourceGroup(User $actor, StockMovement $selected): array
    {
        $type = match ($selected->reference_type) {
            OpeningStock::class => 'opening',
            StockTransfer::class => 'transfer',
            default => null,
        };
        if ($type === null) {
            if ($selected->reference_type === null && $selected->reference_id === null && $selected->reference_number === null
                && in_array($selected->movement_type, [StockMovement::TYPE_ADJUSTMENT_IN, StockMovement::TYPE_ADJUSTMENT_OUT], true)
                && $selected->direction === ($selected->movement_type === StockMovement::TYPE_ADJUSTMENT_IN ? 'in' : 'out')) {
                return [null, 'movement', collect(), collect([$selected])];
            }
            $this->deny('Only complete opening-stock and stock-transfer documents, or unlinked manual adjustments, are supported. Purchase, sale, return and other referenced movements need their own correction process.');
        }

        InventoryCleanup::authorize($actor, $type);
        $class = $type === 'opening' ? OpeningStock::class : StockTransfer::class;
        $source = $class::query()->where('company_id', $selected->company_id)->lockForUpdate()->find($selected->reference_id);
        if (! $source || ! $source->isPosted() || ! $source->posted_at || $source->document_number !== $selected->reference_number) {
            $this->deny('The original posted document cannot be verified.');
        }
        $items = $source->items()->orderBy('id')->lockForUpdate()->get();
        $movements = StockMovement::query()->where('reference_type', $class)->where('reference_id', $source->id)
            ->orderBy('id')->lockForUpdate()->get();
        if ($items->isEmpty() || ! $movements->contains('id', $selected->id)) {
            $this->deny('The source document or related stock movements are incomplete.');
        }

        if (StockMovement::query()->whereNotIn('id', $movements->pluck('id')->all())
            ->where(function ($query) use ($source, $type) {
                $query->where('reference_number', $source->document_number)
                    ->orWhere(function ($query) use ($source, $type) {
                        $query->where('reference_id', $source->id)
                            ->whereIn('reference_type', [$source->getMorphClass(), $type === 'opening' ? 'opening_stock' : 'stock_transfer']);
                    });
            })->exists()) {
            $this->deny('Unexpected extra references to this source document. No records were removed.');
        }
        $expected = [];
        foreach ($items as $item) {
            $warehouses = $type === 'opening'
                ? [[(int) $source->warehouse_id, 'in', StockMovement::TYPE_OPENING_STOCK]]
                : [[(int) $source->source_warehouse_id, 'out', StockMovement::TYPE_TRANSFER_OUT],
                    [(int) $source->destination_warehouse_id, 'in', StockMovement::TYPE_TRANSFER_IN]];
            foreach ($warehouses as [$warehouseId, $direction, $movementType]) {
                $key = $warehouseId.':'.(int) $item->product_id.':'.(int) ($item->product_variant_id ?? 0);
                if (isset($expected[$key])) $this->deny('Duplicate source document position.');
                $expected[$key] = [$item, $direction, $movementType];
            }
        }
        foreach ($movements as $movement) {
            $key = $this->position($movement);
            if (! isset($expected[$key]) || (int) $movement->company_id !== (int) $selected->company_id || $movement->reference_number !== $source->document_number) {
                $this->deny('A related stock movement does not match the source document.');
            }
            [$item, $direction, $movementType] = $expected[$key];
            if ($movement->direction !== $direction || $movement->movement_type !== $movementType
                || $item->unit_cost === null || $item->total_cost === null
                || ! $this->same($movement->quantity, $item->quantity)
                || ! $this->same($movement->unit_cost, $item->unit_cost)
                || ! $this->same($movement->total_cost, $item->total_cost)) {
                $this->deny('A related stock movement differs from the posted quantity or cost.');
            }
            unset($expected[$key]);
        }
        if ($expected !== []) $this->deny('A related incoming or outgoing stock movement is missing.');

        return [$source, $type, $items, $movements];
    }

    private function ensureNoLinkedLines(Collection $movements): void
    {
        $ids = $movements->pluck('id')->all();
        foreach (['goods_receipt_items', 'purchase_return_items', 'sales_delivery_items', 'sales_return_items'] as $table) {
            if (DB::table($table)->whereIn('stock_movement_id', $ids)->exists()) {
                $this->deny('A purchase, return or delivery references these movements. Use its correction workflow.');
            }
        }
    }

    /** Replay the full position from zero using the same decimal rules as InventoryService. */
    private function planBalance(StockMovement $selected): array
    {
        $identity = [
            'company_id' => $selected->company_id,
            'warehouse_id' => $selected->warehouse_id,
            'product_id' => $selected->product_id,
            'variant_key' => $selected->product_variant_id ?? 0,
        ];
        $balance = InventoryBalance::query()->where($identity)->lockForUpdate()->first();
        if (! $balance || (int) ($balance->product_variant_id ?? 0) !== (int) ($selected->product_variant_id ?? 0)
            || ! $this->same($balance->quantity_reserved, '0')) {
            $this->deny('The stock balance is missing, inconsistent or currently reserved. Release or review allocations first.');
        }
        if (SalesStockReservation::query()->where($identity)->exists()) {
            $this->deny('Sales reservation history exists for this stock position. Test deletion is blocked.');
        }
        unset($identity['variant_key']);
        $ledger = StockMovement::query()->where($identity)->where('product_variant_id', $selected->product_variant_id)
            ->orderBy('id')->limit(5001)->lockForUpdate()->get();
        if ($ledger->count() > 5000) $this->deny('This stock position has extensive history; use an audited correction instead.');
        if ($ledger->isEmpty() || (int) $ledger->last()->id !== (int) $selected->id) {
            $this->deny('A newer stock movement exists for an affected warehouse/product. Delete eligible newer test transactions first.');
        }
        $quantity = '0.0000';
        $average = '0.0000';
        $last = null;
        $before = [];
        foreach ($ledger as $movement) {
            if ($this->same($movement->quantity, '0') || bccomp((string) $movement->quantity, '0', 4) < 0
                || bccomp((string) $movement->unit_cost, '0', 4) < 0
                || ! $this->same($quantity, $movement->balance_before)
                || ! $this->same(bcmul((string) $movement->quantity, (string) $movement->unit_cost, 4), $movement->total_cost)
                || $movement->occurred_at === null) {
                $this->deny('The historical quantity/cost trail cannot be reconciled from zero. No records were changed.');
            }
            if ((int) $movement->id === (int) $selected->id) {
                $before = ['quantity_on_hand' => $quantity, 'average_cost' => $average, 'last_movement_at' => $last];
            }
            $amount = (string) $movement->quantity;
            if ($movement->direction === 'in') {
                $new = bcadd($quantity, $amount, 4);
                $average = $this->same($new, '0') ? '0.0000' : bcdiv(
                    bcadd(bcmul($quantity, $average, 8), bcmul($amount, (string) $movement->unit_cost, 8), 8), $new, 4
                );
                $quantity = $new;
            } elseif ($movement->direction === 'out') {
                $quantity = bcsub($quantity, $amount, 4);
            } else {
                $this->deny('Unknown stock movement direction.');
            }
            if (bccomp($quantity, '0', 4) < 0 || ! $this->same($quantity, $movement->balance_after)) {
                $this->deny('Negative or inconsistent historical stock balance. Manual reconciliation is required.');
            }
            $last = $movement->occurred_at;
        }
        if (! $this->same($quantity, $balance->quantity_on_hand) || ! $this->same($average, $balance->average_cost)
            || ! $last || ! $balance->last_movement_at || ! $last->equalTo($balance->last_movement_at) || $before === []) {
            $this->deny('Current balance or valuation differs from movement history. Manual reconciliation is required.');
        }
        return ['balance' => $balance, 'movement' => $selected, 'after' => $before];
    }

    private function position(StockMovement $movement): string
    {
        return (int) $movement->warehouse_id.':'.(int) $movement->product_id.':'.(int) ($movement->product_variant_id ?? 0);
    }

    private function same(mixed $left, mixed $right): bool
    {
        return $left !== null && $right !== null && bccomp((string) $left, (string) $right, 4) === 0;
    }

    private function removeArchive(string $type, int $id): void
    {
        DB::table('inventory_cleanup_archives')->where('target_type', $type)->where('target_id', $id)->delete();
    }

    private function audit(User $actor, int $companyId, string $type, int $id, ?string $number, string $reason, array $snapshot): void
    {
        DB::table('inventory_cleanup_events')->insert([
            'company_id' => $companyId, 'target_type' => $type, 'target_id' => $id,
            'operation' => 'delete_test', 'document_number' => $number, 'actor_id' => $actor->id, 'actor_name' => $actor->name,
            'reason' => $reason, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    private function deny(string $message): never
    {
        throw ValidationException::withMessages(['cleanup' => $message]);
    }
}
