<?php

namespace Modules\Core\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * What the shared endpoints say when they refuse follows `Accept-Language`.
 */
class LocalizedMessagesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::factory()->recycle(Tenant::factory()->create())->create();
        $this->admin->assignRole('Administrator');
        Sanctum::actingAs($this->admin);
    }

    public function test_refuses_to_delete_your_own_account_in_the_language_asked_for(): void
    {
        $this->deleteJson("/api/v1/users/{$this->admin->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'You cannot delete your own account.');

        $this->withHeaders(['Accept-Language' => 'ar'])->deleteJson("/api/v1/users/{$this->admin->id}")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'لا يمكنك حذف حسابك الخاص.');
    }

    public function test_refuses_to_delete_a_role_that_is_in_use_in_the_language_asked_for(): void
    {
        $role = Role::query()->where('name', 'Sales Rep')->firstOrFail();
        User::factory()->recycle($this->admin->tenant)->create()->assignRole($role);

        $this->deleteJson("/api/v1/roles/{$role->id}")
            ->assertConflict()
            ->assertJsonPath('message', 'This role is assigned to users. Reassign them before deleting it.');

        $this->withHeaders(['Accept-Language' => 'ar'])->deleteJson("/api/v1/roles/{$role->id}")
            ->assertConflict()
            ->assertJsonPath('message', 'هذا الدور مُسند إلى مستخدمين. أعد إسنادهم قبل حذفه.');
    }

    public function test_rejects_an_unknown_filter_operator_in_the_language_asked_for(): void
    {
        $this->getJson('/api/v1/users?filter[name][regexp]=.*')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['filter.name' => 'Unknown filter operator [regexp]. Allowed:']);

        $this->withHeaders(['Accept-Language' => 'ar'])->getJson('/api/v1/users?filter[name][regexp]=.*')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['filter.name' => 'عامل التصفية [regexp] غير معروف. المسموح:']);
    }
}
