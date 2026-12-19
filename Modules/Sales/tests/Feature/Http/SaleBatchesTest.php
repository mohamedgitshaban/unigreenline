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
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;
use Modules\Sales\Services\CancelDeliveryService;
use Modules\Sales\Services\UpdateSalesOrderStatusService;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * A sale is drawn from the batch that expires first. When that is an older receipt than the newest stock, the order
 * line says so, and (to the administrator, who may see costs) what that batch cost.
 */
class SaleBatchesTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Product $product;

    private InventoryBatch $oldBatch;

    private InventoryBatch $newBatch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->product = Product::factory()->recycle($this->tenant)->create(['carton_qty' => 20, 'tax_pct' => 0]);
        $this->oldBatch = InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])
            ->receivedOn('2026-01-05')->expiringOn('2027-06-30')->withQtyCartons(6)->create(['batch_no' => 'OLD-1', 'cost_per_carton' => 40]);
        $this->newBatch = InventoryBatch::factory()->recycle([$this->tenant, $this->product, $this->warehouse])
            ->receivedOn('2026-09-01')->expiringOn('2028-06-30')->withQtyCartons(100)->create(['batch_no' => 'NEW-1', 'cost_per_carton' => 55]);
    }

    public function test_a_line_drawn_partly_from_an_older_batch_lists_each_batch_with_its_age_and_the_administrator_sees_its_cost(): void
    {
        $order = $this->deliveredOrder(10);
        $this->actingAsRole('Administrator');

        $line = $this->getJson("/api/v1/sales-orders/{$order->id}/lines")->assertOk()->json('data.0');

        $this->assertTrue($line['from_old_batch']);
        $batches = collect($line['batches'])->keyBy('batch_no');
        $this->assertSame(['NEW-1', 'OLD-1'], $batches->keys()->sort()->values()->all());
        $this->assertSame(6, $batches['OLD-1']['qty_cartons']);
        $this->assertTrue($batches['OLD-1']['is_old_batch']);
        $this->assertSame('2026-01-05', $batches['OLD-1']['rcv_date']);
        $this->assertEquals(40, $batches['OLD-1']['cost_per_carton']);
        $this->assertSame(4, $batches['NEW-1']['qty_cartons']);
        $this->assertFalse($batches['NEW-1']['is_old_batch']);
        $this->assertEquals(55, $batches['NEW-1']['cost_per_carton']);
    }

    public function test_someone_who_may_not_see_costs_still_sees_that_a_batch_is_old_but_not_what_it_cost(): void
    {
        $order = $this->deliveredOrder(10);
        $this->actingAsRole('Sales Manager');

        $line = $this->getJson("/api/v1/sales-orders/{$order->id}/lines")->assertOk()->json('data.0');

        $this->assertTrue($line['from_old_batch']);
        $this->assertArrayNotHasKey('cost_per_carton', $line['batches'][0]);
    }

    public function test_a_line_drawn_only_from_the_newest_batch_is_not_flagged(): void
    {
        $this->oldBatch->update(['qty_cartons' => 0]);
        $order = $this->deliveredOrder(3);
        $this->actingAsRole('Administrator');

        $line = $this->getJson("/api/v1/sales-orders/{$order->id}/lines")->assertOk()->json('data.0');

        $this->assertFalse($line['from_old_batch']);
        $this->assertCount(1, $line['batches']);
        $this->assertSame('NEW-1', $line['batches'][0]['batch_no']);
    }

    public function test_an_order_that_has_not_left_the_warehouse_has_no_batches_yet(): void
    {
        $order = $this->order(10);
        $this->actingAsRole('Administrator');

        $line = $this->getJson("/api/v1/sales-orders/{$order->id}/lines")->assertOk()->json('data.0');

        $this->assertFalse($line['from_old_batch']);
        $this->assertSame([], $line['batches']);
    }

    public function test_the_invoice_lines_say_the_same(): void
    {
        $order = $this->deliveredOrder(10);
        $invoiceId = $order->invoices()->firstOrFail()->id;
        $this->actingAsRole('Administrator');

        $this->getJson("/api/v1/invoices/{$invoiceId}/lines")
            ->assertOk()
            ->assertJsonPath('data.0.from_old_batch', true)
            ->assertJsonCount(2, 'data.0.batches');
    }

    public function test_a_cancelled_delivery_leaves_no_batches_on_the_line(): void
    {
        $order = $this->deliveredOrder(10);
        $this->app->make(CancelDeliveryService::class)->cancel($order->delivery()->firstOrFail(), 'Goods came back');
        $this->actingAsRole('Administrator');

        $line = $this->getJson("/api/v1/sales-orders/{$order->id}/lines")->assertOk()->json('data.0');

        $this->assertFalse($line['from_old_batch']);
        $this->assertSame([], $line['batches']);
    }

    public function test_the_batches_of_a_product_say_which_ones_are_older_than_the_newest_stock(): void
    {
        $this->actingAsRole('Administrator');

        $batches = collect($this->getJson("/api/v1/products/{$this->product->id}/batches")->assertOk()->json('data'))->keyBy('batch_no');

        $this->assertTrue($batches['OLD-1']['is_old_batch']);
        $this->assertFalse($batches['NEW-1']['is_old_batch']);
        $this->assertEquals(40, $batches['OLD-1']['cost_per_carton']);
    }

    public function test_the_batches_of_a_warehouse_say_it_too(): void
    {
        $this->actingAsRole('Administrator');

        $batches = collect($this->getJson("/api/v1/warehouses/{$this->warehouse->id}/batches")->assertOk()->json('data'))->keyBy('batch_no');

        $this->assertTrue($batches['OLD-1']['is_old_batch']);
        $this->assertFalse($batches['NEW-1']['is_old_batch']);
    }

    public function test_a_batch_is_only_old_next_to_newer_stock_of_the_same_product_in_the_same_warehouse(): void
    {
        $this->newBatch->delete();
        $otherWarehouse = Warehouse::factory()->recycle($this->tenant)->create();
        InventoryBatch::factory()->recycle([$this->tenant, $this->product, $otherWarehouse])->receivedOn('2026-12-01')->create(['batch_no' => 'ELSEWHERE']);
        $this->actingAsRole('Administrator');

        $batches = collect($this->getJson("/api/v1/products/{$this->product->id}/batches")->assertOk()->json('data'))->keyBy('batch_no');

        $this->assertFalse($batches['OLD-1']['is_old_batch']);
        $this->assertFalse($batches['ELSEWHERE']['is_old_batch']);
    }

    private function order(int $cartons): SalesOrder
    {
        $customer = Customer::factory()->recycle($this->tenant)->create();
        $order = SalesOrder::factory()->recycle([$this->tenant, $customer, $this->warehouse])->create([
            'sales_rep_id' => User::factory()->recycle($this->tenant)->create()->id,
            'payment_method_id' => $this->paymentMethodId($this->tenant), 'status' => 'draft', 'subtotal' => $cartons * 65, 'tax_amount' => 0, 'total' => $cartons * 65,
        ]);

        SalesOrderLine::factory()->for($order, 'salesOrder')->create([
            'product_id' => $this->product->id, 'qty' => $cartons, 'unit' => 'Carton', 'unit_price' => 65, 'free_qty' => 0, 'subtotal' => $cartons * 65,
        ]);

        return $order;
    }

    private function deliveredOrder(int $cartons): SalesOrder
    {
        $order = $this->order($cartons);
        $this->app->make(UpdateSalesOrderStatusService::class)->transition($order, 'delivered');

        return $order->fresh();
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
