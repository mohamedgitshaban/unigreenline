<?php

namespace Modules\Inventory\Tests\Feature\Services;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Exceptions\InsufficientStockException;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Unit;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\FefoStockService;
use Tests\TestCase;

/**
 * Sales take stock in packs, the product's smallest unit, so a sale of 250 packs from cartons of 200 takes exactly
 * 250 packs instead of two whole cartons. A line without `packs_needed` still takes whole cartons.
 */
class PackStockDeductionTest extends TestCase
{
    use RefreshDatabase;

    private const CARTON_QTY = 200;

    public function test_selling_250_packs_from_240_cartons_leaves_238_cartons_and_150_loose_packs(): void
    {
        [$tenant, $product, $warehouse, $shekara] = $this->arrange();
        $batch = $this->batch($tenant, $product, $warehouse, cartons: 240, packs: 0, cost: 400);

        $taken = $this->service()->deduct([$this->packLine($product, $warehouse, 250, ['id' => $shekara->id, 'base' => 1])]);

        $this->assertSame(238, $batch->fresh()->qty_cartons);
        $this->assertSame(150, $batch->fresh()->qty_packs);
        $this->assertSame(250, $taken[0]['packs_taken']);
        $this->assertSame(1, $taken[0]['cartons_taken']);
        $this->assertEqualsWithDelta(500.0, $taken[0]['cost'], 0.0001);
    }

    public function test_the_sale_is_written_to_the_ledger_in_the_unit_it_was_ordered_in(): void
    {
        [$tenant, $product, $warehouse, $shekara] = $this->arrange();
        $batch = $this->batch($tenant, $product, $warehouse, cartons: 240, packs: 0);

        $this->service()->deduct([$this->packLine($product, $warehouse, 250, ['id' => $shekara->id, 'base' => 1])]);

        $movement = StockMovement::query()->where('batch_id', $batch->id)->where('type', 'sale')->sole();
        $this->assertSame(-2, $movement->qty_cartons);
        $this->assertSame(150, $movement->qty_packs);
        $this->assertSame($shekara->id, $movement->unit_id);
        $this->assertEquals(-250, $movement->unit_qty);
    }

    public function test_a_sale_larger_than_the_first_batch_spills_into_the_next_one_in_expiry_order(): void
    {
        [$tenant, $product, $warehouse, $carton] = $this->arrange();
        $first = $this->batch($tenant, $product, $warehouse, cartons: 0, packs: 100, expiring: '2027-01-01');
        $second = $this->batch($tenant, $product, $warehouse, cartons: 3, packs: 0, expiring: '2028-01-01');

        $taken = $this->service()->deduct([$this->packLine($product, $warehouse, 250, ['id' => $carton->id, 'base' => 10])]);

        $this->assertTrue($first->fresh()->isEmpty());
        $this->assertSame(2, $second->fresh()->qty_cartons);
        $this->assertSame(50, $second->fresh()->qty_packs);
        $this->assertSame([100, 150], array_column($taken, 'packs_taken'));
        $this->assertEquals(-10, StockMovement::query()->where('batch_id', $first->id)->where('type', 'sale')->sole()->unit_qty);
        $this->assertEquals(-15, StockMovement::query()->where('batch_id', $second->id)->where('type', 'sale')->sole()->unit_qty);
    }

