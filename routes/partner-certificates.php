<?php

use App\Http\Controllers\Frontend\PartnerCertificateController as Certificate;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::prefix('erp/partner-certificates')->name('erp.partner-certificates.')->group(function () {
        Route::get('/', [Certificate::class, 'index'])->name('index');
        Route::get('/template', [Certificate::class, 'template'])->name('template');
        Route::post('/template', [Certificate::class, 'saveTemplate'])->middleware('throttle:20,1')->name('template.save');
        Route::get('/create', [Certificate::class, 'create'])->name('create');
        Route::post('/', [Certificate::class, 'store'])->middleware('throttle:20,1')->name('store');
        Route::get('/{id}', [Certificate::class, 'show'])->whereNumber('id')->name('show');
        Route::get('/{id}/edit', [Certificate::class, 'edit'])->whereNumber('id')->name('edit');
        Route::post('/{id}/edit', [Certificate::class, 'update'])->whereNumber('id')->middleware('throttle:20,1')->name('update');
        Route::post('/{id}/confirm', [Certificate::class, 'confirm'])->whereNumber('id')->middleware('throttle:20,1')->name('confirm');
        Route::post('/{id}/revoke', [Certificate::class, 'revoke'])->whereNumber('id')->middleware('throttle:20,1')->name('revoke');
        Route::post('/{id}/lifecycle', [Certificate::class, 'lifecycle'])->whereNumber('id')->middleware('throttle:30,1')->name('lifecycle');
        Route::get('/{id}/print', [Certificate::class, 'adminPrint'])->whereNumber('id')->name('print');
    });
    Route::get('/account/certificates', [Certificate::class, 'mine'])->name('buyer.partner-certificates.index');
    Route::get('/account/certificates/{id}', [Certificate::class, 'buyerPrint'])->whereNumber('id')->name('buyer.partner-certificates.print');
});
