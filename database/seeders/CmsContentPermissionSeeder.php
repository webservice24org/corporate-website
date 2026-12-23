<?php
namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class CmsContentPermissionSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        DB::transaction(function () {
            foreach (['blogs','events'] as $kind) {
                foreach (['view','create','edit','publish','delete'] as $ability) {
                    $permission=Permission::findOrCreate($kind.'.'.$ability,'web');
                    foreach (Role::query()->where('guard_name','web')->whereIn('name',['super-admin','admin'])->get() as $role)
                        $role->givePermissionTo($permission);
                    if (in_array($ability,['view','create','edit'],true)) {
                        $editor=Role::query()->where('guard_name','web')->where('name','editor')->first();
                        if ($editor) $editor->givePermissionTo($permission);
                    }
                }
            }
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
