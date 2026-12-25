<?php

namespace Modules\Inventory\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Tests\TestCase;

class ReconcileBatchBalancesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_batch_that_matches_its_movements_is_not_listed_and_one_that_does_not_is_listed_but_left_as_it_is(): void
    {
        $tenant = Tenant::factory()->create(['slug' => 'acme']);
        $product = Product::factory()->recycle($tenant)->create(['carton_qty' => 10, 'name' => 'Amoxicillin']);
        $warehouse = Warehouse::factory()->recycle($tenant)->create();
        $matching = InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])->create(['batch_no' => 'GOOD', 'qty_cartons' => 5, 'qty_packs' => 3]);
        $drifted = InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])->create(['batch_no' => 'DRIFT', 'qty_cartons' => 9, 'qty_packs' => 0]);

        // 5 loose packs gone from the balance without a movement.
        DB::table('inventory_batches')->where('id', $drifted->id)->update(['qty_cartons' => 8, 'qty_packs' => 5]);

        $this->artisan('inventory:reconcile-batches')
            ->expectsOutputToContain('DRIFT')
            ->doesntExpectOutputToContain('GOOD')
            ->expectsOutputToContain('Nothing was changed')
            ->assertExitCode(0);

        $this->assertSame([8, 5], [$drifted->fresh()->qty_cartons, $drifted->fresh()->qty_packs]);
        $this->assertSame([5, 3], [$matching->fresh()->qty_cartons, $matching->fresh()->qty_packs]);
    }

    public function test_when_everything_matches_it_says_so(): void
    {
        $tenant = Tenant::factory()->create();
        InventoryBatch::factory()->recycle($tenant)->create(['qty_cartons' => 4]);

        $this->artisan('inventory:reconcile-batches')->expectsOutputToContain('Every batch matches')->assertExitCode(0);
    }
}
