<?php

namespace Modules\Inventory\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Unit;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Support\StockMovementContext;
use Tests\TestCase;

/**
 * The stock ledger keeps what a batch lost in whole cartons and in loose packs, and the unit an order was placed in,
 * so a movement reads "250 Shekara" instead of a rounded carton count.
 */
class StockMovementUnitTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Warehouse $warehouse;

    private Product $product;

    private Unit $shekara;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $admin = User::factory()->recycle($this->tenant)->create();
        $admin->assignRole('Administrator');
        $this->warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $this->product = Product::factory()->recycle($this->tenant)->create(['carton_qty' => 200]);
        $this->shekara = Unit::factory()->recycle($this->tenant)->create(['name' => 'Shekara']);
        Sanctum::actingAs($admin);
    }

    public function test_a_change_in_cartons_and_loose_packs_writes_one_movement_with_both_deltas_and_the_unit(): void
    {
        $batch = $this->batch(cartons: 240, packs: 0);

        StockMovementContext::run(
            ['type' => 'sale', 'unit_id' => $this->shekara->id, 'unit_qty' => -250.0],
            fn () => $batch->update(['qty_cartons' => 238, 'qty_packs' => 150]),
        );

        $movement = StockMovement::query()->where('batch_id', $batch->id)->where('type', 'sale')->sole();

        $this->assertSame(-2, $movement->qty_cartons);
        $this->assertSame(150, $movement->qty_packs);
        $this->assertSame($this->shekara->id, $movement->unit_id);
        $this->assertEquals(-250, $movement->unit_qty);
    }

    public function test_a_change_in_loose_packs_alone_is_an_outgoing_movement_with_no_carton_change(): void
    {
        $batch = $this->batch(cartons: 0, packs: 150);

        StockMovementContext::run(
            ['type' => 'sale'],
            fn () => $batch->update(['qty_packs' => 100]),
        );

        $movement = StockMovement::query()->where('batch_id', $batch->id)->where('type', 'sale')->sole();

        $this->assertSame(0, $movement->qty_cartons);
        $this->assertSame(-50, $movement->qty_packs);
        $this->assertSame('out', $movement->direction());
    }

    public function test_a_batch_received_with_loose_packs_records_them_as_incoming(): void
    {
        $batch = $this->batch(cartons: 0, packs: 150);

        $movement = StockMovement::query()->where('batch_id', $batch->id)->sole();

        $this->assertSame(0, $movement->qty_cartons);
        $this->assertSame(150, $movement->qty_packs);
        $this->assertSame('in', $movement->direction());
    }

    public function test_the_movements_list_shows_the_unit_the_stock_left_in(): void
    {
        $batch = $this->batch(cartons: 240, packs: 0);

        StockMovementContext::run(
            ['type' => 'sale', 'unit_id' => $this->shekara->id, 'unit_qty' => -250.0],
            fn () => $batch->update(['qty_cartons' => 238, 'qty_packs' => 150]),
        );

        $row = $this->getJson("/api/v1/warehouses/{$this->warehouse->id}/movements?type=sale")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json('data.0');

        $this->assertSame(['id' => $this->shekara->id, 'name' => 'Shekara'], $row['unit']);
        $this->assertEquals(-250, $row['unit_qty']);
        $this->assertSame(150, $row['qty_packs']);
        $this->assertSame(-2, $row['qty_cartons']);
        $this->assertSame('out', $row['direction']);
    }

    public function test_a_pack_movement_without_a_named_unit_is_shown_in_packs(): void
    {
        $batch = $this->batch(cartons: 10, packs: 0);

        StockMovementContext::run(
            ['type' => 'sale', 'unit_qty' => -3.0],
            fn () => $batch->update(['qty_cartons' => 9, 'qty_packs' => 197]),
        );

        $row = $this->getJson("/api/v1/warehouses/{$this->warehouse->id}/movements?type=sale")->assertOk()->json('data.0');

        $this->assertSame(['id' => null, 'name' => 'Pack'], $row['unit']);
        $this->assertEquals(-3, $row['unit_qty']);
    }

    public function test_a_whole_carton_movement_has_no_unit(): void
    {
        $batch = $this->batch(cartons: 10, packs: 0);

        StockMovementContext::run(['type' => 'transfer_out'], fn () => $batch->update(['qty_cartons' => 7]));

        $row = $this->getJson("/api/v1/warehouses/{$this->warehouse->id}/movements?type=transfer_out")->assertOk()->json('data.0');

        $this->assertNull($row['unit']);
        $this->assertNull($row['unit_qty']);
        $this->assertSame(-3, $row['qty_cartons']);
        $this->assertSame(0, $row['qty_packs']);
    }

    public function test_the_direction_filter_finds_a_movement_that_only_changed_loose_packs(): void
    {
        $batch = $this->batch(cartons: 0, packs: 150);

        StockMovementContext::run(['type' => 'sale'], fn () => $batch->update(['qty_packs' => 100]));

        $this->getJson("/api/v1/warehouses/{$this->warehouse->id}/movements?direction=out")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.qty_packs', -50);

        $this->getJson("/api/v1/warehouses/{$this->warehouse->id}/movements?direction=in")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.qty_packs', 150);
    }

    private function batch(int $cartons, int $packs): InventoryBatch
    {
        return InventoryBatch::factory()
            ->recycle([$this->tenant, $this->product, $this->warehouse])
            ->withQtyCartons($cartons)
            ->create(['qty_packs' => $packs]);
    }
}
