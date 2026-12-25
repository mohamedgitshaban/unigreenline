<?php

namespace Modules\Inventory\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Support\StockMovementContext;
use Tests\TestCase;

/**
 * The stock ledger is read in the smallest unit: a sale of 25 packs is -25, not "-3 cartons", and what came in and
 * went out of a warehouse is added up in packs, so for every batch the movements add up to what it holds. Cartons are
 * only for showing a quantity.
 */
class StockMovementBaseUnitTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $warehouse;

    private InventoryBatch $batch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->recycle($tenant)->create();
        $admin->assignRole('Administrator');
        Sanctum::actingAs($admin);

        $this->warehouse = Warehouse::factory()->recycle($tenant)->create();
        // A carton of 10 packs, received as 5 cartons: 50 packs.
        $product = Product::factory()->recycle($tenant)->create(['carton_qty' => 10]);
        $this->batch = InventoryBatch::factory()->recycle([$tenant, $product, $this->warehouse])->withQtyCartons(5)->create(['qty_packs' => 0]);

        $this->move('sale', 2, 5);        // 25 packs sold: -3 cartons, +5 loose packs
        $this->move('sale', 1, 5);        // 10 packs sold: -1 carton
        $this->move('sale', 1, 2);        // 3 loose packs sold: no carton moves
        $this->move('sale_return', 1, 5); // 3 packs back: no carton moves
    }

    public function test_every_movement_says_how_many_packs_it_moved(): void
    {
        $movements = $this->movements();

        $this->assertSame([50, -25, -10, -3, 3], $movements->sortBy('occurred_at')->pluck('qty_base')->values()->all());
        $this->assertSame(['in', 'out', 'out', 'out', 'in'], $movements->sortBy('occurred_at')->pluck('direction')->values()->all());
    }

    public function test_what_came_in_and_went_out_is_added_up_in_packs(): void
    {
        $this->getJson("/api/v1/warehouses/{$this->warehouse->id}/movements")
            ->assertOk()
            ->assertJsonPath('summary.total_in', 53)
            ->assertJsonPath('summary.total_out', 38)
            ->assertJsonPath('summary.net', 15);
    }

    public function test_the_movements_of_a_batch_add_up_to_what_it_holds_in_packs(): void
    {
        $held = $this->batch->fresh()->qty_cartons * 10 + $this->batch->fresh()->qty_packs;

        $this->assertSame(15, $held);
        $this->assertSame($held, $this->movements()->sum('qty_base'));
    }

    /**
     * Changes the batch to this many cartons and loose packs, as a sale (or a return) would.
     */
    private function move(string $type, int $cartons, int $packs): void
    {
        $this->travel(1)->minutes();

        StockMovementContext::run(['type' => $type], fn () => $this->batch->update(['qty_cartons' => $cartons, 'qty_packs' => $packs]));
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function movements()
    {
        return collect($this->getJson("/api/v1/warehouses/{$this->warehouse->id}/movements?per_page=50")->assertOk()->json('data'));
    }
}
