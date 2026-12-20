<?php

namespace Modules\Accounting\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Tests\TestCase;

/**
 * What the accounting endpoints say when they refuse follows `Accept-Language`.
 */
class LocalizedMessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_refuses_to_delete_a_system_account_in_the_language_asked_for(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);
        $system = Account::factory()->recycle($tenant)->create(['code' => '1300', 'type' => 'Asset']);

        $this->deleteJson("/api/v1/chart-of-accounts/{$system->id}")
            ->assertConflict()
            ->assertExactJson(['message' => 'System accounts used by automatic postings cannot be deleted.']);

        $this->withHeaders(['Accept-Language' => 'ar'])->deleteJson("/api/v1/chart-of-accounts/{$system->id}")
            ->assertConflict()
            ->assertExactJson(['message' => 'لا يمكن حذف الحسابات النظامية المستخدمة في الترحيل التلقائي.']);
    }
}
