<?php

use App\Http\Controllers\Employee\SelfAttendanceController;
use App\Http\Controllers\ERP\HRM\SelfAttendanceEvidenceController;
use App\Http\Controllers\ERP\HRM\SelfAttendanceMonthlyController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->prefix('employee/attendance')->name('employee.attendance.')->group(function () {
    Route::get('/', [SelfAttendanceController::class, 'index'])->name('index');
    Route::post('/capture-challenge', [SelfAttendanceController::class, 'challenge'])->middleware('throttle:12,1')->name('challenge');
    Route::post('/punch', [SelfAttendanceController::class, 'store'])->middleware('throttle:12,1')->name('punch');
    Route::get('/punches/{punch}/selfie', [SelfAttendanceController::class, 'selfie'])->whereNumber('punch')->middleware('throttle:60,1')->name('selfie');
});

// The controller explicitly checks the Super Admin role (not just a menu or client flag).
Route::middleware('auth')->prefix('erp/attendance/self-evidence')->name('erp.attendance.self-evidence.')->group(function () {
    Route::get('/', [SelfAttendanceEvidenceController::class, 'index'])->name('index');
    Route::get('/{punch}/review', [SelfAttendanceEvidenceController::class, 'review'])->whereNumber('punch')->name('review');
    Route::post('/{punch}/review', [SelfAttendanceEvidenceController::class, 'decide'])->whereNumber('punch')->middleware('throttle:20,1')->name('decide');
    Route::get('/{punch}/selfie', [SelfAttendanceEvidenceController::class, 'selfie'])->whereNumber('punch')->middleware('throttle:90,1')->name('selfie');
});

// All routes explicitly enforce Super Admin authorization in the controller/service.
Route::middleware('auth')->prefix('erp/attendance/self-monthly')->name('erp.attendance.self-monthly.')->group(function () {
    Route::get('/', [SelfAttendanceMonthlyController::class, 'index'])->name('index');
    Route::get('/preview/{kind}', [SelfAttendanceMonthlyController::class, 'live'])->whereIn('kind',['summary','official','work','evidence'])->name('live');
    Route::post('/finalize', [SelfAttendanceMonthlyController::class, 'finalize'])->middleware('throttle:10,1')->name('finalize');
    Route::get('/{report}/export/{kind}', [SelfAttendanceMonthlyController::class, 'export'])->whereNumber('report')->whereIn('kind',['summary','official','work','evidence'])->name('export');
    Route::post('/{report}/cleanup', [SelfAttendanceMonthlyController::class, 'cleanup'])->whereNumber('report')->middleware('throttle:10,1')->name('cleanup');
});

Route::middleware('auth')->prefix('erp/attendance/operations')->name('erp.attendance.operations.')->group(function () {
    Route::get('/', [\App\Http\Controllers\ERP\HRM\AttendanceOperationsController::class,'index'])->name('index');
    Route::post('/employees/{employee}/policy', [\App\Http\Controllers\ERP\HRM\AttendanceOperationsController::class,'store'])->middleware('throttle:15,1')->name('store');
});

// Lightweight shared topbar polling: no page reload and no attendance mutations.
Route::get('/erp/notifications/feed', [\App\Http\Controllers\ERP\NotificationController::class,'feed'])
    ->middleware(['auth','throttle:30,1'])->name('erp.notifications.feed');
