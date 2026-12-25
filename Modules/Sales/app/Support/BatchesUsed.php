<?php

namespace Modules\Sales\Support;

use Illuminate\Support\Collection;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Support\OldBatches;
use Modules\Sales\Models\SalesOrderLine;

/**
 * Which batches the stock of an order's lines left, read from the stock ledger: what the sale took out of each
 * batch less what a cancelled delivery put back. A line shares its product's batches with any other line of the
 * same order for that product (and of the same kind, gift or not), since stock is deducted per product, not per line.
 */
class BatchesUsed
{
    public function __construct(private readonly OldBatches $oldBatches) {}

    /**
     * @param  Collection<int, SalesOrderLine>  $lines
     * @return array<string, list<array{batch_no: string, qty_base: int, qty_cartons: int, qty_packs: int, rcv_date: ?string, exp_date: ?string, is_old_batch: bool, cost_per_carton: string}>> Line id => batches, earliest-expiring first.
     */
    public function forLines(Collection $lines): array
    {
        if ($lines->isEmpty()) {
            return [];
        }

        $cartonSizes = Product::cartonSizes()->whereIn('product_id', $lines->pluck('product_id')->unique())->pluck('carton_qty', 'product_id');

        $taken = StockMovement::query()
            ->where('reference_type', 'sales_order')
            ->whereIn('reference_id', $lines->pluck('so_id')->unique())
            ->whereIn('product_id', $lines->pluck('product_id')->unique())
            ->whereIn('type', ['sale', 'sale_cancel'])
            ->selectRaw('reference_id, product_id, is_free_gift, batch_id, batch_no, sum(qty_cartons) as net_cartons, sum(qty_packs) as net_packs, max(unit_cost) as cost')
            ->groupBy('reference_id', 'product_id', 'is_free_gift', 'batch_id', 'batch_no')
            ->get()
            ->each(function (StockMovement $row) use ($cartonSizes) {
                $cartonQty = max(1, (int) ($cartonSizes[$row->product_id] ?? 1));
                // Positive: what the batch gave, net of what a cancelled delivery put back.
                $row->setAttribute('given', -((int) $row->net_cartons * $cartonQty + (int) $row->net_packs));
                $row->setAttribute('carton_qty', $cartonQty);
            })
            ->filter(fn (StockMovement $row) => $row->given > 0);

        $batches = InventoryBatch::query()->whereIn('id', $taken->pluck('batch_id')->filter())->get()->keyBy('id');
        $old = $this->oldBatches->flags($batches);

        $byLine = $taken->groupBy(fn (StockMovement $row) => $row->reference_id.'|'.$row->product_id.'|'.(int) $row->is_free_gift);

        return $lines->mapWithKeys(fn (SalesOrderLine $line) => [
            $line->id => $byLine->get($line->so_id.'|'.$line->product_id.'|'.(int) $line->is_gift, collect())
                ->map(fn (StockMovement $row) => [
                    'batch_no' => $row->batch_no,
                    'qty_base' => $row->given,
                    'qty_cartons' => intdiv($row->given, $row->carton_qty),
                    'qty_packs' => $row->given % $row->carton_qty,
                    'rcv_date' => $batches[$row->batch_id]?->rcv_date->toDateString(),
                    'exp_date' => $batches[$row->batch_id]?->exp_date->toDateString(),
                    'is_old_batch' => $old[$row->batch_id] ?? false,
                    'cost_per_carton' => number_format((float) $row->cost, 2, '.', ''),
                ])
                ->sortBy([['exp_date', 'asc'], ['rcv_date', 'asc']])
                ->values()
                ->all(),
        ])->all();
    }
}
