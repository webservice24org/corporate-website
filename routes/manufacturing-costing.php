<?php
use App\Http\Controllers\ERP\Accounting\ManufacturingCostController;
use Illuminate\Support\Facades\Route;

Route::prefix('accounting/manufacturing-costs')->name('accounting.manufacturing-costs.')->middleware(['auth','can:erp.manufacturing-costs.manage','can:erp.profit-loss.view'])->group(function (): void {
    Route::get('/',[ManufacturingCostController::class,'index'])->name('index');
    Route::post('/classify',[ManufacturingCostController::class,'classify'])->middleware('can:erp.accounts.view')->name('classify');
    Route::post('/provision',[ManufacturingCostController::class,'provision'])->middleware(['can:erp.accounts.create','can:erp.expense-categories.manage'])->name('provision');
    Route::post('/employee',[ManufacturingCostController::class,'employee'])->name('employee');
    Route::post('/daily',[ManufacturingCostController::class,'daily'])->middleware('can:erp.expenses.create')->name('daily');
    Route::post('/allocate',[ManufacturingCostController::class,'allocate'])->middleware('can:erp.journal-entries.create')->name('allocate');
});
