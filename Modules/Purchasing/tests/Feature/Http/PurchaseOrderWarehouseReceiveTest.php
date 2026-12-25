<?php

namespace Modules\Purchasing\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Models\PurchaseOrderLine;
use Modules\Purchasing\Models\Supplier;
use Tests\TestCase;

/**
 * The warehouse confirming that what it ordered has arrived: the people of a warehouse receive the purchase orders
 * addressed to it, and only those, without seeing what anything cost.
 */
class PurchaseOrderWarehouseReceiveTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $main;

    private Warehouse $branch;

    private PurchaseOrder $order;

    private PurchaseOrderLine $line;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->main = Warehouse::factory()->recycle($this->tenant)->create();
        $this->branch = Warehouse::factory()->recycle($this->tenant)->create();
        $supplier = Supplier::factory()->recycle($this->tenant)->create();
        $product = Product::factory()->recycle($this->tenant)->create();
        $this->order = PurchaseOrder::factory()->recycle([$this->tenant, $supplier, $this->main])->create(['status' => 'sent', 'subtotal' => 1000, 'tax_amount' => 0, 'total' => 1000]);
        $this->line = PurchaseOrderLine::factory()->for($this->order, 'purchaseOrder')->create(['product_id' => $product->id, 'qty_cartons' => 10, 'cost_per_carton' => 100, 'total' => 1000]);
        Account::factory()->recycle($this->tenant)->create(['code' => '1300', 'type' => 'Asset']);
        Account::factory()->recycle($this->tenant)->create(['code' => '2100', 'type' => 'Liability']);
    }

    public function test_the_manager_of_a_warehouse_confirms_its_order_arrived_and_the_stock_goes_in_without_any_money_shown(): void
    {
        $manager = $this->userWithRole('Warehouse Manager');
        $this->main->update(['manager_id' => $manager->id]);
        Sanctum::actingAs($manager);

        $response = $this->postJson("/api/v1/purchase-orders/{$this->order->id}/receive", $this->receipt())->assertOk();

        $response->assertJsonPath('data.id', $this->order->id)
            ->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.stock_added', true)
            ->assertJsonPath('data.warehouse.id', $this->main->id);
        foreach (['total', 'subtotal', 'tax_amount', 'supplier', 'supplier_invoice'] as $money) {
            $response->assertJsonMissingPath("data.{$money}");
        }
        $this->assertDatabaseHas('inventory_batches', ['batch_no' => 'BATCH-001', 'warehouse_id' => $this->main->id, 'qty_cartons' => 10]);
        $this->assertDatabaseHas('purchase_orders', ['id' => $this->order->id, 'stock_added' => true, 'status' => 'received']);
    }

    public function test_a_warehouse_employee_assigned_to_the_warehouse_can_confirm_too(): void
    {
        $employee = $this->userWithRole('Warehouse Employee');
        $this->main->users()->attach($employee);
        Sanctum::actingAs($employee);

        $this->postJson("/api/v1/purchase-orders/{$this->order->id}/receive", $this->receipt())
            ->assertOk()
            ->assertJsonPath('data.status', 'received');
    }

    public function test_the_people_of_another_warehouse_are_forbidden_and_nothing_is_received(): void
    {
        $manager = $this->userWithRole('Warehouse Manager');
        $this->branch->update(['manager_id' => $manager->id]);
        Sanctum::actingAs($manager);

        $this->postJson("/api/v1/purchase-orders/{$this->order->id}/receive", $this->receipt())->assertForbidden();

        $this->assertDatabaseMissing('inventory_batches', ['batch_no' => 'BATCH-001']);
        $this->assertDatabaseHas('purchase_orders', ['id' => $this->order->id, 'stock_added' => false, 'status' => 'sent']);
    }

    public function test_confirming_does_not_let_the_warehouse_read_the_purchase_order(): void
    {
        $manager = $this->userWithRole('Warehouse Manager');
        $this->main->update(['manager_id' => $manager->id]);
        Sanctum::actingAs($manager);

        $this->getJson("/api/v1/purchase-orders/{$this->order->id}")->assertForbidden();
    }

    public function test_purchasing_receives_an_order_of_any_warehouse_and_gets_the_whole_order_back(): void
    {
        Sanctum::actingAs($this->userWithRole('Purchasing'));

        $this->postJson("/api/v1/purchase-orders/{$this->order->id}/receive", $this->receipt())
            ->assertOk()
            ->assertJsonPath('data.status', 'received')
            ->assertJsonPath('data.total', '1000.00')
            ->assertJsonPath('data.supplier.id', $this->order->supplier_id);
    }

    public function test_a_role_without_the_receive_permission_is_forbidden(): void
    {
        Sanctum::actingAs($this->userWithRole('Sales Rep'));

        $this->postJson("/api/v1/purchase-orders/{$this->order->id}/receive", $this->receipt())->assertForbidden();
    }

    public function test_an_order_of_another_company_is_not_found_even_for_its_administrator(): void
    {
        $outsider = User::factory()->create();
        $outsider->assignRole('Administrator');
        Sanctum::actingAs($outsider);

        $this->postJson("/api/v1/purchase-orders/{$this->order->id}/receive", $this->receipt())->assertNotFound();

        $this->assertDatabaseHas('purchase_orders', ['id' => $this->order->id, 'stock_added' => false]);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * @return array{receipts: array<int, array{line_id: string, batch_no: string, exp_date: string}>}
     */
    private function receipt(): array
    {
        return ['receipts' => [['line_id' => $this->line->id, 'batch_no' => 'BATCH-001', 'exp_date' => '2027-12-31']]];
    }
}
