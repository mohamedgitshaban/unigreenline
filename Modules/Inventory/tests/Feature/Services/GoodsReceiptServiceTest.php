<?php

namespace Modules\Inventory\Tests\Feature\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\GoodsReceiptService;
use Tests\TestCase;

class GoodsReceiptServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_a_new_batch_when_the_batch_number_is_new(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();

        $batch = $this->service()->receive([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'batch_no' => 'BATCH-NEW',
            'qty_cartons' => 40,
            'cost_per_carton' => 120.50,
            'exp_date' => '2027-12-31',
        ]);

        $this->assertDatabaseHas('inventory_batches', [
            'id' => $batch->id,
            'batch_no' => 'BATCH-NEW',
            'qty_cartons' => 40,
        ]);
    }

    public function test_tops_up_an_existing_batch_with_the_same_batch_number(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();

        $existing = InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])
            ->create(['batch_no' => 'BATCH-001', 'qty_cartons' => 10, 'cost_per_carton' => 100]);

        $batch = $this->service()->receive([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'batch_no' => 'BATCH-001',
            'qty_cartons' => 15,
            'cost_per_carton' => 100,
            'exp_date' => '2027-01-01',
        ]);

        $this->assertSame($existing->id, $batch->id);
        $this->assertSame(25, $batch->qty_cartons);
        $this->assertSame(1, InventoryBatch::query()->where('batch_no', 'BATCH-001')->count());
    }

    public function test_a_different_batch_number_for_the_same_product_and_warehouse_creates_a_separate_row(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->recycle($tenant)->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();

        InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])
            ->create(['batch_no' => 'BATCH-001', 'qty_cartons' => 10, 'exp_date' => '2027-01-01']);

        $this->service()->receive([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'batch_no' => 'BATCH-002',
            'qty_cartons' => 5,
            'cost_per_carton' => 100,
            'exp_date' => '2028-06-01',
        ]);

        $this->assertSame(2, InventoryBatch::query()
            ->where('product_id', $product->id)
            ->where('warehouse_id', $warehouse->id)
            ->count());
    }

    public function test_values_the_warehouse_stock_at_the_batch_cost_not_the_product_cost(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->recycle($tenant)->create(['pack_cost_price' => 0, 'carton_qty' => 3]);
        $warehouse = Warehouse::factory()->recycle($tenant)->create();

        $this->service()->receive([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'batch_no' => 'BATCH-001',
            'qty_cartons' => 10,
            'cost_per_carton' => 100,
            'exp_date' => '2027-01-01',
        ]);

        $this->assertSame('1000.00', $warehouse->fresh()->stock_value);
    }

    public function test_a_receipt_sets_the_product_cost_to_the_cost_of_one_pack(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->recycle($tenant)->create(['pack_cost_price' => 0, 'carton_qty' => 4]);
        $warehouse = Warehouse::factory()->recycle($tenant)->create();

        $this->receiveBatch($tenant, $product, $warehouse, 'BATCH-001', 100.00, '2026-01-10');

        $this->assertSame('25.00', $product->fresh()->pack_cost_price);
    }

    public function test_the_most_recently_received_batch_decides_the_product_cost(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->recycle($tenant)->create(['pack_cost_price' => 0, 'carton_qty' => 1]);
        $warehouse = Warehouse::factory()->recycle($tenant)->create();

        $this->receiveBatch($tenant, $product, $warehouse, 'BATCH-OLD', 137.04, '2026-01-14');
        $this->receiveBatch($tenant, $product, $warehouse, 'BATCH-NEW', 245.82, '2026-08-15');

        $this->assertSame('245.82', $product->fresh()->pack_cost_price);
    }

    public function test_a_batch_received_with_an_older_date_does_not_overwrite_a_newer_cost(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->recycle($tenant)->create(['pack_cost_price' => 0, 'carton_qty' => 1]);
        $warehouse = Warehouse::factory()->recycle($tenant)->create();

        $this->receiveBatch($tenant, $product, $warehouse, 'BATCH-NEW', 245.82, '2026-08-15');
        $this->receiveBatch($tenant, $product, $warehouse, 'BATCH-OLD', 137.04, '2024-06-08');

        $this->assertSame('245.82', $product->fresh()->pack_cost_price);
    }

    public function test_a_free_gift_or_a_zero_cost_receipt_leaves_the_product_cost_alone(): void
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->recycle($tenant)->create(['pack_cost_price' => 12.5, 'carton_qty' => 1]);
        $warehouse = Warehouse::factory()->recycle($tenant)->create();

        $this->receiveBatch($tenant, $product, $warehouse, 'BATCH-GIFT', 0, '2026-02-01', isGift: true);
        $this->receiveBatch($tenant, $product, $warehouse, 'BATCH-ZERO', 0, '2026-03-01');

        $this->assertSame('12.50', $product->fresh()->pack_cost_price);
    }

    private function receiveBatch(Tenant $tenant, Product $product, Warehouse $warehouse, string $batchNo, float $costPerCarton, string $receivedOn, bool $isGift = false): void
    {
        $this->service()->receive([
            'tenant_id' => $tenant->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'batch_no' => $batchNo,
            'qty_cartons' => 10,
            'cost_per_carton' => $costPerCarton,
            'exp_date' => '2028-01-01',
            'rcv_date' => $receivedOn,
            'is_free_gift' => $isGift,
        ]);
    }

    private function service(): GoodsReceiptService
    {
        return $this->app->make(GoodsReceiptService::class);
    }
}
