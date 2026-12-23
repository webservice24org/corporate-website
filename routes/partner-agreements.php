<?php

use App\Http\Controllers\Frontend\PartnerAgreementController as Agreement;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::prefix('erp/partner-agreements')->name('erp.partner-agreements.')->group(function () {
        Route::get('/', [Agreement::class,'index'])->name('index');
        Route::get('/create', [Agreement::class,'create'])->name('create');
        Route::post('/', [Agreement::class,'store'])->middleware('throttle:20,1')->name('store');
        Route::get('/template', [Agreement::class,'template'])->name('template');
        Route::get('/template/print', [Agreement::class,'templatePrint'])->name('template.print');
        Route::post('/template', [Agreement::class,'saveTemplate'])->middleware('throttle:20,1')->name('template.save');
        Route::get('/{id}', [Agreement::class,'show'])->whereNumber('id')->name('show');
        Route::get('/{id}/edit', [Agreement::class,'edit'])->whereNumber('id')->name('edit');
        Route::post('/{id}/edit', [Agreement::class,'update'])->whereNumber('id')->middleware('throttle:20,1')->name('update');
        Route::post('/{id}/lifecycle', [Agreement::class,'lifecycle'])->whereNumber('id')->middleware('throttle:30,1')->name('lifecycle');
        Route::get('/{id}/download', [Agreement::class,'adminDownload'])->whereNumber('id')->middleware('throttle:6,1,agreement-pdf')->name('download');
        Route::get('/{id}/print', [Agreement::class,'adminPrint'])->whereNumber('id')->name('print');
    });
    Route::get('/account/agreements', [Agreement::class,'mine'])->name('buyer.partner-agreements.index');
    Route::get('/account/agreements/{id}/download', [Agreement::class,'buyerDownload'])->whereNumber('id')->middleware('throttle:6,1,agreement-pdf')->name('buyer.partner-agreements.download');
    Route::get('/account/agreements/{id}', [Agreement::class,'buyerPrint'])->whereNumber('id')->name('buyer.partner-agreements.print');
});
