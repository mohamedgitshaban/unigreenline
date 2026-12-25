<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

class SalesOrderStoreTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    public function test_sales_rep_creates_an_order_under_their_own_name(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $rep = User::factory()->recycle($tenant)->create();
        $rep->assignRole('Sales Rep');
        Sanctum::actingAs($rep);

        $customer = Customer::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();
        $warehouse->users()->attach($rep);
        $product = Product::factory()->listedAt(65)->recycle($tenant)->create();
        InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])->withQtyCartons(50)->create();

        $response = $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $customer->id,
            'order_date' => '2026-12-20',
            'payment_method_id' => $this->paymentMethodId($tenant),
            'lines' => [
                ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'qty' => 5, 'unit' => 'Carton', 'unit_price' => 65],
            ],
        ]);

        $response->assertCreated();
        $response->assertJsonPath('data.sales_rep.id', $rep->id);
        $response->assertJsonPath('data.order_date', '2026-12-20');
    }

    public function test_order_without_an_order_date_returns_422(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $rep = User::factory()->recycle($tenant)->create();
        $rep->assignRole('Sales Rep');
        Sanctum::actingAs($rep);

        $customer = Customer::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();
        $warehouse->users()->attach($rep);
        $product = Product::factory()->listedAt(65)->recycle($tenant)->create();
        InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])->withQtyCartons(50)->create();

        $response = $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $customer->id,
            'lines' => [
                ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'qty' => 5, 'unit' => 'Carton', 'unit_price' => 65],
            ],
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['order_date']);
        $this->assertDatabaseCount('sales_orders', 0);
    }

    public function test_order_without_a_payment_method_is_created_on_credit(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $rep = User::factory()->recycle($tenant)->create();
        $rep->assignRole('Sales Rep');
        Sanctum::actingAs($rep);

        $customer = Customer::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();
        $warehouse->users()->attach($rep);
        $product = Product::factory()->listedAt(65)->recycle($tenant)->create();
        InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])->withQtyCartons(50)->create();

        $response = $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $customer->id,
            'order_date' => '2026-12-20',
            'lines' => [
                ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'qty' => 5, 'unit' => 'Carton', 'unit_price' => 65],
            ],
        ]);

        $response->assertCreated();
        $response->assertJsonPath('data.payment_method', null);
        $this->assertDatabaseHas('sales_orders', ['customer_id' => $customer->id, 'payment_method_id' => null]);
    }

    public function test_sales_rep_cannot_create_an_order_under_another_reps_name(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $rep = User::factory()->recycle($tenant)->create();
        $rep->assignRole('Sales Rep');
        Sanctum::actingAs($rep);
        $otherRep = User::factory()->recycle($tenant)->create();

        $customer = Customer::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();
        $warehouse->users()->attach($rep);
        $product = Product::factory()->listedAt(65)->recycle($tenant)->create();

        $response = $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $customer->id,
            'order_date' => '2026-12-15',
            'sales_rep_id' => $otherRep->id,
            'payment_method_id' => $this->paymentMethodId($tenant),
            'lines' => [
                ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'qty' => 5, 'unit' => 'Carton', 'unit_price' => 65],
            ],
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['sales_rep_id']);
    }

    public function test_insufficient_stock_returns_422_with_shortfall_details(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $rep = User::factory()->recycle($tenant)->create();
        $rep->assignRole('Sales Rep');
        Sanctum::actingAs($rep);

        $customer = Customer::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();
        $warehouse->users()->attach($rep);
        $product = Product::factory()->listedAt(65)->recycle($tenant)->create(['carton_qty' => 10]);
        InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])->withQtyCartons(2)->create();

        $response = $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $customer->id,
            'order_date' => '2026-12-15',
            'payment_method_id' => $this->paymentMethodId($tenant),
            'lines' => [
                ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'qty' => 5, 'unit' => 'Carton', 'unit_price' => 65],
            ],
        ]);

        $response->assertUnprocessable();
        $response->assertJsonPath('shortfalls.0.needed', 50);
        $response->assertJsonPath('shortfalls.0.available', 20);
        $response->assertJsonPath('shortfalls.0.unit', 'pack');
    }

    /**
     * user_warehouses assignment (spec §2 layer 1) scopes Inventory-module
     * warehouse access, not who may sell out of a warehouse — a Sales Rep
     * or Manager never gets assigned to a warehouse at all, so requiring
     * that here would make order creation impossible for Sales roles.
     */
    public function test_sales_rep_can_create_an_order_against_a_warehouse_they_are_not_assigned_to(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $rep = User::factory()->recycle($tenant)->create();
        $rep->assignRole('Sales Rep');
        Sanctum::actingAs($rep);

        $customer = Customer::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create(); // not assigned to $rep
        $product = Product::factory()->listedAt(65)->recycle($tenant)->create();
        InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])->withQtyCartons(50)->create();

        $response = $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $customer->id,
            'order_date' => '2026-12-15',
            'payment_method_id' => $this->paymentMethodId($tenant),
            'lines' => [
                ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'qty' => 5, 'unit' => 'Carton', 'unit_price' => 65],
            ],
        ]);

        $response->assertCreated();
    }

    public function test_every_line_must_name_its_warehouse(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $rep = User::factory()->recycle($tenant)->create();
        $rep->assignRole('Sales Rep');
        Sanctum::actingAs($rep);

        $customer = Customer::factory()->recycle($tenant)->create();
        $product = Product::factory()->listedAt(65)->recycle($tenant)->create();

        $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $customer->id,
            'order_date' => '2026-12-15',
            'payment_method_id' => $this->paymentMethodId($tenant),
            'lines' => [
                ['product_id' => $product->id, 'qty' => 5, 'unit' => 'Carton', 'unit_price' => 65],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['lines.0.warehouse_id']);
    }

    public function test_the_order_takes_its_warehouse_from_the_first_line_ignoring_any_top_level_value(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $rep = User::factory()->recycle($tenant)->create();
        $rep->assignRole('Sales Rep');
        Sanctum::actingAs($rep);

        $customer = Customer::factory()->recycle($tenant)->create();
        $first = Warehouse::factory()->recycle($tenant)->create();
        $other = Warehouse::factory()->recycle($tenant)->create();
        $product = Product::factory()->listedAt(65)->recycle($tenant)->create();
        InventoryBatch::factory()->recycle([$tenant, $product, $first])->withQtyCartons(50)->create();

        $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $customer->id,
            'order_date' => '2026-12-15',
            'warehouse_id' => $other->id,
            'payment_method_id' => $this->paymentMethodId($tenant),
            'lines' => [
                ['product_id' => $product->id, 'warehouse_id' => $first->id, 'qty' => 5, 'unit' => 'Carton', 'unit_price' => 65],
            ],
        ])->assertCreated()->assertJsonPath('data.warehouse.id', $first->id);
    }

    public function test_customer_service_role_cannot_create_a_sales_order(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $user = User::factory()->recycle($tenant)->create();
        $user->assignRole('Customer Service');
        Sanctum::actingAs($user);

        $customer = Customer::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();
        $product = Product::factory()->listedAt(65)->recycle($tenant)->create();

        $response = $this->postJson('/api/v1/sales-orders', [
            'customer_id' => $customer->id,
            'order_date' => '2026-12-15',
            'payment_method_id' => $this->paymentMethodId($tenant),
            'lines' => [
                ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'qty' => 5, 'unit' => 'Carton', 'unit_price' => 65],
            ],
        ]);

        $response->assertForbidden();
    }
}
