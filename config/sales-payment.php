<?php

return [
    // Explicit opt-in permits a Super Admin who created an independently approved
    // order to authorize its credit exception with a recorded reason.
    'super_admin_credit_authorization' => env('ERP_ORDER_SUPER_ADMIN_CREDIT_AUTHORIZATION', false),
];
