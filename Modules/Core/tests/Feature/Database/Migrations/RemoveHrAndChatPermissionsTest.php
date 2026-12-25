<?php

namespace Modules\Core\Tests\Feature\Database\Migrations;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\User;
use Modules\Core\Support\PermissionCatalogue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RemoveHrAndChatPermissionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_deletes_every_hr_and_chat_permission_with_the_links_to_roles_and_users(): void
    {
        $retired = PermissionCatalogue::retiredNames();
        $this->seedADatabaseFromBeforeTheGroupsWereRetired();

        $kept = Permission::query()->whereNotIn('name', $retired)->pluck('name')->sort()->values()->all();
        $user = User::factory()->create();
        $user->givePermissionTo(['employees.view', 'conversations.view', 'invoices.view']);
        $salesManagerBefore = $this->permissionsOf('Sales Manager');

        $this->migration()->up();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertSame(0, Permission::query()->whereIn('name', $retired)->count(), 'a retired permission survived');
        $this->assertSame($kept, Permission::query()->pluck('name')->sort()->values()->all());
        $this->assertSame(0, DB::table('role_has_permissions')->whereNotIn('permission_id', Permission::query()->select('id'))->count());
        $this->assertSame(['invoices.view'], $user->fresh()->getDirectPermissions()->pluck('name')->all());
        $this->assertSame(['invoices.view'], DB::table('model_has_permissions')->join('permissions', 'permissions.id', '=', 'model_has_permissions.permission_id')->pluck('name')->all());

        $this->assertSame(array_values(array_diff($salesManagerBefore, $retired)), $this->permissionsOf('Sales Manager'));
        $this->assertContains('sales-orders.view', $this->permissionsOf('Sales Manager'));
        $this->assertSame($kept, $this->permissionsOf('Administrator'));
    }

    public function test_the_hr_manager_and_employee_roles_and_their_users_stay_but_hold_nothing(): void
    {
        $this->seedADatabaseFromBeforeTheGroupsWereRetired();
        $employee = User::factory()->create();
        $employee->assignRole('Employee');

        $this->migration()->up();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertSame([], $this->permissionsOf('HR Manager'));
        $this->assertSame([], $this->permissionsOf('Employee'));
        $this->assertTrue($employee->fresh()->hasRole('Employee'));
        $this->assertFalse($employee->fresh()->can('employees.view'));
    }

    public function test_it_changes_nothing_on_a_database_that_never_had_them(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $before = Permission::query()->count();
        $links = DB::table('role_has_permissions')->count();

        $this->migration()->up();

        $this->assertSame($before, Permission::query()->count());
        $this->assertSame($links, DB::table('role_has_permissions')->count());
    }

    /**
     * Seeds the roles with HR and Chat switched on, as every database was until these groups were retired,
     * then puts the application back as it is now.
     */
    private function seedADatabaseFromBeforeTheGroupsWereRetired(): void
    {
        config(['core.retired_permission_groups' => []]);
        $this->seed(RolePermissionSeeder::class);
        config(['core.retired_permission_groups' => ['hr', 'chat']]);

        $this->assertContains('employees.view', $this->permissionsOf('HR Manager'));
        $this->assertContains('conversations.view', $this->permissionsOf('Sales Manager'));
    }

    private function migration(): object
    {
        return require base_path('Modules/Core/database/migrations/2026_12_25_132151_remove_hr_and_chat_permissions.php');
    }

    /**
     * @return array<int, string>
     */
    private function permissionsOf(string $role): array
    {
        return Role::findByName($role, 'web')->permissions()->pluck('name')->sort()->values()->all();
    }
}
