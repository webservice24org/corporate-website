<?php
use App\Http\Controllers\Admin\CmsContentController;
use App\Http\Controllers\Frontend\CmsContentController as PublicContent;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/{kind}')->where(['kind'=>'blogs|events'])->middleware('auth')->name('cms.content.')->group(function () {
    Route::get('/',[CmsContentController::class,'index'])->name('index');
    Route::get('/create',[CmsContentController::class,'create'])->name('create');
    Route::post('/',[CmsContentController::class,'store'])->name('store');
    Route::post('/editor-image',[CmsContentController::class,'upload'])->middleware('throttle:30,1')->name('upload');
    Route::get('/{id}/edit',[CmsContentController::class,'edit'])->whereNumber('id')->name('edit');
    Route::put('/{id}',[CmsContentController::class,'update'])->whereNumber('id')->name('update');
    Route::delete('/{id}',[CmsContentController::class,'destroy'])->whereNumber('id')->name('destroy');
});
Route::get('/content/{kind}',[PublicContent::class,'index'])->where('kind','blogs|events')->name('frontend.content.index');
// Use the same route parameter order for the action, while preserving existing single slug CMS pages.
Route::get('/content/{kind}/{slug}',[PublicContent::class,'show'])->where(['kind'=>'blogs|events','slug'=>'[a-z0-9-]+'])->name('frontend.content.show');

// Product rich-text editor media uses the same ERP create/edit permission checks
// in ProductController; register separately to preserve customized ERP routes.
Route::post('/erp/inventory/products/editor-image', [\App\Http\Controllers\ERP\Inventory\ProductController::class, 'editorImage'])
    ->middleware(['auth', 'throttle:30,1'])
    ->name('erp.inventory.products.editor-image');
