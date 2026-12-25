<?php

namespace Modules\Inventory\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\Tenant;
use Modules\Inventory\Models\Product;

/**
 * Compares what each batch holds with what its stock movements add up to, in packs (a carton is `carton_qty` packs,
 * so loose packs count), and lists every batch where the two differ. It only reads: nothing is corrected, because a
 * difference may be the movement that is missing or the balance that is wrong, and a person has to say which.
 */
class ReconcileBatchBalances extends Command
{
    protected $signature = 'inventory:reconcile-batches
        {--tenant= : Slug of the company (default: every company)}';

    protected $description = 'List the batches whose balance differs from the sum of their stock movements (read-only)';

    public function handle(): int
    {
        $tenants = Tenant::query()->when($this->option('tenant'), fn ($query, $slug) => $query->where('slug', $slug))->get();
        $rows = [];

        foreach ($tenants as $tenant) {
            $batches = DB::table('inventory_batches as b')
                ->join('products as p', 'p.id', '=', 'b.product_id')
                ->join('warehouses as w', 'w.id', '=', 'b.warehouse_id')
                ->leftJoinSub(Product::cartonSizes(), 'sizes', 'sizes.product_id', '=', 'p.id')
                ->leftJoin('stock_movements as m', 'm.batch_id', '=', 'b.id')
                ->where('b.tenant_id', $tenant->id)
                ->groupBy('b.id', 'b.batch_no', 'b.qty_cartons', 'b.qty_packs', 'p.name', 'sizes.carton_qty', 'w.name')
                ->selectRaw('b.id, b.batch_no, p.name as product, w.name as warehouse,
                    b.qty_cartons * coalesce(sizes.carton_qty, 1) + b.qty_packs as held,
                    coalesce(sum(m.qty_cartons), 0) * coalesce(sizes.carton_qty, 1) + coalesce(sum(m.qty_packs), 0) as moved')
                ->havingRaw('held <> moved')
                ->orderBy('p.name')->orderBy('b.batch_no')
                ->get();

            foreach ($batches as $batch) {
                $rows[] = [$tenant->slug, $batch->warehouse, $batch->product, $batch->batch_no, (int) $batch->held, (int) $batch->moved, (int) $batch->held - (int) $batch->moved];
            }
        }

        if ($rows === []) {
            $this->info('Every batch matches its stock movements.');

            return self::SUCCESS;
        }

        $this->table(['Company', 'Warehouse', 'Product', 'Batch', 'Held (packs)', 'Moved (packs)', 'Difference'], $rows);
        $this->warn(count($rows).' batch(es) differ. Nothing was changed.');

        return self::SUCCESS;
    }
}
