<?php

namespace Modules\Inventory\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\Exceptions\GiftBatchConflictException;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Support\BatchQuantity;

/**
 * Manual goods receipt — POST /inventory/grn (spec §6), for stock that
 * doesn't come from a purchase order. §5.2's PO-receiving flow will call
 * the same storage logic once the Purchasing module exists.
 *
 * The spec's §5.2 wording ("find the most-recently-received existing batch
 * for that product+warehouse") is read here as product+warehouse+batch_no:
 * matching on product+warehouse alone would merge physically distinct
 * batches with different expiry dates into one row, which breaks both FEFO
 * ordering and the table's own unique(tenant_id, batch_no, warehouse_id)
 * constraint. A repeat receipt of the same batch_no tops up that row; a new
 * batch_no always gets its own row.
 */
class GoodsReceiptService
{
    /**
     * @param  array{
     *     tenant_id: string,
     *     product_id: string,
     *     warehouse_id: string,
     *     batch_no: string,
     *     qty_cartons: int,
     *     qty_packs?: int,
     *     cost_per_carton: float,
     *     exp_date: string,
     *     mfg_date?: string|null,
     *     rcv_date?: string|null,
     *     is_free_gift?: bool,
     *     source_po_id?: string|null,
     * }  $data
     */
    public function receive(array $data): InventoryBatch
    {
        return DB::transaction(function () use ($data) {
            $batch = InventoryBatch::query()
                ->where('tenant_id', $data['tenant_id'])
                ->where('product_id', $data['product_id'])
                ->where('warehouse_id', $data['warehouse_id'])
                ->where('batch_no', $data['batch_no'])
                ->lockForUpdate()
                ->first();

            $isGift = (bool) ($data['is_free_gift'] ?? false);

            // A gift batch and a paid batch must never share a batch number:
            // topping one up with the other would change what the stock is.
            if ($batch && $batch->is_free_gift !== $isGift) {
                throw new GiftBatchConflictException($data['batch_no']);
            }

            $loosePacks = (int) ($data['qty_packs'] ?? 0);

            if ($batch) {
                $this->assertSameCost($batch, $data['cost_per_carton']);
                $this->topUp($batch, (int) $data['qty_cartons'], $loosePacks);
            } else {
                $batch = InventoryBatch::create([
                    'tenant_id' => $data['tenant_id'],
                    'product_id' => $data['product_id'],
                    'warehouse_id' => $data['warehouse_id'],
                    'batch_no' => $data['batch_no'],
                    'mfg_date' => $data['mfg_date'] ?? null,
                    'exp_date' => $data['exp_date'],
                    'rcv_date' => $data['rcv_date'] ?? now(),
                    'qty_cartons' => $data['qty_cartons'],
                    'qty_packs' => $loosePacks,
                    'cost_per_carton' => $data['cost_per_carton'],
                    'is_free_gift' => $isGift,
                    'source_po_id' => $data['source_po_id'] ?? null,
                ]);
            }

            $batch = $batch->fresh();

            if (! $isGift) {
                $this->followProductCost($batch);
            }

            Warehouse::find($data['warehouse_id'])?->recalculateStockValue();

            return $batch;
        });
    }

    /**
     * A batch has one cost: its value is its cartons times it, and a sale takes stock out at it. Topping it up at
     * another cost would put the new value on the books but leave the batch (and what it later sells for) at the old
     * one, so the books and the stock would part. Refused, with the cost the batch has; the goods can go in under a
     * batch number of their own.
     *
     * @throws ValidationException
     */
    private function assertSameCost(InventoryBatch $batch, float|int|string $cost): void
    {
        $recorded = (int) round((float) $batch->cost_per_carton * 100);
        $received = (int) round((float) $cost * 100);

        if ($recorded !== $received) {
            throw ValidationException::withMessages(['cost_per_carton' => __('inventory.errors.batch_cost_mismatch', [
                'batch_no' => $batch->batch_no,
                'recorded' => number_format($recorded / 100, 2, '.', ''),
                'received' => number_format($received / 100, 2, '.', ''),
            ])]);
        }
    }

    /**
     * Adds cartons and loose packs to a batch that is already there. Loose packs are always fewer than a carton, so
     * when the new ones and the old ones add up to a carton or more they roll over into whole cartons.
     */
    private function topUp(InventoryBatch $batch, int $cartons, int $packs): void
    {
        if ($packs === 0) {
            $batch->increment('qty_cartons', $cartons);

            return;
        }

        $cartonQty = Product::query()->findOrFail($batch->product_id)->carton_qty;
        $counted = BatchQuantity::split(BatchQuantity::total($batch->qty_cartons + $cartons, $batch->qty_packs + $packs, $cartonQty), $cartonQty);

        $batch->update(['qty_cartons' => $counted['cartons'], 'qty_packs' => $counted['packs']]);
    }

    /**
     * The product's own cost is the cost of one pack in the batch received most recently. A batch that arrives with an
     * older date than one already in (history loaded after the fact) does not overwrite the newer cost, and a batch
     * that cost nothing says nothing about what the product costs.
     */
    private function followProductCost(InventoryBatch $batch): void
    {
        if ((float) $batch->cost_per_carton <= 0) {
            return;
        }

        $newerReceiptExists = InventoryBatch::query()
            ->where('product_id', $batch->product_id)
            ->where('is_free_gift', false)
            ->whereDate('rcv_date', '>', $batch->rcv_date->toDateString())
            ->exists();

        if ($newerReceiptExists) {
            return;
        }

        $product = Product::query()->find($batch->product_id);

        $product?->forceFill(['pack_cost_price' => round((float) $batch->cost_per_carton / max(1, $product->carton_qty), 2)])->save();
    }
}
