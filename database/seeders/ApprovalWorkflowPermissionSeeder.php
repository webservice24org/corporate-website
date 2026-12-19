<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

final class ApprovalWorkflowPermissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['view', 'manage', 'publish'] as $action) {
            Permission::findOrCreate('erp.approval-workflows.'.$action, 'web');
        }
        Permission::findOrCreate('erp.approval-inbox.view', 'web');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
