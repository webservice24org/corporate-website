<?php

use App\Http\Controllers\ERP\Inventory\ProductionPlanningController as Planning;
use Illuminate\Support\Facades\Route;

Route::prefix('inventory/production-plans')->name('inventory.production-plans.')->middleware('can:erp.production-planning.view')->group(function(): void {
    Route::get('/',[Planning::class,'plans'])->name('index');
    Route::get('/create',[Planning::class,'createPlan'])->middleware('can:erp.production-planning.manage')->name('create');
    Route::post('/',[Planning::class,'storePlan'])->middleware('can:erp.production-planning.manage')->name('store');
    Route::get('/{plan}',[Planning::class,'showPlan'])->whereNumber('plan')->name('show');
    Route::get('/{plan}/edit',[Planning::class,'editPlan'])->whereNumber('plan')->middleware('can:erp.production-planning.manage')->name('edit');
    Route::put('/{plan}',[Planning::class,'updatePlan'])->whereNumber('plan')->middleware('can:erp.production-planning.manage')->name('update');
    Route::post('/{plan}/status/{action}',[Planning::class,'changePlan'])->whereNumber('plan')->whereIn('action',['release','complete','close_short','cancel'])->middleware('can:erp.production-planning.release')->name('status');
});
Route::prefix('inventory/manufacturing-orders')->name('inventory.manufacturing-orders.')->middleware('can:erp.production-planning.view')->group(function(): void {
    Route::get('/',[Planning::class,'orders'])->name('index');
    Route::get('/create',[Planning::class,'createOrder'])->middleware('can:erp.production-planning.manage')->name('create');
    Route::post('/',[Planning::class,'storeOrder'])->middleware('can:erp.production-planning.manage')->name('store');
    Route::get('/{order}',[Planning::class,'showOrder'])->whereNumber('order')->name('show');
    Route::get('/{order}/edit',[Planning::class,'editOrder'])->whereNumber('order')->middleware('can:erp.production-planning.manage')->name('edit');
    Route::put('/{order}',[Planning::class,'updateOrder'])->whereNumber('order')->middleware('can:erp.production-planning.manage')->name('update');
    Route::post('/{order}/status/{action}',[Planning::class,'changeOrder'])->whereNumber('order')->whereIn('action',['release','start','complete','close_short','cancel'])->name('status');
    Route::post('/{order}/receipts',[Planning::class,'receipt'])->whereNumber('order')->middleware(['can:erp.production-planning.receive','can:erp.production-receipts.create','can:erp.production-receipts.view'])->name('receipt');
});
