<?php

declare(strict_types=1);

namespace App\Services\ERP\Manufacturing;

use App\Models\Company;
use App\Models\ProductionReceipt;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\ERP\Accounting\AccountingDecimal;
use App\Services\ERP\Accounting\Source\AccountingPreparedSourceEvent;
use App\Services\ERP\Accounting\Source\AccountingSourceAdapter;
use App\Services\ERP\Accounting\Source\AccountingSourceEffectPlan;
use App\Services\ERP\Accounting\Source\AccountingSourceOrchestrator;
use App\Services\ERP\Purchase\PurchaseCompanyAccess;
use Illuminate\Validation\ValidationException;

final class ProductionReceiptAccountingAdapter implements AccountingSourceAdapter
{
    public function __construct(private readonly PurchaseCompanyAccess $access, private readonly AccountingDecimal $decimal) {}

    public function authorize(User $actor, Company $company, int $sourceId, string $eventKind, string $eventToken): void
    {
        $this->access->authorize($actor, (int) $company->id, 'erp.production-receipts.post');
        if ($eventKind !== 'posted' || $eventToken !== 'original') $this->fail();
    }

    public function prepare(User $actor, Company $company, int $sourceId, string $eventKind, string $eventToken): AccountingPreparedSourceEvent
    {
        if ($eventKind !== 'posted' || $eventToken !== 'original') $this->fail();
        return $this->event($company, $sourceId);
    }

    public function verify(Company $company, int $sourceId): void
    {
        app(AccountingSourceOrchestrator::class)->verifyProductionReceipt($this->event($company, $sourceId));
    }

    private function event(Company $company, int $id): AccountingPreparedSourceEvent
    {
        $receipt = ProductionReceipt::query()->where('company_id', $company->id)->findOrFail($id);
        if ($receipt->status !== 'posted' || !$receipt->posted_at || !$receipt->posted_by || !$receipt->stock_movement_id) $this->fail();
        $date = $receipt->document_date->format('Y-m-d');
        $movements = StockMovement::query()->where('company_id', $company->id)
            ->where('reference_type', ProductionReceipt::class)->where('reference_id', $id)->get();
        if ($movements->count() !== 1) $this->fail();
        $movement = $movements->first();
        if ((int) $movement->id !== (int) $receipt->stock_movement_id || $movement->movement_type !== StockMovement::TYPE_PRODUCTION_RECEIPT ||
            $movement->direction !== StockMovement::DIRECTION_IN || (int) $movement->warehouse_id !== (int) $receipt->warehouse_id ||
            (int) $movement->product_id !== (int) $receipt->product_id || (int) $movement->product_variant_id !== (int) $receipt->product_variant_id ||
            $movement->reference_number !== $receipt->number || (int) $movement->created_by !== (int) $receipt->posted_by ||
            (string) $movement->quantity !== (string) $receipt->quantity || (string) $movement->unit_cost !== (string) $receipt->unit_cost ||
            (string) $movement->total_cost !== (string) $receipt->total_cost ||
            bcadd((string) $movement->balance_before, (string) $movement->quantity, 4) !== (string) $movement->balance_after ||
            !$movement->occurred_at || $movement->occurred_at->getTimestamp() !== $receipt->posted_at->getTimestamp() ||
            !in_array($receipt->cost_source, ['product', 'variant', 'bom_actual'], true)) $this->fail();
        $total = $this->decimal->source(bcmul($receipt->quantity, $receipt->unit_cost, 4));
        $amount = $this->decimal->roundedCost($total);
        if ($total !== $receipt->total_cost || $amount !== $receipt->gl_amount || bccomp($amount, '0', 2) <= 0) $this->fail();
        $issue = $receipt->cost_source === 'bom_actual' ? app(MaterialIssueAccountingAdapter::class)->forReceipt($company,$receipt) : null;
        if (!$issue && \App\Models\ManufacturingMaterialIssue::query()->where('company_id',$company->id)->where('receipt_id',$id)->exists()) $this->fail();
        $facts = [
            'source_number' => $receipt->number, 'currency_code' => $receipt->currency_code,
            'evidence_hash' => app(\App\Services\ERP\Accounting\AccountingCanonicalPayload::class)->hash([
                'batch_number' => $receipt->batch_number, 'cost_source' => $receipt->cost_source,
                'notes' => $receipt->notes, 'posted_by' => (int) $receipt->posted_by,
                'posted_at' => $receipt->posted_at->getTimestamp(), 'created_by' => (int) $receipt->created_by,
                ...($issue ? ['material_issue_id'=>(int)$issue->id,'issue_review_hash'=>$issue->review_hash] : []),
            ]),
            'recognition_date' => $date, 'source_quantity' => $receipt->quantity,
            'source_cost' => $receipt->total_cost, 'amount' => $amount, 'movement_ids' => [(int) $movement->id],
            'line_facts' => [['source_line_id' => $id, 'product_id' => (int) $receipt->product_id,
                'product_variant_id' => $receipt->product_variant_id === null ? null : (int) $receipt->product_variant_id,
                'unit_id' => (int) $receipt->unit_id, 'warehouse_id' => (int) $receipt->warehouse_id,
                'quantity' => $receipt->quantity, 'cost' => $receipt->unit_cost, 'total' => $amount]],
        ];
        $lines = [
            ['role' => 'inventory', 'debit' => $amount, 'credit' => '0.00', 'source_line_type' => 'production_receipt', 'source_line_id' => $id],
            ['role' => 'production_wip', 'debit' => '0.00', 'credit' => $amount, 'source_line_type' => 'production_receipt', 'source_line_id' => $id],
        ];
        return new AccountingPreparedSourceEvent((int) $company->id, 'production_receipt', $id, 'posted', 'original',
            $receipt->currency_code, $date, $date, $date, $facts, [new AccountingSourceEffectPlan('valuation', $lines, ['gl_amount' => $amount])]);
    }

    private function fail(): never
    {
        throw ValidationException::withMessages(['source_integrity' => 'Production receipt or immutable stock evidence does not agree.']);
    }
}