    public function test_reserved_cartons_are_not_available_but_loose_packs_are(): void
    {
        [$tenant, $product, $warehouse] = $this->arrange();
        $this->batch($tenant, $product, $warehouse, cartons: 5, packs: 30, reserved: 5);

        $this->assertSame(30, $this->service()->availablePacks($product->id, $warehouse->id));

        $shortfalls = $this->service()->checkAvailability([$this->packLine($product, $warehouse, 31)]);

        $this->assertSame(
            [['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'gift' => false, 'needed' => 31, 'available' => 30, 'unit' => 'pack']],
            $shortfalls,
        );
    }

    public function test_an_order_for_more_packs_than_exist_throws_and_takes_nothing(): void
    {
        [$tenant, $product, $warehouse] = $this->arrange();
        $batch = $this->batch($tenant, $product, $warehouse, cartons: 1, packs: 10);

        try {
            $this->service()->deduct([$this->packLine($product, $warehouse, 211)]);
            $this->fail('Expected InsufficientStockException.');
        } catch (InsufficientStockException $e) {
            $this->assertSame(211, $e->shortfalls[0]['needed']);
            $this->assertSame(210, $e->shortfalls[0]['available']);
        }

        $this->assertSame(1, $batch->fresh()->qty_cartons);
        $this->assertSame(10, $batch->fresh()->qty_packs);
    }

    public function test_a_regular_line_never_draws_on_free_gift_stock(): void
    {
        [$tenant, $product, $warehouse] = $this->arrange();
        $gift = $this->batch($tenant, $product, $warehouse, cartons: 10, packs: 0, gift: true);
        $regular = $this->batch($tenant, $product, $warehouse, cartons: 0, packs: 5);

        $this->service()->deduct([$this->packLine($product, $warehouse, 5)]);

        $this->assertTrue($regular->fresh()->isEmpty());
        $this->assertSame(10, $gift->fresh()->qty_cartons);
        $this->assertCount(1, $this->service()->checkAvailability([$this->packLine($product, $warehouse, 1)]));
    }

    public function test_a_line_without_packs_needed_still_takes_whole_cartons(): void
    {
        [$tenant, $product, $warehouse] = $this->arrange();
        $batch = $this->batch($tenant, $product, $warehouse, cartons: 240, packs: 0, cost: 400);

        $taken = $this->service()->deduct([['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'cartons_needed' => 2]]);

        $this->assertSame(238, $batch->fresh()->qty_cartons);
        $this->assertSame(0, $batch->fresh()->qty_packs);
        $this->assertSame(2, $taken[0]['cartons_taken']);
        $this->assertSame(400, $taken[0]['packs_taken']);
        $this->assertEqualsWithDelta(800.0, $taken[0]['cost'], 0.0001);
        $this->assertNull(StockMovement::query()->where('batch_id', $batch->id)->where('type', 'sale')->sole()->unit_qty);
    }

    public function test_a_pack_line_with_no_unit_records_no_unit_on_the_movement(): void
    {
        [$tenant, $product, $warehouse] = $this->arrange();
        $batch = $this->batch($tenant, $product, $warehouse, cartons: 10, packs: 0);

        $this->service()->deduct([$this->packLine($product, $warehouse, 3, null)]);

        $movement = StockMovement::query()->where('batch_id', $batch->id)->where('type', 'sale')->sole();
        $this->assertNull($movement->unit_id);
        $this->assertNull($movement->unit_qty);
        $this->assertSame(197, $batch->fresh()->qty_packs);
    }

    public function test_a_cartons_only_line_for_the_same_product_is_counted_in_packs_with_a_pack_line(): void
    {
        [$tenant, $product, $warehouse] = $this->arrange();
        $this->batch($tenant, $product, $warehouse, cartons: 1, packs: 49);

        $shortfalls = $this->service()->checkAvailability([
            ['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'cartons_needed' => 1],
            $this->packLine($product, $warehouse, 50),
        ]);

        $this->assertSame(250, $shortfalls[0]['needed']);
        $this->assertSame(249, $shortfalls[0]['available']);
        $this->assertSame('pack', $shortfalls[0]['unit']);
    }

    public function test_suggested_warehouse_counts_loose_packs_when_asked_in_packs(): void
    {
        [$tenant, $product, $first] = $this->arrange();
        $second = Warehouse::factory()->recycle($tenant)->create(['status' => 'active']);
        $first->update(['status' => 'active']);
        $this->batch($tenant, $product, $first, cartons: 0, packs: 100);
        $this->batch($tenant, $product, $second, cartons: 1, packs: 0);

        $this->assertSame($second->id, $this->service()->suggestWarehouse($tenant->id, $product->id, 1, packsNeeded: 150));
        $this->assertSame(
            collect([$first->id, $second->id])->sort()->first(),
            $this->service()->suggestWarehouse($tenant->id, $product->id, 1, packsNeeded: 100),
        );
    }

    /**
     * @return array{0: Tenant, 1: Product, 2: Warehouse, 3: Unit}
     */
    private function arrange(): array
    {
        $tenant = Tenant::factory()->create();
        $product = Product::factory()->recycle($tenant)->create(['carton_qty' => self::CARTON_QTY]);
        $warehouse = Warehouse::factory()->recycle($tenant)->create();
        $unit = Unit::factory()->recycle($tenant)->create();

        return [$tenant, $product, $warehouse, $unit];
    }

    private function batch(Tenant $tenant, Product $product, Warehouse $warehouse, int $cartons, int $packs, float $cost = 100, ?string $expiring = null, int $reserved = 0, bool $gift = false): InventoryBatch
    {
        $factory = InventoryBatch::factory()->recycle([$tenant, $product, $warehouse])->withQtyCartons($cartons);

        return $factory->create(array_filter([
            'qty_packs' => $packs,
            'reserved_cartons' => $reserved,
            'cost_per_carton' => $cost,
            'is_free_gift' => $gift,
            'exp_date' => $expiring,
        ], fn ($value) => $value !== null));
    }

    /**
     * @param  array{id: ?string, base: int}|null  $unit
     * @return array<string, mixed>
     */
    private function packLine(Product $product, Warehouse $warehouse, int $packs, ?array $unit = null): array
    {
        return [
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'cartons_needed' => (int) ceil($packs / self::CARTON_QTY),
            'packs_needed' => $packs,
            'unit' => $unit,
        ];
    }

    private function service(): FefoStockService
    {
        return $this->app->make(FefoStockService::class);
    }
}
