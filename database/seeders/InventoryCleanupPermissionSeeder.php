<?php

namespace Database\Seeders;

use App\Services\Inventory\InventoryCleanup;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class InventoryCleanupPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();
        DB::transaction(function (): void {
            $super = Role::findByName('super-admin', 'web');
            foreach (InventoryCleanup::PERMISSIONS as $name) {
                $permission = Permission::findOrCreate($name, 'web');
                $super->givePermissionTo($permission);
                // Remove only these dedicated cleanup abilities from other roles.
                foreach (Role::query()->where('guard_name', 'web')->where('id', '!=', $super->id)->get() as $role) {
                    if ($role->hasPermissionTo($permission)) $role->revokePermissionTo($permission);
                }
            }
        });
        $registrar->forgetCachedPermissions();
    }
}
