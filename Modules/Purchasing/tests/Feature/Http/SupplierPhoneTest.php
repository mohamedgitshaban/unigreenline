<?php

namespace Modules\Purchasing\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Purchasing\Models\Supplier;
use Tests\TestCase;

class SupplierPhoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_supplier_phone_number_has_to_be_a_number(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Purchasing');
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/suppliers', ['name' => 'Letters Pharma', 'phone' => 'abc'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone']);
        $this->postJson('/api/v1/suppliers', ['name' => 'Digits Pharma', 'phone' => '+20 2 2345 6789'])->assertCreated();

        $supplier = Supplier::factory()->recycle($tenant)->create();

        $this->putJson("/api/v1/suppliers/{$supplier->id}", ['phone' => 'call me'])->assertUnprocessable()->assertJsonValidationErrors(['phone']);
        $this->putJson("/api/v1/suppliers/{$supplier->id}", ['phone' => '01001234567'])->assertOk();
    }
}
