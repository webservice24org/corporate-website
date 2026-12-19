<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

final class LeaveCancellationPermissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['view', 'create', 'submit', 'approve', 'reject', 'withdraw', 'post'] as $action) {
            Permission::findOrCreate('erp.leave-cancellations.'.$action, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
