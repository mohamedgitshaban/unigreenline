<?php

namespace Modules\Inventory\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Support\BatchQuantity;
use Modules\Inventory\Support\StockMovementContext;

/**
 * Writes a product's packaging ladder. It is stored smallest unit
 * first, each larger unit saying how many of the previous one it holds —
 * "Packet; Package contains 10; Carton contains 3" — and base quantities are
 * derived by multiplying up (1, 10, 30). The smallest unit is the product's pack unit
 * and the largest is its stock unit, so the product's carton size is the largest base quantity.
 * A product packed in one unit has just that unit, and cartons of one.
 *
 * The API reads and shows the ladder the other way round, largest unit first (see `fromLargestFirst()`).
 *
 * Changing the ladder may change the carton size. Stock already on the shelf is then counted again in the new
 * size — the packs on hand never change, only how they split into cartons and loose packs (100 single packets
 * become 3 cartons of 30 and 10 loose packets) — and each batch's cost per carton follows the carton's new size.
 * That cannot be done for documents that are still counting in the old carton, so the change waits while the
 * product has reserved stock or a purchase order that has not been received.
 */
class ProductUnitService
{
    /**
     * @param  array<int, array{unit_id: string, contains?: ?int}>  $levels
     *
     * @throws ValidationException When the carton size changes while stock is reserved or a purchase order is open.
     */
    public function sync(Product $product, array $levels): void
    {
        DB::transaction(function () use ($product, $levels) {
            $previousCartonQty = $product->carton_qty;
            $newCartonQty = $this->cartonQty($levels);
            $hadLadder = $product->units->isNotEmpty();
            $recountedWarehouses = ! $hadLadder || $previousCartonQty === $newCartonQty ? [] : $this->recountStock($product, $previousCartonQty, $newCartonQty);

            $product->units()->delete();

            $base = 1;

            foreach (array_values($levels) as $position => $level) {
                $base = $position === 0 ? 1 : $base * $level['contains'];

                $product->units()->create([
                    'unit_id' => $level['unit_id'],
                    'position' => $position,
                    'contains' => $position === 0 ? null : $level['contains'],
                    'base_qty' => $base,
                ]);
            }

            $product->unsetRelation('units');

            Warehouse::query()->whereIn('id', $recountedWarehouses)->get()->each->recalculateStockValue();
        });
    }

    /**
     * Turns a ladder as the API sends it into the order `sync()` stores. The API lists the largest unit first and each
     * smaller unit says how many of it the unit above holds ("Carton; Packet contains 12": a carton holds 12 packets),
     * while the stored ladder lists the smallest first and each larger unit says how many of the previous one it holds.
     *
     * @param  array<int, array{unit_id: string, contains?: ?int}>  $levels  Largest unit first.
     * @return array<int, array{unit_id: string, contains: ?int}> Smallest unit first.
     */
    public function fromLargestFirst(array $levels): array
    {
        $levels = array_values($levels);
        $smallest = count($levels) - 1;
        $stored = [];

        for ($index = $smallest; $index >= 0; $index--) {
            $stored[] = [
                'unit_id' => $levels[$index]['unit_id'],
                'contains' => $index === $smallest ? null : $levels[$index + 1]['contains'],
            ];
        }

        return $stored;
    }

    /**
     * Base units in the largest unit — the stock unit's size.
     *
     * @param  array<int, array{unit_id: string, contains?: ?int}>  $levels
     */
    public function cartonQty(array $levels): int
    {
        return array_reduce(array_slice(array_values($levels), 1), fn (int $base, array $level) => $base * $level['contains'], 1);
    }

    /**
     * Counts every batch of the product again in the new carton size and returns the warehouses whose stock it touched.
     *
     * @return array<int, string>
     */
    private function recountStock(Product $product, int $from, int $to): array
    {
        $this->refuseWhileDocumentsAreOpen($product);

        $batches = InventoryBatch::query()->where('product_id', $product->id)->lockForUpdate()->get();

        StockMovementContext::run(['type' => 'unit_change', 'reference_type' => 'product', 'reference_id' => $product->id], function () use ($batches, $from, $to) {
            foreach ($batches as $batch) {
                $counted = BatchQuantity::split(BatchQuantity::total((int) $batch->qty_cartons, (int) $batch->qty_packs, $from), $to);

                $batch->update([
                    'qty_cartons' => $counted['cartons'],
                    'qty_packs' => $counted['packs'],
                    'cost_per_carton' => round((float) $batch->cost_per_carton * $to / $from, 2),
                ]);
            }
        });

        return $batches->pluck('warehouse_id')->unique()->values()->all();
    }

    /**
     * @throws ValidationException
     */
    private function refuseWhileDocumentsAreOpen(Product $product): void
    {
        $hasReservedStock = InventoryBatch::query()->where('product_id', $product->id)->where('reserved_cartons', '>', 0)->exists();

        $awaitsReceipt = DB::table('purchase_order_lines')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.po_id')
            ->where('purchase_order_lines.product_id', $product->id)
            ->where('purchase_orders.stock_added', false)
            ->where('purchase_orders.status', '!=', 'cancelled')
            ->exists();

        if ($hasReservedStock || $awaitsReceipt) {
            throw ValidationException::withMessages(['units' => __('inventory.errors.units_locked_by_open_documents')]);
        }
    }
}
