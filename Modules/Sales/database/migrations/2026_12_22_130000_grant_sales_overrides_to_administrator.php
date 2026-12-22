<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Core\Support\PermissionCatalogue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The administrator can delete a collection or a return in any state. The Administrator role passes every permission
 * check anyway; this lists the new permissions on it in a deployed database so the roles screen shows them.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['collections.delete', 'returns.delete'];

    public function up(): void
    {
        $permissions = array_values(array_intersect(self::PERMISSIONS, PermissionCatalogue::names()));

        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Role::query()->where('guard_name', 'web')->where('name', 'Administrator')->first()?->givePermissionTo($permissions);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // The permissions stay; revoking them from roles is the admin's call.
    }
};
