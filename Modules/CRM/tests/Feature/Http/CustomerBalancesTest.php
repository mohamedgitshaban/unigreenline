<?php

namespace Modules\CRM\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\Invoice;
use Tests\TestCase;

/**
 * A customer's money is not one number: what they owe on credit (`balance`), what is waiting to be collected on cash
 * invoices (`awaiting_collection`) and what the company owes them (`credit_balance`) are told apart, in the list and
 * in the detail.
 */
class CustomerBalancesTest extends TestCase
{
    use RefreshDatabase;

    public function test_cash_invoices_waiting_to_be_collected_are_shown_apart_from_the_credit_balance(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Administrator');
        Sanctum::actingAs($user);

        $customer = Customer::factory()->recycle($tenant)->create(['balance' => 250, 'credit_balance' => 1115]);
        Invoice::factory()->recycle([$tenant, $customer])->cash()->create(['total' => 17100, 'balance' => 17100, 'status' => 'outstanding']);
        Invoice::factory()->recycle([$tenant, $customer])->cash()->create(['total' => 400, 'balance' => 150, 'status' => 'partial']);
        Invoice::factory()->recycle([$tenant, $customer])->cash()->create(['total' => 900, 'balance' => 0, 'status' => 'paid']);
        Invoice::factory()->recycle([$tenant, $customer])->create(['total' => 250, 'balance' => 250, 'status' => 'outstanding']);

        $this->getJson('/api/v1/customers')
            ->assertOk()
            ->assertJsonPath('data.0.balance', '250.00')
            ->assertJsonPath('data.0.awaiting_collection', '17250.00')
            ->assertJsonPath('data.0.credit_balance', '1115.00');

        $this->getJson("/api/v1/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.balance', '250.00')
            ->assertJsonPath('data.awaiting_collection', '17250.00')
            ->assertJsonPath('data.credit_balance', '1115.00');
    }
}
