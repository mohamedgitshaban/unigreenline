<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Core\Support\PermissionCatalogue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Confirming or rejecting what a sales rep collected is finance's call. RolePermissionSeeder gives the two permissions
 * to Accountant and Owner (and Administrator holds everything); this does the same for roles that already exist in a
 * deployed database, where re-running the seeder would reset every role to its defaults.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['collections.confirm', 'collections.reject'];

    public function up(): void
    {
        $known = PermissionCatalogue::names();

        foreach (array_intersect(self::PERMISSIONS, $known) as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Role::query()->where('guard_name', 'web')->whereIn('name', ['Administrator', 'Accountant', 'Owner'])->get()
            ->each->givePermissionTo(array_intersect(self::PERMISSIONS, $known));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // The permissions stay; revoking them from roles is the admin's call.
    }
};
