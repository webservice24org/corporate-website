<?php

use App\Http\Controllers\ERP\Inventory\ProductionReceiptController;
use Illuminate\Support\Facades\Route;

Route::prefix('inventory/production-receipts')->name('inventory.production-receipts.')->middleware('can:erp.production-receipts.view')->group(function (): void {
    Route::get('/', [ProductionReceiptController::class, 'index'])->name('index');
    Route::get('/create', [ProductionReceiptController::class, 'create'])->middleware('can:erp.production-receipts.create')->name('create');
    Route::post('/', [ProductionReceiptController::class, 'store'])->middleware('can:erp.production-receipts.create')->name('store');
    Route::get('/{receipt}', [ProductionReceiptController::class, 'show'])->whereNumber('receipt')->name('show');
    Route::post('/{receipt}/post', [ProductionReceiptController::class, 'post'])->whereNumber('receipt')->middleware('can:erp.production-receipts.post')->name('post');
    Route::post('/{receipt}/cancel', [ProductionReceiptController::class, 'cancel'])->whereNumber('receipt')->middleware('can:erp.production-receipts.create')->name('cancel');
});
