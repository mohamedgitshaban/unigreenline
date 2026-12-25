<?php

namespace Modules\Analytics\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Core\Support\BusinessDate;
use Modules\Inventory\Models\InventoryBatch;

class ExpiryAnalyticsService
{
    /** How far ahead a batch counts as expiring when the caller does not say. */
    public const DEFAULT_WINDOW_DAYS = 90;

    /**
     * @param  array{status?: string, days?: int, warehouse_id?: string}  $filters
     */
    public function generate(string $tenantId, int $perPage = 15, array $filters = []): LengthAwarePaginator
    {
        return $this->query($tenantId, $filters)->paginate($perPage);
    }

    /**
     * Exposed separately (not just inlined into generate()) so the
     * `?export=` path (Modules\Core\Http\Controllers\Concerns\Exportable)
     * can pull every matching batch, not just one paginated page.
     *
     * The batches still holding stock, soonest expiry first. `status` narrows them to those past their expiry date
     * (`expired`) or expiring from today within `days` days (`expiring`, ninety by default); `all`, the default,
     * keeps every one. `warehouse_id` keeps one warehouse's batches.
     *
     * @param  array{status?: string, days?: int, warehouse_id?: string}  $filters
     * @return Builder<InventoryBatch>
     */
    public function query(string $tenantId, array $filters = []): Builder
    {
        $today = BusinessDate::todayString();
        $until = BusinessDate::today()->addDays((int) ($filters['days'] ?? self::DEFAULT_WINDOW_DAYS))->toDateString();
        $status = $filters['status'] ?? 'all';

        return InventoryBatch::query()
            ->where('tenant_id', $tenantId)
            ->where('qty_cartons', '>', 0)
            ->when(isset($filters['warehouse_id']), fn (Builder $query) => $query->where('warehouse_id', $filters['warehouse_id']))
            ->when($status === 'expired', fn (Builder $query) => $query->whereDate('exp_date', '<', $today))
            ->when($status === 'expiring', fn (Builder $query) => $query->whereDate('exp_date', '>=', $today)->whereDate('exp_date', '<=', $until))
            ->with(['product', 'warehouse'])
            ->orderBy('exp_date');
    }
}
