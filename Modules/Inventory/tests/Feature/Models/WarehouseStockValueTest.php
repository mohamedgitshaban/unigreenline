<?php

namespace Modules\Inventory\Tests\Feature\Models;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Tests\TestCase;

class WarehouseStockValueTest extends TestCase
{
    use RefreshDatabase;

    public function test_loose_packs_are_valued_at_their_share_of_the_carton_cost(): void
    {
        $tenant = Tenant::factory()->create();
        $warehouse = Warehouse::factory()->recycle($tenant)->create();
        $product = Product::factory()->recycle($tenant)->create(['carton_qty' => 10]);

        // 9 cartons at 480 and 5 loose packs at 48 each, and a free-gift batch that costs nothing.
        InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])->create(['batch_no' => 'PAID', 'qty_cartons' => 9, 'qty_packs' => 5, 'cost_per_carton' => '480.00']);
        InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])->create(['batch_no' => 'GIFT', 'qty_cartons' => 3, 'qty_packs' => 0, 'cost_per_carton' => '0.00', 'is_free_gift' => true]);

        $warehouse->recalculateStockValue();

        $this->assertSame('4560.00', $warehouse->fresh()->stock_value);
    }
}
