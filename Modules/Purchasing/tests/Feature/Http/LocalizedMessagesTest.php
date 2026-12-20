<?php

namespace Modules\Purchasing\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Purchasing\Models\Supplier;
use Tests\TestCase;

/**
 * What the purchasing endpoints say when they refuse follows `Accept-Language`.
 */
class LocalizedMessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_says_a_supplier_has_no_contract_in_the_language_asked_for(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Purchasing');
        Sanctum::actingAs($user);
        $supplier = Supplier::factory()->recycle($tenant)->create(['contract_data' => null]);

        $this->getJson("/api/v1/suppliers/{$supplier->id}/contract")
            ->assertNotFound()
            ->assertJsonPath('message', 'This supplier has no contract.');

        $this->withHeaders(['Accept-Language' => 'ar'])->getJson("/api/v1/suppliers/{$supplier->id}/contract")
            ->assertNotFound()
            ->assertJsonPath('message', 'لا يوجد عقد لهذا المورّد.');
    }
}
