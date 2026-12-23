<?php

use App\Http\Controllers\Frontend\WebsiteOrderController;
use Illuminate\Support\Facades\Route;

Route::get('/basket', [\App\Http\Controllers\Frontend\BasketController::class, 'index'])->name('website.basket.index');
Route::post('/basket/{section}/{product}', [\App\Http\Controllers\Frontend\BasketController::class, 'store'])->where(['section' => '[1-9][0-9]{0,17}', 'product' => '[1-9][0-9]{0,17}'])->middleware('throttle:60,1')->name('website.basket.store');
Route::delete('/basket/{key}', [\App\Http\Controllers\Frontend\BasketController::class, 'destroy'])->where('key', '[0-9]+-[0-9]+')->name('website.basket.destroy');

Route::middleware('auth')->name('website.orders.')->group(function (): void {
    Route::get('/account/orders', [WebsiteOrderController::class, 'index'])->name('index');
    Route::get('/account/orders/{reference}', [WebsiteOrderController::class, 'show'])->name('show');

    Route::prefix('order/{section}/{product}')
        ->where(['section' => '[1-9][0-9]{0,17}', 'product' => '[1-9][0-9]{0,17}'])
        ->group(function (): void {
            Route::get('/', [WebsiteOrderController::class, 'create'])->name('create');
            Route::post('/', [WebsiteOrderController::class, 'store'])->middleware('throttle:15,1')->name('store');
        });
});
