<?php

namespace Modules\Inventory\Tests\Feature\Models;

use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Modules\Inventory\Models\InventoryBatch;
use Tests\TestCase;

class InventoryBatchPacksTest extends TestCase
{
    use RefreshDatabase;

    private const CARTON_QTY = 200;

    public function test_taking_packs_from_whole_cartons_leaves_loose_packs(): void
    {
        $batch = $this->batch(cartons: 240, packs: 0);

        $batch->applyPackDelta(-250, self::CARTON_QTY);

        $this->assertSame(238, $batch->fresh()->qty_cartons);
        $this->assertSame(150, $batch->fresh()->qty_packs);
    }

    public function test_returning_packs_folds_loose_packs_back_into_a_carton(): void
    {
        $batch = $this->batch(cartons: 238, packs: 150);

        $batch->applyPackDelta(50, self::CARTON_QTY);

        $this->assertSame(239, $batch->fresh()->qty_cartons);
        $this->assertSame(0, $batch->fresh()->qty_packs);
    }

    public function test_taking_more_than_the_batch_holds_throws_and_changes_nothing(): void
    {
        $batch = $this->batch(cartons: 0, packs: 0);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not hold enough free packs');

        try {
            $batch->applyPackDelta(-1, self::CARTON_QTY);
        } finally {
            $this->assertSame(0, $batch->fresh()->qty_cartons);
        }
    }

    public function test_reserved_cartons_cannot_be_taken_as_packs(): void
    {
        $batch = $this->batch(cartons: 5, packs: 30, reserved: 5);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not hold enough free packs');

        $batch->applyPackDelta(-31, self::CARTON_QTY);
    }

    public function test_free_packs_exclude_reserved_cartons_but_keep_loose_packs(): void
    {
        $batch = $this->batch(cartons: 5, packs: 30, reserved: 5);

        $this->assertSame(30, $batch->freePacks(self::CARTON_QTY));
        $this->assertSame(1030, $this->batch(cartons: 5, packs: 30, reserved: 0)->freePacks(self::CARTON_QTY));
    }

    public function test_a_batch_holding_only_loose_packs_is_in_stock_and_not_empty(): void
    {
        $loose = $this->batch(cartons: 0, packs: 150);
        $empty = $this->batch(cartons: 0, packs: 0);

        $this->assertFalse($loose->isEmpty());
        $this->assertTrue($empty->isEmpty());
        $this->assertTrue(InventoryBatch::query()->inStock()->whereKey($loose->id)->exists());
        $this->assertFalse(InventoryBatch::query()->inStock()->whereKey($empty->id)->exists());
    }

    private function batch(int $cartons, int $packs, int $reserved = 0): InventoryBatch
    {
        return InventoryBatch::factory()->withQtyCartons($cartons)->create([
            'qty_packs' => $packs,
            'reserved_cartons' => $reserved,
        ]);
    }
}
