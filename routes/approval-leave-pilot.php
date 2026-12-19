<?php

use App\Http\Controllers\ERP\Approval\ApprovalLeavePilotController;
use App\Http\Controllers\ERP\Approval\LeaveApprovalIntegrationController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('erp/approval-leave-pilot')->name('erp.approval-leave-pilot.')->group(function (): void {
    Route::post('/activate', [LeaveApprovalIntegrationController::class, 'activate'])->middleware(['can:erp.approval-workflows.view', 'can:erp.approval-workflows.publish'])->name('activate');
    Route::post('/pause', [LeaveApprovalIntegrationController::class, 'pause'])->middleware(['can:erp.approval-workflows.view', 'can:erp.approval-workflows.publish'])->name('pause');
    Route::get('/', [ApprovalLeavePilotController::class, 'index'])->middleware('can:erp.approval-workflows.view')->name('index');
    Route::post('/prepare', [ApprovalLeavePilotController::class, 'prepare'])->middleware(['can:erp.approval-workflows.view', 'can:erp.approval-workflows.manage'])->name('prepare');
    Route::post('/withdraw', [ApprovalLeavePilotController::class, 'withdraw'])->middleware(['can:erp.approval-workflows.view', 'can:erp.approval-workflows.manage'])->name('withdraw');
});

Route::post('/erp/leave/requests/{leaveRequest}/submit-shared', [LeaveApprovalIntegrationController::class, 'submit'])
    ->middleware(['auth', 'can:erp.leave-requests.view', 'can:erp.leave-requests.create'])->name('erp.leave-requests.submit-shared');
