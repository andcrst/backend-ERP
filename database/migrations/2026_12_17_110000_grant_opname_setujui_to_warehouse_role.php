<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::findOrCreate('stok.opname.setujui', 'web');
        $warehouse = Role::query()
            ->where('name', 'warehouse')
            ->where('guard_name', 'web')
            ->first();

        if ($warehouse !== null) {
            $warehouse->givePermissionTo($permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::query()
            ->where('name', 'stok.opname.setujui')
            ->where('guard_name', 'web')
            ->first();
        $warehouse = Role::query()
            ->where('name', 'warehouse')
            ->where('guard_name', 'web')
            ->first();

        if ($warehouse !== null && $permission !== null) {
            $warehouse->revokePermissionTo($permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
