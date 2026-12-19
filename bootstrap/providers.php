<?php

use App\Providers\AppServiceProvider;
use App\Providers\BusinessNotificationServiceProvider;
use App\Providers\LeaveApprovalServiceProvider;

return [
    AppServiceProvider::class,
    BusinessNotificationServiceProvider::class,
    LeaveApprovalServiceProvider::class,
];
