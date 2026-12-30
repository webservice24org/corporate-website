<?php
use App\Http\Controllers\ERP\Inventory\ManufacturingBomController as Bom;
use Illuminate\Support\Facades\Route;
Route::prefix('inventory/manufacturing-boms')->name('inventory.manufacturing-boms.')->middleware('can:erp.manufacturing-boms.view')->group(function(){
    Route::get('/',[Bom::class,'index'])->name('index');
    Route::post('/',[Bom::class,'publish'])->middleware('can:erp.manufacturing-boms.manage')->name('publish');
    Route::get('/report',[Bom::class,'report'])->middleware('can:erp.manufacturing-boms.report')->name('report');
    Route::get('/receipts/{receipt}/review',[Bom::class,'review'])->whereNumber('receipt')->middleware(['can:erp.manufacturing-boms.review','can:erp.production-receipts.view'])->name('review');
    Route::post('/receipts/{receipt}/review',[Bom::class,'saveReview'])->whereNumber('receipt')->middleware(['can:erp.manufacturing-boms.review','can:erp.production-receipts.view'])->name('save-review');
    Route::get('/issues/{issue}',[Bom::class,'issue'])->whereNumber('issue')->name('issue');
    Route::get('/{bom}',[Bom::class,'show'])->whereNumber('bom')->name('show');
    Route::post('/{bom}/archive',[Bom::class,'archive'])->whereNumber('bom')->middleware('can:erp.manufacturing-boms.manage')->name('archive');
});
