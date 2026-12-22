<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Core\Support\PermissionCatalogue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The warehouse prepares sales orders before they are invoiced, and an administrator can move a short item to another
 * warehouse. RolePermissionSeeder gives these to the warehouse roles and the owner; this does the same for roles that
 * already exist in a deployed database, where re-running the seeder would reset every role to its defaults.
 */
return new class extends Migration
{
    /** @var array<string, array<int, string>> */
    private const GRANTS = [
        'Administrator' => ['order-preparations.view', 'order-preparations.prepare', 'order-preparations.reassign'],
        'Owner' => ['order-preparations.reassign'],
        'Warehouse Manager' => ['order-preparations.view', 'order-preparations.prepare'],
        'Warehouse Employee' => ['order-preparations.view', 'order-preparations.prepare'],
    ];

    public function up(): void
    {
        $known = PermissionCatalogue::names();

        foreach (self::GRANTS as $role => $permissions) {
            $permissions = array_values(array_intersect($permissions, $known));

            foreach ($permissions as $name) {
                Permission::findOrCreate($name, 'web');
            }

            Role::query()->where('guard_name', 'web')->where('name', $role)->first()?->givePermissionTo($permissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // The permissions stay; revoking them from roles is the admin's call.
    }
};
