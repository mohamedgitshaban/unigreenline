<?php

namespace Modules\Inventory\Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Tests\TestCase;

class ValueStockAtBatchCostMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_product_without_a_cost_takes_the_cost_of_its_most_recent_batch_and_the_warehouse_is_revalued(): void
    {
        $tenant = Tenant::factory()->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create(['stock_value' => 0]);
        $unpriced = Product::factory()->recycle($tenant)->create(['pack_cost_price' => 0, 'carton_qty' => 1]);
        $priced = Product::factory()->recycle($tenant)->create(['pack_cost_price' => 50, 'carton_qty' => 1]);

        InventoryBatch::factory()->recycle([$tenant, $unpriced, $warehouse])->receivedOn('2025-01-01')->create(['qty_cartons' => 4, 'cost_per_carton' => 100]);
        InventoryBatch::factory()->recycle([$tenant, $unpriced, $warehouse])->receivedOn('2026-01-01')->create(['qty_cartons' => 6, 'cost_per_carton' => 120]);
        InventoryBatch::factory()->recycle([$tenant, $priced, $warehouse])->receivedOn('2026-06-01')->create(['qty_cartons' => 2, 'cost_per_carton' => 80]);

        $this->migration()->up();

        $this->assertSame('120.00', $unpriced->fresh()->pack_cost_price);
        $this->assertSame('50.00', $priced->fresh()->pack_cost_price);
        $this->assertSame('1280.00', $warehouse->fresh()->stock_value);
    }

    private function migration(): object
    {
        return require base_path('Modules/Inventory/database/migrations/2026_12_17_090000_value_stock_at_batch_cost.php');
    }
}
