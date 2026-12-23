<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\User;
use App\Notifications\InventoryLowStockNotification;
use App\Notifications\AttendancePunchNotification;

final class NotificationFeed
{
    public function __construct(private readonly NotificationVisibility $visibility) {}
    public function summary(?User $user): array
    {
        if (!$user) return ['unread_count'=>0,'items'=>[]];
        $q=$this->visibility->visible($user);
        return ['unread_count'=>(clone $q)->whereNull('read_at')->count(),
            'items'=>(clone $q)->latest()->orderByDesc('id')->limit(12)->get()->map(fn($n)=>self::format($n))->values()->all()];
    }
    public static function format($notification): array
    {
        $data=$notification->data;
        $inventory=$notification->type===InventoryLowStockNotification::class;
        $severity=(string)($data['severity']??'low_stock');
        $event=(string)($data['event']??'created');
        $base=[
            'id'=>$notification->id,'type'=>$inventory?'inventory.low_stock':($data['type']??'notification'),
            'title'=>$inventory?($event==='reopened'?'Low-stock alert reopened':'Low-stock alert'):($data['title']??'Notification'),
            'message'=>$inventory?'Inventory alert ('.str_replace('_',' ',$severity).') for product #'.(string)($data['product_id']??'').'.':($data['message']??null),
            'url'=>$inventory?'/erp/inventory/low-stock?company_id='.(int)($data['company_id']??0):($data['url']??null),
            'lead_id'=>$data['lead_id']??null,'lead_number'=>$data['lead_number']??null,
            'company_id'=>$inventory?($data['company_id']??null):null,'alert_id'=>$inventory?($data['alert_id']??null):null,'severity'=>$inventory?$severity:null,
            'read_at'=>$notification->read_at?->toISOString(),'created_at'=>$notification->created_at?->toISOString(),
        ];
        return $notification->type===AttendancePunchNotification::class ? [...$base,...AttendanceBellSync::present($data)] : $base;
    }
}
