<?php

declare(strict_types=1);

use App\Http\Controllers\ERP\HRM\EmployeeLeaveRequestController;
use Illuminate\Support\Facades\Route;

Route::get('/erp/leave/requests/{leaveRequest}/attachment', [EmployeeLeaveRequestController::class, 'download'])->whereNumber('leaveRequest')->middleware(['auth', 'can:erp.leave-requests.view'])->name('erp.leave-requests.attachment');
