<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\{Company, InventoryBalance, InventoryLowStockAlert, InventoryReorderSetting, OpeningStock, SalesStockReservation, StockMovement, StockTransfer, User};
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class InventoryCleanup
{
    public const PERMISSIONS = [
        'balance' => 'erp.inventory-stock.delete',
        'movement' => 'erp.stock-movements.delete',
        'opening' => 'erp.opening-stocks.delete',
        'transfer' => 'erp.stock-transfers.delete',
        'reorder' => 'erp.low-stock-reports.delete',
    ];

    private const MODELS = [
        'balance' => InventoryBalance::class,
        'movement' => StockMovement::class,
        'opening' => OpeningStock::class,
        'transfer' => StockTransfer::class,
        'reorder' => InventoryReorderSetting::class,
    ];

    public static function authorize(?User $actor, string $type): void
    {
        abort_unless(isset(self::PERMISSIONS[$type]), 404);
        // Gate::before grants Super Admin all abilities; never use permission alone.
        abort_unless($actor && $actor->hasRole('super-admin') && $actor->can(self::PERMISSIONS[$type]), 403);
    }

    /** Only these listing queries use the archive marker. Never scope the ledger itself. */
    public static function listing(Builder $query, string $type, string $view): void
    {
        $table = $query->getModel()->getTable();
        $archived = DB::table('inventory_cleanup_archives')->select('target_id')->where('target_type', $type);
        $query->select($table.'.*')->addSelect(['cleanup_archived' => (clone $archived)->whereColumn('target_id', $table.'.id')->limit(1)]);
        if ($view === 'current') {
            $query->whereNotIn($table.'.id', $archived);
        } elseif ($view === 'archived') {
            $query->whereIn($table.'.id', $archived);
        }
    }

    public static function archived(Model $record, string $type): bool
    {
        return DB::table('inventory_cleanup_archives')->where('target_type', $type)->where('target_id', $record->getKey())->exists();
    }

    public function perform(User $actor, string $type, int $id, string $operation, string $reason): void
    {
        self::authorize($actor, $type);
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 1000) {
            $this->deny('Enter a cleanup reason between 3 and 1000 characters.');
        }
        $model = self::MODELS[$type];
        $companyId = (int) $model::query()->findOrFail($id)->company_id;

        DB::transaction(function () use ($model, $companyId, $id, $type, $operation, $reason, $actor): void {
            // Same company-first locking order as inventory posting and sales allocation.
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            if ($operation === 'delete' && $type === 'balance') {
                $accounting = DB::table('accounting_company_settings')->where('company_id', $companyId)->lockForUpdate()->first();
                if ($accounting && $accounting->cutover_locked_at !== null) {
                    $this->deny('Accounting cutover is locked. Balance cleanup is blocked.');
                }
            }
            $record = $model::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($id);
            $snapshot = $record->getAttributes();
            if ($operation === 'archive' || $operation === 'restore') {
                if (! in_array($type, ['movement', 'opening', 'transfer'], true)
                    || ($type !== 'movement' && (! $record->isPosted() || ! $record->posted_at))) {
                    $this->deny('Only posted movements/documents may be archived or restored.');
                }
                $marker = DB::table('inventory_cleanup_archives')->where('target_type', $type)->where('target_id', $id);
                if ($operation === 'archive') {
                    if ($marker->exists()) $this->deny('Already archived. Reload the list.');
                    DB::table('inventory_cleanup_archives')->insert(['target_type' => $type, 'target_id' => $id, 'created_at' => now()]);
                } else {
                    if (! $marker->exists()) $this->deny('Not archived. Reload the list.');
                    $marker->delete();
                }
            } elseif ($operation === 'delete') {
                if ($type === 'balance') {
                    $this->ensureUnusedBalance($record);
                } elseif (in_array($type, ['opening', 'transfer'], true)) {
                    if (! $record->isDraft() || $record->posted_at || $record->posted_by) {
                        $this->deny('Posted documents cannot be deleted. Archive them or correct through an audited posting.');
                    }
                    $kind = $type === 'opening' ? 'opening_stock' : 'stock_transfer';
                    if (StockMovement::query()->where('company_id', $companyId)->where('reference_id', $id)
                        ->whereIn('reference_type', [$model, $kind, $record->getMorphClass()])->exists()
                        || $this->hasAccountingEvidence($companyId, $kind, $id)
                        || DB::table('accounting_purchase_events')->where('company_id', $companyId)->where('source_kind', $kind)->where('source_id', $id)->exists()) {
                        $this->deny('Inventory or accounting evidence exists for this document. Deletion is blocked.');
                    }
                    $snapshot['items'] = $record->items()->lockForUpdate()->get()->toArray();
                } elseif ($type !== 'reorder') {
                    $this->deny('Stock movements are permanent ledger entries. Use Archive instead.');
                }
                $record->delete();
            } else {
                $this->deny('Invalid cleanup action.');
            }

            DB::table('inventory_cleanup_events')->insert([
                'company_id' => $companyId, 'target_type' => $type, 'target_id' => $id,
                'operation' => $operation, 'document_number' => $record->getAttribute('document_number'), 'actor_id' => $actor->id, 'actor_name' => $actor->name,
                'reason' => $reason, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }, 5);
    }

    private function ensureUnusedBalance(InventoryBalance $balance): void
    {
        foreach (['quantity_on_hand', 'quantity_reserved', 'average_cost'] as $field) {
            if (bccomp((string) $balance->$field, '0', 4) !== 0) {
                $this->deny('Only unused zero-quantity, zero-reservation, zero-cost balances can be deleted.');
            }
        }
        if ($balance->last_movement_at !== null) $this->deny('This balance has stock movement history.');
        if ($this->hasAccountingEvidence((int) $balance->company_id, 'inventory_balance', (int) $balance->id)) {
            $this->deny('This balance is referenced by accounting opening or cutover evidence.');
        }
        $identity = ['company_id' => $balance->company_id, 'warehouse_id' => $balance->warehouse_id, 'product_id' => $balance->product_id];
        if (StockMovement::query()->where($identity)->where('product_variant_id', $balance->product_variant_id)->exists()
            || SalesStockReservation::query()->where($identity)->where('variant_key', $balance->variant_key)->exists()
            || InventoryReorderSetting::query()->where($identity)->where('variant_key', $balance->variant_key)->exists()
            || InventoryLowStockAlert::query()->where($identity)->where('variant_key', $balance->variant_key)->exists()) {
            $this->deny('Movement, reservation, reorder or alert history exists. Keep this balance.');
        }
    }

    private function hasAccountingEvidence(int $companyId, string $kind, int $id): bool
    {
        foreach (['accounting_source_effects', 'accounting_cutover_sources'] as $table) {
            if (DB::table($table)->where('company_id', $companyId)->where('source_kind', $kind)->where('source_id', $id)->exists()) {
                return true;
            }
        }
        return DB::table('journal_entry_lines')->where('company_id', $companyId)
            ->where('source_line_type', $kind)->where('source_line_id', $id)->exists();
    }

    private function deny(string $message): never
    {
        throw ValidationException::withMessages(['cleanup' => $message]);
    }
}
