<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\Invoice;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

class CollectionStoreTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    public function test_accountant_records_a_collection(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Accountant');
        Sanctum::actingAs($user);

        $this->ensureLedgerAccounts($tenant);

        $customer = Customer::factory()->recycle($tenant)->create();
        $invoice = Invoice::factory()->recycle([$tenant, $customer])->create(['total' => 500, 'balance' => 500, 'paid' => 0]);

        $response = $this->postJson('/api/v1/collections', [
            'invoice_id' => $invoice->id,
            'amount' => 500,
            'payment_method_id' => $this->paymentMethodId($tenant),
        ]);

        $response->assertCreated();
        $response->assertJsonPath('data.amount', '500.00');
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_collection_without_a_payment_method_goes_to_the_cash_account(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Accountant');
        Sanctum::actingAs($user);

        $this->ensureLedgerAccounts($tenant);

        $customer = Customer::factory()->recycle($tenant)->create();
        $invoice = Invoice::factory()->recycle([$tenant, $customer])->create(['total' => 500, 'balance' => 500, 'paid' => 0]);

        $response = $this->postJson('/api/v1/collections', [
            'invoice_id' => $invoice->id,
            'amount' => 500,
        ]);

        $response->assertCreated();
        $response->assertJsonPath('data.payment_method.id', $this->paymentMethodId($tenant));
        $response->assertJsonPath('data.account.code', '1110');
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_amount_over_balance_returns_422(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Accountant');
        Sanctum::actingAs($user);

        $customer = Customer::factory()->recycle($tenant)->create();
        $invoice = Invoice::factory()->recycle([$tenant, $customer])->create(['total' => 500, 'balance' => 200, 'paid' => 300]);

        $response = $this->postJson('/api/v1/collections', [
            'invoice_id' => $invoice->id,
            'amount' => 201,
            'payment_method_id' => $this->paymentMethodId($tenant),
        ]);

        $response->assertUnprocessable();
    }

    public function test_customer_service_role_cannot_record_a_collection(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Customer Service');
        Sanctum::actingAs($user);

        $customer = Customer::factory()->recycle($tenant)->create();
        $invoice = Invoice::factory()->recycle([$tenant, $customer])->create();

        $response = $this->postJson('/api/v1/collections', [
            'invoice_id' => $invoice->id,
            'amount' => 100,
            'payment_method_id' => $this->paymentMethodId($tenant),
        ]);

        $response->assertForbidden();
    }
}
