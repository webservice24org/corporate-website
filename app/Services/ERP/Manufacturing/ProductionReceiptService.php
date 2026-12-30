<?php

declare(strict_types=1);

namespace App\Services\ERP\Manufacturing;

use App\Models\Accounting\AccountingSetting;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductionReceipt;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ERP\Accounting\AccountingBusinessDate;
use App\Services\ERP\Accounting\AccountingMappingService;
use App\Services\ERP\Accounting\Source\AccountingSourceCompanyScope;
use App\Services\ERP\Accounting\Source\AccountingSourceOrchestrator;
use App\Services\ERP\Accounting\Source\Purchase\AccountingInventoryContext;
use App\Services\ERP\Purchase\PurchaseCompanyAccess;
use App\Services\Inventory\InventoryService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ProductionReceiptService
{
    public function __construct(
        private readonly PurchaseCompanyAccess $access,
        private readonly AccountingSourceCompanyScope $scope,
        private readonly AccountingBusinessDate $dates,
        private readonly ProductionCost $costs,
        private readonly InventoryService $inventory,
        private readonly AccountingMappingService $mappings,
        private readonly AccountingSourceOrchestrator $accounting,
    ) {}

    public function create(User $actor, array $data, ?int $planningOrderId=null): ProductionReceipt
    {
        $companyId = (int) $data['company_id'];
        $this->access->authorize($actor, $companyId, 'erp.production-receipts.create');
        return DB::transaction(function () use ($actor, $data, $companyId,$planningOrderId): ProductionReceipt {
            $company = $this->scope->lock($actor, $companyId);
            [$warehouse, $product, $variant] = $this->catalog($companyId, (int) $data['warehouse_id'], (int) $data['product_id'], isset($data['product_variant_id']) ? (int) $data['product_variant_id'] : null);
            $batch = trim($data['batch_number']);
            if ($batch === '' || ProductionReceipt::query()->where('company_id', $companyId)->where('batch_number', $batch)->exists()) {
                $this->fail('batch_number', 'Enter a unique batch/receipt reference for this company.');
            }
            $this->validateUnit($companyId, $product, $data['quantity']);
            $quote = app(ManufacturingBomService::class)->draftQuote($company,(int)$product->id,$variant?->id,$data['quantity'],$planningOrderId) ?? $this->costs->quote($data['quantity'], $product->cost_price, $variant?->cost_price);
            $receipt = new ProductionReceipt();
            $receipt->forceFill([
                'company_id' => $companyId, 'number' => 'PR-'.Str::ulid(), 'batch_number' => $batch,
                'warehouse_id' => $warehouse->id, 'product_id' => $product->id,
                'product_variant_id' => $variant?->id, 'unit_id' => $product->unit_id,
                'document_date' => $this->dates->today($company), 'currency_code' => $company->currency_code,
                ...$quote, 'notes' => $data['notes'] ?? null, 'status' => 'draft', 'created_by' => $actor->id,
            ])->save();
            return $receipt;
        });
    }

    public function cancel(User $actor, ProductionReceipt $document): void
    {
        $companyId = (int) $document->company_id;
        $this->access->authorize($actor, $companyId, 'erp.production-receipts.create');
        DB::transaction(function () use ($actor, $document, $companyId): void {
            $this->scope->lock($actor, $companyId);
            $receipt = ProductionReceipt::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($document->id);
            if ($receipt->status !== 'draft') $this->fail('receipt', 'Only a draft may be cancelled.');
            $receipt->forceFill(['status' => 'cancelled'])->save();
        });
    }

    public function post(User $actor, ProductionReceipt $document): ProductionReceipt
    {
        $companyId = (int) $document->company_id;
        $this->access->authorize($actor, $companyId, 'erp.production-receipts.post');
        return DB::transaction(function () use ($actor, $document, $companyId): ProductionReceipt {
            $company = $this->scope->lock($actor, $companyId);
            $setting = AccountingSetting::query()->where('company_id', $companyId)->lockForUpdate()->first();
            $receipt = ProductionReceipt::query()->where('company_id', $companyId)->lockForUpdate()->findOrFail($document->id);
            if ($receipt->status === 'posted') {
                app(ProductionReceiptAccountingAdapter::class)->verify($company, (int) $receipt->id);
                return $receipt;
            }
            if ($receipt->status !== 'draft') $this->fail('receipt', 'Cancelled or invalid production receipt.');
            if ($setting === null || $setting->state !== 'enabled' || $setting->cutover_locked_at !== null) {
                $this->fail('accounting', 'Activate company accounting and finish cutover before posting production receipts.');
            }
            $instant = CarbonImmutable::now('UTC');
            $date = $this->dates->fromInstant($company, $instant);
            if ($receipt->currency_code !== $company->currency_code || $setting->functional_currency !== $company->currency_code) {
                $this->fail('accounting', 'Company or functional currency changed. Cancel this draft and review the setup.');
            }
            [$warehouse, $product, $variant] = $this->catalog($companyId, (int) $receipt->warehouse_id, (int) $receipt->product_id, $receipt->product_variant_id === null ? null : (int) $receipt->product_variant_id);
            $this->validateUnit($companyId, $product, $receipt->quantity);
            $bom=app(ManufacturingBomService::class);
            $isBom=$receipt->cost_source==='bom_estimate';
            if(!$isBom){
                $order=\Illuminate\Support\Facades\DB::table('manufacturing_order_receipts')->where('company_id',$companyId)->where('receipt_id',$receipt->id)->lockForUpdate()->first();
                if($bom->draftQuote($company,(int)$product->id,$variant?->id,$receipt->quantity,$order?(int)$order->order_id:null)!==null)$this->fail('production_cost','Legacy draft cannot post under a frozen BOM. Cancel and recreate.');
                $quote=$this->costs->quote($receipt->quantity,$product->cost_price,$variant?->cost_price);
                foreach($quote as $key=>$value)if((string)$receipt->getAttribute($key)!==$value)$this->fail('production_cost','Making cost changed after draft creation. Cancel this draft and create another.');
            }
            if ((int) $receipt->unit_id !== (int) $product->unit_id) $this->fail('receipt', 'Product unit changed. Create a new receipt.');
            $mapping = $this->mappings->resolveForSource($company, $date, ['inventory', 'production_wip']);
            $wip = $mapping['accounts']['production_wip'];
            if ($wip === $mapping['accounts']['inventory']) $this->fail('accounting', 'Production WIP must be distinct from inventory.');
            if($isBom){$quote=$bom->consume($actor,$company,$receipt,$date,$instant,(int)$wip);$receipt->forceFill($quote)->save();}
            // The company parent lock serializes source posting and existing journal services.
            // Only actual posted WIP debits fund manufacturing. Drafts are never funds.
            $balance=$bom->wipBalance($companyId,(int)$wip,$date);
            if (bccomp((string) $balance, $quote['gl_amount'], 2) < 0) {
                $this->fail('accounting', 'Insufficient posted production WIP balance. Accumulate and reconcile manufacturing costs in the dedicated WIP account first.');
            }
            $movement = AccountingInventoryContext::run($companyId, 'production_receipt', (int) $receipt->id, (int) $actor->id,
                fn () => $this->inventory->stockIn($warehouse, $product, $quote['quantity'], StockMovement::TYPE_PRODUCTION_RECEIPT, $quote['unit_cost'], $variant, ProductionReceipt::class, (int) $receipt->id, $receipt->number, $instant, (int) $actor->id, $receipt->notes));
            $receipt->forceFill(['document_date' => $date, 'stock_movement_id' => $movement->id,
                'status' => 'posted', 'posted_by' => $actor->id, 'posted_at' => $instant])->save();
            $effect = $this->accounting->execute($actor, $companyId, 'production_receipt', (int) $receipt->id, 'posted', 'original');
            if ($effect['mode'] !== 'recorded' || count($effect['effect_ids']) !== 1) $this->fail('accounting', 'Production receipt needs one new accounting valuation. No partial stock receipt is allowed.');
            app(ProductionReceiptAccountingAdapter::class)->verify($company, (int) $receipt->id);
            return $receipt;
        });
    }

    private function catalog(int $companyId, int $warehouseId, int $productId, ?int $variantId): array
    {
        $warehouse = Warehouse::query()->where('company_id', $companyId)->where('is_active', true)->lockForUpdate()->findOrFail($warehouseId);
        $product = Product::query()->where('company_id', $companyId)->where('is_active', true)->lockForUpdate()->findOrFail($productId);
        if (!$product->isStockItem() || !$product->unit_id || (bool) $product->has_variants !== ($variantId !== null)) {
            $this->fail('product_id', 'Select a stocked physical product with its base unit and required variant.');
        }
        $variant = $variantId === null ? null : ProductVariant::query()->where('product_id', $productId)->where('is_active', true)->lockForUpdate()->findOrFail($variantId);
        return [$warehouse, $product, $variant];
    }

    private function validateUnit(int $companyId, Product $product, mixed $quantity): void
    {
        $unit = \App\Models\Unit::query()->where('company_id', $companyId)->where('is_active', true)->lockForUpdate()->findOrFail($product->unit_id);
        $places = (int) $unit->decimal_places;
        if ($places < 0 || $places > 4 || !is_string($quantity) || !preg_match('/\A[0-9]{1,14}(?:\.[0-9]{1,4})?\z/', $quantity) || bccomp(bcadd($quantity, '0', $places), $quantity, 4) !== 0) {
            $this->fail('quantity', 'Enter a positive exact quantity respecting the product base unit decimal places.');
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
