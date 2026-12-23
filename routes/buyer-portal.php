<?php
use App\Http\Controllers\Frontend\BuyerPortalController as Portal;
use Illuminate\Support\Facades\Route;
Route::middleware('auth')->group(function(){
 Route::get('/account/dashboard',[Portal::class,'index'])->name('buyer.dashboard');
 Route::post('/account/dashboard/profile',[Portal::class,'profile'])->middleware('throttle:10,1');
 Route::post('/account/dashboard/partner/{type}/{id}',[Portal::class,'requestChange'])->whereIn('type',['depot','dealer'])->whereNumber('id')->middleware('throttle:10,1');
 Route::post('/account/dashboard/partner/{type}/{id}/documents',[Portal::class,'requestDocument'])->whereIn('type',['depot','dealer'])->whereNumber('id')->middleware('throttle:10,1');
 Route::get('/account/dashboard/partner/{type}/{id}/documents/{document}',[Portal::class,'buyerDocument'])->whereIn('type',['depot','dealer'])->whereNumber('id')->whereNumber('document');
 Route::get('/account/invoices/{id}',[Portal::class,'invoice'])->whereNumber('id');
 Route::get('/erp/buyer-approvals',[Portal::class,'approvals']);
 Route::post('/erp/buyer-approvals/{id}',[Portal::class,'review'])->whereNumber('id');
 Route::get('/erp/buyer-approvals/{id}/document',[Portal::class,'document'])->whereNumber('id');
});

require __DIR__.'/partner-certificates.php';
require __DIR__.'/partner-agreements.php';
