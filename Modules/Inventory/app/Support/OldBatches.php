<?php

namespace Modules\Inventory\Support;

use Modules\Inventory\Models\InventoryBatch;

/**
 * A batch is "old" when a newer receipt of the same product is in the same warehouse: stock taken from it was bought
 * earlier, so what it cost can differ from what the newest stock cost. Free-gift stock is compared only with other
 * free-gift stock.
 */
class OldBatches
{
    /**
     * @param  iterable<InventoryBatch>  $batches
     * @return array<string, bool> Batch id => whether it is old.
     */
    public function flags(iterable $batches): array
    {
        $batches = collect($batches);

        if ($batches->isEmpty()) {
            return [];
        }

        $newest = InventoryBatch::query()
            ->whereIn('product_id', $batches->pluck('product_id')->unique())
            ->whereIn('warehouse_id', $batches->pluck('warehouse_id')->unique())
            ->selectRaw('product_id, warehouse_id, is_free_gift, max(rcv_date) as newest_received')
            ->groupBy('product_id', 'warehouse_id', 'is_free_gift')
            ->get()
            ->mapWithKeys(fn (InventoryBatch $row) => [$this->key($row) => substr((string) $row->newest_received, 0, 10)]);

        return $batches->mapWithKeys(fn (InventoryBatch $batch) => [
            $batch->id => $batch->rcv_date->toDateString() < ($newest[$this->key($batch)] ?? ''),
        ])->all();
    }

    private function key(InventoryBatch $batch): string
    {
        return $batch->product_id.'|'.$batch->warehouse_id.'|'.(int) $batch->is_free_gift;
    }
}
