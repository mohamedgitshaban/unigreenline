<?php

namespace Modules\Inventory\Tests\Feature\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Unit;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\ProductUnitService;
use Modules\Purchasing\Models\PurchaseOrder;
use Tests\TestCase;

/**
 * Changing a product's packaging units changes how big a carton is, so the stock already on the shelf is counted
 * again in the new carton size: the packs on hand stay the same, only the split into cartons and loose packs moves.
 */
class ProductUnitServiceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Unit $packet;

    private Unit $package;

    private Unit $carton;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->packet = Unit::factory()->recycle($this->tenant)->create(['name' => 'Packet']);
        $this->package = Unit::factory()->recycle($this->tenant)->create(['name' => 'Package']);
        $this->carton = Unit::factory()->recycle($this->tenant)->create(['name' => 'Carton']);
    }

    public function test_adding_a_larger_unit_turns_100_single_packets_into_3_cartons_and_10_loose_packets(): void
    {
        $product = $this->productWithUnits([['unit_id' => $this->packet->id]]);
        $warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $batch = $this->batch($product, $warehouse, cartons: 100, packs: 0, cost: 5);

        $this->service()->sync($product, [['unit_id' => $this->packet->id], ['unit_id' => $this->carton->id, 'contains' => 30]]);

        $batch->refresh();
        $this->assertSame(30, $product->fresh()->carton_qty);
        $this->assertSame(3, $batch->qty_cartons);
        $this->assertSame(10, $batch->qty_packs);
        $this->assertSame('150.00', $batch->cost_per_carton);
        $this->assertEqualsWithDelta(500.0, (float) $warehouse->fresh()->stock_value, 0.01);
    }

    public function test_the_change_is_written_to_the_ledger_so_the_movements_still_add_up_to_the_batch(): void
    {
        $product = $this->productWithUnits([['unit_id' => $this->packet->id]]);
        $warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $batch = $this->batch($product, $warehouse, cartons: 100, packs: 0, cost: 5);

        $this->service()->sync($product, [['unit_id' => $this->packet->id], ['unit_id' => $this->carton->id, 'contains' => 30]]);

        $movement = StockMovement::query()->where('batch_id', $batch->id)->where('type', 'unit_change')->sole();
        $this->assertSame(-97, $movement->qty_cartons);
        $this->assertSame(10, $movement->qty_packs);
        $this->assertSame($product->id, $movement->reference_id);
        $this->assertSame(3, (int) StockMovement::query()->where('batch_id', $batch->id)->sum('qty_cartons'));
        $this->assertSame(10, (int) StockMovement::query()->where('batch_id', $batch->id)->sum('qty_packs'));
    }

    public function test_removing_the_larger_unit_turns_cartons_and_loose_packs_back_into_whole_cartons(): void
    {
        $product = $this->productWithUnits([['unit_id' => $this->packet->id], ['unit_id' => $this->carton->id, 'contains' => 30]]);
        $warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $batch = $this->batch($product, $warehouse, cartons: 3, packs: 10, cost: 150);

        $this->service()->sync($product, [['unit_id' => $this->packet->id]]);

        $batch->refresh();
        $this->assertSame(1, $product->fresh()->carton_qty);
        $this->assertSame(100, $batch->qty_cartons);
        $this->assertSame(0, $batch->qty_packs);
        $this->assertSame('5.00', $batch->cost_per_carton);
    }

    public function test_a_new_carton_size_that_does_not_divide_the_stock_evenly_keeps_the_remainder_as_loose_packs(): void
    {
        $product = $this->productWithUnits([['unit_id' => $this->packet->id], ['unit_id' => $this->carton->id, 'contains' => 30]]);
        $warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $batch = $this->batch($product, $warehouse, cartons: 3, packs: 10, cost: 150);

        $this->service()->sync($product, [['unit_id' => $this->packet->id], ['unit_id' => $this->carton->id, 'contains' => 24]]);

        $batch->refresh();
        $this->assertSame(4, $batch->qty_cartons);
        $this->assertSame(4, $batch->qty_packs);
        $this->assertSame('120.00', $batch->cost_per_carton);
    }

    public function test_adding_a_middle_unit_keeps_the_carton_size_and_leaves_stock_alone(): void
    {
        $product = $this->productWithUnits([['unit_id' => $this->packet->id], ['unit_id' => $this->carton->id, 'contains' => 30]]);
        $warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $batch = $this->batch($product, $warehouse, cartons: 3, packs: 10, cost: 150);

        $this->service()->sync($product, [
            ['unit_id' => $this->packet->id],
            ['unit_id' => $this->package->id, 'contains' => 10],
            ['unit_id' => $this->carton->id, 'contains' => 3],
        ]);

        $this->assertSame(30, $product->fresh()->carton_qty);
        $this->assertSame(3, $batch->fresh()->qty_cartons);
        $this->assertSame(10, $batch->fresh()->qty_packs);
        $this->assertSame(0, StockMovement::query()->where('type', 'unit_change')->count());
        $this->assertSame(3, $product->units()->count());
    }

    public function test_a_new_carton_size_is_refused_while_stock_is_reserved(): void
    {
        $product = $this->productWithUnits([['unit_id' => $this->packet->id]]);
        $warehouse = Warehouse::factory()->recycle($this->tenant)->create();
        $batch = $this->batch($product, $warehouse, cartons: 100, packs: 0, cost: 5);
        $batch->forceFill(['reserved_cartons' => 4])->save();

        try {
            $this->service()->sync($product, [['unit_id' => $this->packet->id], ['unit_id' => $this->carton->id, 'contains' => 30]]);
            $this->fail('The unit change should have been refused.');
        } catch (ValidationException $e) {
            $this->assertSame([__('inventory.errors.units_locked_by_open_documents')], $e->errors()['units']);
        }

        $this->assertSame(1, $product->fresh()->carton_qty);
        $this->assertSame(1, $product->units()->count());
        $this->assertSame(100, $batch->fresh()->qty_cartons);
    }

    public function test_a_new_carton_size_is_refused_while_a_purchase_order_waits_to_be_received(): void
    {
        $product = $this->productWithUnits([['unit_id' => $this->packet->id]]);
        $this->purchaseLine($product, ['stock_added' => false, 'status' => 'draft']);

        $this->expectException(ValidationException::class);

        $this->service()->sync($product, [['unit_id' => $this->packet->id], ['unit_id' => $this->carton->id, 'contains' => 30]]);
    }

    public function test_received_and_cancelled_purchase_orders_do_not_hold_back_a_unit_change(): void
    {
        $product = $this->productWithUnits([['unit_id' => $this->packet->id]]);
        $this->purchaseLine($product, ['stock_added' => true, 'status' => 'received']);
        $this->purchaseLine($product, ['stock_added' => false, 'status' => 'cancelled']);

        $this->service()->sync($product, [['unit_id' => $this->packet->id], ['unit_id' => $this->carton->id, 'contains' => 30]]);

        $this->assertSame(30, $product->fresh()->carton_qty);
    }

    private function service(): ProductUnitService
    {
        return app(ProductUnitService::class);
    }

    /**
     * @param  array<int, array{unit_id: string, contains?: int}>  $levels
     */
    private function productWithUnits(array $levels): Product
    {
        $product = Product::factory()->recycle($this->tenant)->create(['pack_unit_id' => $levels[0]['unit_id'], 'carton_qty' => 1]);
        $this->service()->sync($product, $levels);

        return $product->fresh();
    }

    private function batch(Product $product, Warehouse $warehouse, int $cartons, int $packs, float $cost): InventoryBatch
    {
        $batch = InventoryBatch::factory()->recycle($this->tenant)->create([
            'product_id' => $product->id, 'warehouse_id' => $warehouse->id,
            'qty_cartons' => $cartons, 'qty_packs' => $packs, 'cost_per_carton' => $cost,
        ]);
        $warehouse->recalculateStockValue();

        return $batch;
    }

    /**
     * @param  array{stock_added: bool, status: string}  $state
     */
    private function purchaseLine(Product $product, array $state): void
    {
        PurchaseOrder::factory()->recycle($this->tenant)->create($state)
            ->lines()->create(['product_id' => $product->id, 'qty_cartons' => 5, 'cost_per_carton' => 10, 'total' => 50]);
    }
}
