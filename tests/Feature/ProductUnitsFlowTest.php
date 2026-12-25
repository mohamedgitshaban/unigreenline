<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductCategory;
use Modules\Inventory\Models\Unit;
use Modules\Inventory\Models\Warehouse;
use Modules\Purchasing\Models\Supplier;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * A product's life from its setup to its sale, driven through the API the way the screens do: the product is
 * created and edited with one unit (single-unit) or several (multi-unit), bought from a supplier in any of its
 * units, received into a warehouse, and sold from that warehouse in any of its units.
 *
 * Every product here is priced 5 per smallest unit and costs 3, with no tax, so a sale line's price is 5 × the
 * number of smallest units in the unit sold.
 */
class ProductUnitsFlowTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Supplier $supplier;

    private Customer $customer;

    private Unit $bottle;

    private Unit $packet;

    private Unit $package;

    private Unit $carton;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->supplier = Supplier::factory()->recycle($this->tenant)->create();
        $this->customer = Customer::factory()->recycle($this->tenant)->create();
        $this->bottle = Unit::factory()->recycle($this->tenant)->create(['name' => 'Bottle']);
        $this->packet = Unit::factory()->recycle($this->tenant)->create(['name' => 'Packet']);
        $this->package = Unit::factory()->recycle($this->tenant)->create(['name' => 'Package']);
        $this->carton = Unit::factory()->recycle($this->tenant)->create(['name' => 'Carton']);

        $admin = User::factory()->recycle($this->tenant)->create();
        $admin->assignRole('Administrator');
        Sanctum::actingAs($admin);
    }

    public function test_a_single_unit_product_is_created_bought_and_sold_in_its_one_unit(): void
    {
        $productId = $this->createProduct([['unit_id' => $this->bottle->id]]);

        $this->getJson("/api/v1/products/{$productId}/units")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Bottle')
            ->assertJsonPath('meta.multi_unit', false);

        $this->buy($productId, $this->bottle, qty: 100, batchNo: 'B-1');

        $batch = $this->theBatch($productId);
        $this->assertSame([100, 0], [$batch->qty_cartons, $batch->qty_packs]);

        $this->sell($productId, $this->bottle, qty: 40, price: 5);

        $batch->refresh();
        $this->assertSame([60, 0], [$batch->qty_cartons, $batch->qty_packs]);
    }

    public function test_a_multi_unit_product_is_bought_in_packets_with_loose_ones_and_sold_in_packages_and_packets(): void
    {
        $productId = $this->createProduct($this->ladder());

        $this->getJson("/api/v1/products/{$productId}/units")
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.multi_unit', true)
            ->assertJsonPath('meta.carton_qty', 30);

        // 45 packets = 1 carton of 30 and 15 loose packets.
        $this->buy($productId, $this->packet, qty: 45, batchNo: 'M-1');
        $batch = $this->theBatch($productId);
        $this->assertSame([1, 15], [$batch->qty_cartons, $batch->qty_packs]);

        // One package of 10 packets, then 5 loose packets: 45 - 10 - 5 = 30 packets left, still one carton's worth.
        $this->sell($productId, $this->package, qty: 1, price: 50);
        $this->sell($productId, $this->packet, qty: 5, price: 5);

        $batch->refresh();
        $this->assertSame(30, $batch->totalPacks(30));
    }

    public function test_a_product_that_has_no_units_set_up_yet_is_sold_by_its_pack_unit(): void
    {
        $product = Product::factory()->recycle($this->tenant)->create([
            'pack_unit_id' => $this->bottle->id, 'carton_qty' => 1, 'pack_selling_price' => 5, 'tax_pct' => 0,
        ]);
        $batch = InventoryBatch::factory()->recycle([$this->tenant, $product, $this->warehouse])->withQtyCartons(50)->create();

        $this->getJson("/api/v1/products/{$product->id}/units")->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Bottle');
        $this->sell($product->id, $this->bottle, qty: 10, price: 5);

        $this->assertSame(40, $batch->fresh()->qty_cartons);
    }

    public function test_a_sale_larger_than_the_stock_in_the_warehouse_is_refused_and_takes_nothing(): void
    {
        $productId = $this->createProduct($this->ladder());
        $this->buy($productId, $this->packet, qty: 45, batchNo: 'M-1');

        $this->postJson('/api/v1/sales-orders', $this->orderPayload($productId, $this->packet, qty: 46, price: 5))->assertUnprocessable();

        $this->assertDatabaseCount('sales_orders', 0);
        $this->assertSame(45, $this->theBatch($productId)->totalPacks(30));
    }

    public function test_a_sale_in_a_unit_the_product_is_not_packed_in_is_refused(): void
    {
        $productId = $this->createProduct([['unit_id' => $this->bottle->id]]);
        $this->buy($productId, $this->bottle, qty: 10, batchNo: 'B-1');

        $this->postJson('/api/v1/sales-orders', $this->orderPayload($productId, $this->carton, qty: 1, price: 5))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lines.0.unit_id');

        $this->assertDatabaseCount('sales_orders', 0);
    }

    public function test_a_single_unit_product_that_gains_a_larger_unit_keeps_its_stock_and_can_be_sold_in_the_new_unit(): void
    {
        $productId = $this->createProduct([['unit_id' => $this->packet->id]]);
        $this->buy($productId, $this->packet, qty: 100, batchNo: 'S-1');

        $this->putJson("/api/v1/products/{$productId}", ['units' => [['unit_id' => $this->carton->id], ['unit_id' => $this->packet->id, 'contains' => 30]]])
            ->assertOk()
            ->assertJsonPath('data.carton_qty', 30)
            ->assertJsonCount(2, 'data.units');

        $batch = $this->theBatch($productId);
        $this->assertSame([3, 10], [$batch->qty_cartons, $batch->qty_packs]);
        $this->getJson("/api/v1/products/{$productId}/units")->assertJsonCount(2, 'data')->assertJsonPath('meta.multi_unit', true);

        // Bought and sold in the new unit: 2 cartons in, 1 carton out.
        $this->buy($productId, $this->carton, qty: 2, batchNo: 'S-2');
        $this->sell($productId, $this->carton, qty: 1, price: 150);

        $this->assertSame(100 + 60 - 30, (int) InventoryBatch::query()->where('product_id', $productId)->get()->sum(fn (InventoryBatch $b) => $b->totalPacks(30)));
    }

    public function test_a_multi_unit_product_that_drops_to_one_unit_keeps_its_stock_as_single_units(): void
    {
        $productId = $this->createProduct($this->ladder());
        $this->buy($productId, $this->packet, qty: 100, batchNo: 'M-1');
        $this->assertSame([3, 10], [$this->theBatch($productId)->qty_cartons, $this->theBatch($productId)->qty_packs]);

        $this->putJson("/api/v1/products/{$productId}", ['units' => [['unit_id' => $this->packet->id]]])
            ->assertOk()
            ->assertJsonPath('data.carton_qty', 1);

        $batch = $this->theBatch($productId);
        $this->assertSame([100, 0], [$batch->qty_cartons, $batch->qty_packs]);
        $this->getJson("/api/v1/products/{$productId}/units")->assertJsonCount(1, 'data')->assertJsonPath('meta.multi_unit', false);
    }

    public function test_adding_a_middle_unit_to_a_product_leaves_its_stock_untouched(): void
    {
        $productId = $this->createProduct([['unit_id' => $this->carton->id], ['unit_id' => $this->packet->id, 'contains' => 30]]);
        $this->buy($productId, $this->packet, qty: 100, batchNo: 'M-1');

        $this->putJson("/api/v1/products/{$productId}", ['units' => $this->ladder()])->assertOk()->assertJsonCount(3, 'data.units');

        $batch = $this->theBatch($productId);
        $this->assertSame([3, 10], [$batch->qty_cartons, $batch->qty_packs]);
    }

    public function test_the_units_cannot_change_the_carton_size_while_a_purchase_order_waits_to_be_received(): void
    {
        $productId = $this->createProduct([['unit_id' => $this->packet->id]]);
        $this->postJson('/api/v1/purchase-orders', $this->purchasePayload($productId, $this->packet, qty: 50))->assertCreated();

        $this->putJson("/api/v1/products/{$productId}", ['units' => [['unit_id' => $this->carton->id], ['unit_id' => $this->packet->id, 'contains' => 30]]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('units');

        $this->getJson("/api/v1/products/{$productId}")->assertJsonPath('data.carton_qty', 1)->assertJsonCount(1, 'data.units');
    }

    public function test_a_sale_that_names_no_warehouse_is_taken_from_the_warehouse_that_holds_the_stock(): void
    {
        $empty = Warehouse::factory()->recycle($this->tenant)->create(['name' => 'Empty depot']);
        $productId = $this->createProduct($this->ladder());
        $this->buy($productId, $this->carton, qty: 2, batchNo: 'M-1');

        $order = $this->postJson('/api/v1/sales-orders', $this->orderPayload($productId, $this->packet, qty: 10, price: 5, warehouseId: null))
            ->assertCreated()
            ->json('data');

        $this->assertSame($this->warehouse->id, $order['warehouse']['id']);
        $this->assertNotSame($empty->id, $order['warehouse']['id']);
    }

    public function test_a_sale_that_names_a_warehouse_draws_only_from_that_warehouse(): void
    {
        $other = Warehouse::factory()->recycle($this->tenant)->create(['name' => 'Other depot']);
        $productId = $this->createProduct($this->ladder());
        $this->buy($productId, $this->carton, qty: 2, batchNo: 'M-1');

        $this->postJson('/api/v1/sales-orders', $this->orderPayload($productId, $this->packet, qty: 10, price: 5, warehouseId: $other->id))
            ->assertUnprocessable();

        $this->assertDatabaseCount('sales_orders', 0);
    }

    /**
     * @return array<int, array{unit_id: string, contains?: int}>
     */
    private function ladder(): array
    {
        return [
            ['unit_id' => $this->carton->id],
            ['unit_id' => $this->package->id, 'contains' => 3],
            ['unit_id' => $this->packet->id, 'contains' => 10],
        ];
    }

    /**
     * @param  array<int, array{unit_id: string, contains?: int}>  $units
     */
    private function createProduct(array $units): string
    {
        return $this->postJson('/api/v1/products', [
            'category_id' => ProductCategory::factory()->recycle($this->tenant)->create()->id,
            'name' => 'Product '.fake()->unique()->numerify('####'),
            'pack_cost_price' => 3,
            'pack_selling_price' => 5,
            'tax_pct' => 0,
            'units' => $units,
        ])->assertCreated()->json('data.id');
    }

    /**
     * @return array<string, mixed>
     */
    private function purchasePayload(string $productId, Unit $unit, int $qty): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'warehouse_id' => $this->warehouse->id,
            'lines' => [['product_id' => $productId, 'unit_id' => $unit->id, 'qty' => $qty, 'cost_per_unit' => 3]],
        ];
    }

    /**
     * Orders and receives a purchase into the main warehouse, as one batch.
     */
    private function buy(string $productId, Unit $unit, int $qty, string $batchNo): void
    {
        $orderId = $this->postJson('/api/v1/purchase-orders', $this->purchasePayload($productId, $unit, $qty))->assertCreated()->json('data.id');
        $lineId = $this->getJson("/api/v1/purchase-orders/{$orderId}/lines")->assertOk()->json('data.0.id');

        $this->postJson("/api/v1/purchase-orders/{$orderId}/receive", [
            'receipts' => [['line_id' => $lineId, 'batch_no' => $batchNo, 'exp_date' => now()->addYears(2)->toDateString()]],
        ])->assertOk()->assertJsonPath('data.status', 'received');
    }

    /**
     * Orders from the main warehouse and delivers it on the spot, which is when the stock leaves.
     */
    private function sell(string $productId, Unit $unit, int $qty, float $price): void
    {
        $this->postJson('/api/v1/sales-orders/deliver', $this->orderPayload($productId, $unit, $qty, $price))->assertCreated();
    }

    /**
     * @return array<string, mixed>
     */
    private function orderPayload(string $productId, Unit $unit, int $qty, float $price, ?string $warehouseId = 'main'): array
    {
        return [
            'customer_id' => $this->customer->id,
            'order_date' => now()->toDateString(),
            'payment_method_id' => $this->paymentMethodId($this->tenant),
            'warehouse_id' => $warehouseId === 'main' ? $this->warehouse->id : $warehouseId,
            'lines' => [['product_id' => $productId, 'unit_id' => $unit->id, 'qty' => $qty, 'unit_price' => $price]],
        ];
    }

    private function theBatch(string $productId): InventoryBatch
    {
        return InventoryBatch::query()->where('product_id', $productId)->sole();
    }
}
