<?php

namespace Modules\Inventory\Observers;

use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Support\StockMovementContext;

/**
 * Writes the stock ledger: every change to a batch's quantity — a new batch, or cartons or loose packs added or
 * taken — becomes a {@see StockMovement} holding the change of both columns, typed (and given the unit the order
 * was placed in) by the surrounding {@see StockMovementContext}.
 */
class InventoryBatchObserver
{
    public function created(InventoryBatch $batch): void
    {
        if ($batch->qty_cartons > 0 || $batch->qty_packs > 0) {
            $this->record($batch, (int) $batch->qty_cartons, (int) $batch->qty_packs);
        }
    }

    public function updated(InventoryBatch $batch): void
    {
        if (! $batch->wasChanged(['qty_cartons', 'qty_packs'])) {
            return;
        }

        $deltaCartons = (int) $batch->qty_cartons - (int) $batch->getOriginal('qty_cartons');
        $deltaPacks = (int) $batch->qty_packs - (int) $batch->getOriginal('qty_packs');

        if ($deltaCartons !== 0 || $deltaPacks !== 0) {
            $this->record($batch, $deltaCartons, $deltaPacks);
        }
    }

    private function record(InventoryBatch $batch, int $deltaCartons, int $deltaPacks): void
    {
        $context = StockMovementContext::current();

        StockMovement::create([
            'tenant_id' => $batch->tenant_id,
            'warehouse_id' => $batch->warehouse_id,
            'product_id' => $batch->product_id,
            'batch_id' => $batch->id,
            'batch_no' => $batch->batch_no,
            'qty_cartons' => $deltaCartons,
            'qty_packs' => $deltaPacks,
            'unit_id' => $context['unit_id'] ?? null,
            'unit_qty' => $context['unit_qty'] ?? null,
            'unit_cost' => $batch->cost_per_carton ?? 0,
            'is_free_gift' => (bool) $batch->is_free_gift,
            'type' => $context['type'] ?? 'adjustment',
            'reference_type' => $context['reference_type'] ?? null,
            'reference_id' => $context['reference_id'] ?? null,
            'counterpart_warehouse_id' => $context['counterpart_warehouse_id'] ?? null,
            'user_id' => $context['user_id'] ?? auth()->id(),
            'notes' => $context['notes'] ?? null,
            'occurred_at' => now(),
        ]);
    }
}
