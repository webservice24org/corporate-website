<?php

declare(strict_types=1);

use App\Http\Controllers\ERP\Approval\ApprovalInboxController;
use App\Http\Controllers\ERP\Approval\ApprovalWorkflowController;
use Illuminate\Support\Facades\Route;

Route::prefix('erp/approval-workflows')->middleware(['auth', 'can:erp.approval-workflows.view'])->name('erp.approval-workflows.')->group(function (): void {
    Route::get('/', [ApprovalWorkflowController::class, 'index'])->name('index');
    Route::get('/create', [ApprovalWorkflowController::class, 'create'])->middleware('can:erp.approval-workflows.manage')->name('create');
    Route::post('/', [ApprovalWorkflowController::class, 'store'])->middleware(['can:erp.approval-workflows.manage', 'throttle:30,1'])->name('store');
    Route::get('/{definition}', [ApprovalWorkflowController::class, 'show'])->whereNumber('definition')->name('show');
    Route::get('/{definition}/edit', [ApprovalWorkflowController::class, 'edit'])->whereNumber('definition')->middleware('can:erp.approval-workflows.manage')->name('edit');
    Route::put('/{definition}', [ApprovalWorkflowController::class, 'update'])->whereNumber('definition')->middleware(['can:erp.approval-workflows.manage', 'throttle:30,1'])->name('update');
    Route::post('/{definition}/publish', [ApprovalWorkflowController::class, 'publish'])->whereNumber('definition')->middleware(['can:erp.approval-workflows.publish', 'throttle:30,1'])->name('publish');
    Route::post('/{definition}/enabled', [ApprovalWorkflowController::class, 'toggle'])->whereNumber('definition')->middleware(['can:erp.approval-workflows.manage', 'throttle:30,1'])->name('enabled');
});

Route::prefix('erp/approvals')->middleware(['auth', 'can:erp.approval-inbox.view'])->name('erp.approvals.')->group(function (): void {
    Route::get('/', [ApprovalInboxController::class, 'index'])->name('index');
    Route::get('/{approvalRequest}', [ApprovalInboxController::class, 'show'])->whereNumber('approvalRequest')->name('show');
    Route::post('/{approvalRequest}', [ApprovalInboxController::class, 'act'])->whereNumber('approvalRequest')->middleware('throttle:30,1')->name('act');
});
