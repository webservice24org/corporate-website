<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\Company;
use App\Models\User;
use App\Notifications\AttendancePunchNotification;
use App\Notifications\InventoryLowStockNotification;
use App\Services\Inventory\LowStockCompanyAccess;
use Illuminate\Database\Eloquent\Relations\MorphMany;

final class NotificationVisibility
{
    public function __construct(private readonly LowStockCompanyAccess $inventory) {}

    /** Attendance alert access matches the Phase 7 Attendance Operations dashboard. */
    public function attendanceCompanyIds(User $user): array
    {
        if ($user->hasRole('super-admin')) {
            return Company::query()->where('status','active')->pluck('id')->map(fn($id)=>(int)$id)->all();
        }
        if (!$user->can('erp.attendance-records.view')) return [];
        return $user->employee()->where('employment_status','active')
            ->whereHas('company',fn($q)=>$q->where('status','active'))->pluck('company_id')->map(fn($id)=>(int)$id)->all();
    }

    public function visible(User $user): MorphMany
    {
        $inventoryIds=$this->inventory->allowedCompanyIds($user);
        $attendanceIds=$this->attendanceCompanyIds($user);
        return $user->notifications()->where(function($q)use($inventoryIds,$attendanceIds){
            $q->whereNotIn('type',[InventoryLowStockNotification::class,AttendancePunchNotification::class]);
            if ($inventoryIds) $q->orWhere(fn($i)=>$i->where('type',InventoryLowStockNotification::class)->whereIn('data->company_id',$inventoryIds));
            if ($attendanceIds) $q->orWhere(fn($a)=>$a->where('type',AttendancePunchNotification::class)->whereIn('data->company_id',$attendanceIds));
        });
    }
}
