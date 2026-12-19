<?php

use App\Http\Controllers\ERP\Approval\LeaveCancellationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'can:erp.leave-cancellations.view', 'can:erp.leave-requests.view'])->prefix('erp/leave-cancellations')->name('erp.leave-cancellations.')->group(function (): void {
    Route::get('/', [LeaveCancellationController::class, 'index'])->name('index');
    Route::get('/create', [LeaveCancellationController::class, 'create'])->middleware(['can:erp.leave-cancellations.create', 'can:erp.leave-requests.cancel'])->name('create');
    // Action/create permissions are rechecked after replay lookup by the domain service.
    Route::post('/', [LeaveCancellationController::class, 'store'])->name('store');
    Route::get('/{cancellation}', [LeaveCancellationController::class, 'show'])->whereNumber('cancellation')->name('show');
    Route::post('/{cancellation}', [LeaveCancellationController::class, 'act'])->whereNumber('cancellation')->name('act');
});
