<?php

return [
    // Explicit opt-in, limited to quotation approval by the identified creator.
    // Other sales approvals and credit overrides always remain independent.
    'quotation_super_admin_self_approval' => env('ERP_QUOTATION_SUPER_ADMIN_SELF_APPROVAL', false),
];
