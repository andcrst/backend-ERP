<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('permissions')) {
            return;
        }

        $role = Role::query()->where('name', 'warehouse')->where('guard_name', 'web')->first();
        $permission = Permission::query()->where('name', 'finance.dashboard')->where('guard_name', 'web')->first();

        if ($role !== null && $permission !== null && $role->hasPermissionTo($permission)) {
            $role->revokePermissionTo($permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Tidak mengembalikan permission sensitif secara otomatis.
    }
};
