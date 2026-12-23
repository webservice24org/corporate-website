<?php

namespace App\Http\Controllers\ERP\Inventory;

use App\Http\Controllers\Controller;
use App\Services\Inventory\InventoryCleanup;
use App\Services\Inventory\InventoryTestDataCleanup;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class InventoryCleanupController extends Controller
{
    public function perform(Request $request, string $type, int $id, InventoryCleanup $cleanup): RedirectResponse
    {
        InventoryCleanup::authorize($request->user(), $type);
        $data = $request->validate(['operation' => 'required|in:delete,archive,restore,delete_test', 'reason' => 'required|string|min:3|max:1000', 'confirmation' => 'required_if:operation,delete_test|nullable|string|max:64']);
        if ($data['operation'] === 'delete_test') {
            abort_unless($type === 'movement', 422, 'Start test deletion from Stock Movements.');
            app(InventoryTestDataCleanup::class)->delete($request->user(), $id, $data['reason'], $data['confirmation']);
            return back()->with('success', 'Eligible test posting deleted. Stock quantities and costs restored; accounting unchanged.');
        }
        $cleanup->perform($request->user(), $type, $id, $data['operation'], $data['reason']);
        if ($data['operation'] === 'delete' && in_array($type, ['opening', 'transfer'], true)) {
            return redirect()->route($type === 'opening' ? 'erp.inventory.opening-stocks.index' : 'erp.inventory.stock-transfers.index')->with('success', 'Draft deleted and audited.');
        }
        return back()->with('success', match ($data['operation']) {
            'archive' => 'Archived for list cleanup; stock and accounting unchanged.',
            'restore' => 'Archive restored; stock and accounting unchanged.',
            default => 'Unused record deleted and audited.',
        });
    }

    public function history(Request $request): Response
    {
        abort_unless($request->user()?->hasRole('super-admin'), 403);
        return Inertia::render('ERP/Inventory/CleanupHistory', [
            'events' => DB::table('inventory_cleanup_events')->orderByDesc('id')->paginate(25)->withQueryString(),
        ]);
    }
}
