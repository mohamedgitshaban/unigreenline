<?php

namespace Modules\Inventory\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\BusinessDate;
use Modules\Inventory\Exceptions\InsufficientStockException;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Support\StockMovementContext;

/**
 * First-Expired, First-Out stock deduction (spec §5.1). This service is
 * deliberately decoupled from any order model — callers (e.g. the future
 * Sales module, when a sales order moves to invoiced/delivered) pass plain
 * line arrays and are responsible for their own idempotency flag (like
 * sales_orders.stock_deducted) before calling deduct().
 */
class FefoStockService
{
    /**
     * Returns shortfalls grouped by product+warehouse; empty means every line is satisfiable.
     *
     * A line with `gift => true` draws only from free-gift batches; every other
     * line draws only from regular stock, so gifts stay reserved for gift lines.
     *
     * A line with `packs_needed` is counted in packs, the product's smallest unit, and so can use the loose packs of
     * a batch; a line with only `cartons_needed` is counted in whole cartons. When any line of a product in a
     * warehouse is in packs, all of them are counted in packs and the shortfall says so with `unit => 'pack'`.
     *
     * A line with `unexpired => true` (a sale) draws only from batches that have not reached their expiry date:
     * a batch is good up to the day before it.
     *
     * @param  array<int, array{product_id: string, warehouse_id: string, cartons_needed: int, packs_needed?: int, unit?: array{id: ?string, base: int}|null, gift?: bool, unexpired?: bool}>  $lines
     * @return array<int, array{product_id: string, warehouse_id: string, gift: bool, needed: int, available: int, unit?: string}>
     */
    public function checkAvailability(array $lines): array
    {
        $shortfalls = [];

        foreach ($this->groupByProductWarehouse($lines) as $group) {
            $available = $group['in_packs']
                ? $this->availablePacks($group['product_id'], $group['warehouse_id'], $group['gift'], $group['unexpired'])
                : $this->availableCartons($group['product_id'], $group['warehouse_id'], $group['gift'], $group['unexpired']);

            if ($available < $group['needed']) {
                $shortfalls[] = [
                    'product_id' => $group['product_id'],
                    'warehouse_id' => $group['warehouse_id'],
                    'gift' => $group['gift'],
                    'needed' => $group['needed'],
                    'available' => $available,
                ] + ($group['in_packs'] ? ['unit' => 'pack'] : []);
            }
        }

        return $shortfalls;
    }

    /**
     * Deducts every line atomically, earliest-expiring batch first. Throws
     * InsufficientStockException with no row written if any product+warehouse
     * combination cannot be fully satisfied.
     *
     * A line with `packs_needed` takes exactly that many packs, opening a carton when the loose packs run out; its
     * `unit` (`id` and size in packs) is what the order was placed in and is recorded on the ledger. A line with only
     * `cartons_needed` takes whole cartons.
     *
     * @param  array<int, array{product_id: string, warehouse_id: string, cartons_needed: int, packs_needed?: int, unit?: array{id: ?string, base: int}|null, gift?: bool}>  $lines
     * @param  array{type?: string, reference_type?: ?string, reference_id?: ?string, notes?: ?string}  $context  Why the stock leaves, for the stock ledger.
     * @return array<int, array{product_id: string, warehouse_id: string, batch_id: string, batch_no: string, cartons_taken: int, packs_taken: int, cost: float}>
     */
    public function deduct(array $lines, array $context = []): array
    {
        return StockMovementContext::run($context + ['type' => 'sale'], fn () => $this->deductLines($lines));
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array{product_id: string, warehouse_id: string, batch_id: string, batch_no: string, cartons_taken: int, packs_taken: int, cost: float}>
     */
    private function deductLines(array $lines): array
    {
        return DB::transaction(function () use ($lines) {
            $shortfalls = $this->checkAvailability($lines);

            if ($shortfalls !== []) {
                throw new InsufficientStockException($shortfalls);
            }

            $deductions = [];
            $warehouseIdsTouched = [];
            $cartonQtys = [];

            foreach ($lines as $line) {
                $cartonQty = $cartonQtys[$line['product_id']] ??= $this->cartonQty($line['product_id']);

                array_push($deductions, ...(isset($line['packs_needed'])
                    ? $this->deductPacks($line, $cartonQty)
                    : $this->deductCartons($line, $cartonQty)));

                $warehouseIdsTouched[$line['warehouse_id']] = true;
            }

            foreach (array_keys($warehouseIdsTouched) as $warehouseId) {
                Warehouse::find($warehouseId)?->recalculateStockValue();
            }

            return $deductions;
        });
    }

    /**
     * Takes whole cartons, earliest-expiring batch first.
     *
     * @param  array<string, mixed>  $line
     * @return array<int, array{product_id: string, warehouse_id: string, batch_id: string, batch_no: string, cartons_taken: int, packs_taken: int, cost: float}>
     */
    private function deductCartons(array $line, int $cartonQty): array
    {
        $remaining = $line['cartons_needed'];
        $deductions = [];

        $batches = InventoryBatch::query()
            ->where('product_id', $line['product_id'])
            ->where('warehouse_id', $line['warehouse_id'])
            ->where('is_free_gift', $line['gift'] ?? false)
            ->when($line['unexpired'] ?? false, fn ($query) => $this->notExpired($query))
            ->whereColumn('qty_cartons', '>', 'reserved_cartons')
            ->orderBy('exp_date')
            ->orderBy('rcv_date')
            ->lockForUpdate()
            ->get();

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }

            // Reserved cartons belong to the document that reserved them.
            $take = min($remaining, $batch->freeCartons());
            $batch->decrement('qty_cartons', $take);
            $remaining -= $take;

            $deductions[] = [
                'product_id' => $line['product_id'],
                'warehouse_id' => $line['warehouse_id'],
                'batch_id' => $batch->id,
                'batch_no' => $batch->batch_no,
                'cartons_taken' => $take,
                'packs_taken' => $take * $cartonQty,
                'cost' => $take * (float) $batch->cost_per_carton,
            ];
        }

        // Guards against a race between checkAvailability() and the
        // row locks above; checkAvailability already makes this the
        // rare path, not the primary enforcement point.
        if ($remaining > 0) {
            throw new InsufficientStockException([[
                'product_id' => $line['product_id'],
                'warehouse_id' => $line['warehouse_id'],
                'needed' => $line['cartons_needed'],
                'available' => $line['cartons_needed'] - $remaining,
            ]]);
        }

        return $deductions;
    }

    /**
     * Takes exactly `packs_needed` packs, earliest-expiring batch first: loose packs go first, then a carton is
     * opened. Each batch change is written to the ledger with the unit the order was placed in and how many of it
     * that batch gave.
     *
     * @param  array<string, mixed>  $line
     * @return array<int, array{product_id: string, warehouse_id: string, batch_id: string, batch_no: string, cartons_taken: int, packs_taken: int, cost: float}>
     */
    private function deductPacks(array $line, int $cartonQty): array
    {
        $remaining = $line['packs_needed'];
        $unit = $line['unit'] ?? null;
        $deductions = [];

        $batches = InventoryBatch::query()
            ->where('product_id', $line['product_id'])
            ->where('warehouse_id', $line['warehouse_id'])
            ->where('is_free_gift', $line['gift'] ?? false)
            ->when($line['unexpired'] ?? false, fn ($query) => $this->notExpired($query))
            ->where(fn ($query) => $query->whereColumn('qty_cartons', '>', 'reserved_cartons')->orWhere('qty_packs', '>', 0))
            ->orderBy('exp_date')
            ->orderBy('rcv_date')
            ->lockForUpdate()
            ->get();

        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, $batch->freePacks($cartonQty));

            if ($take <= 0) {
                continue;
            }

            StockMovementContext::run(
                ['unit_id' => $unit['id'] ?? null, 'unit_qty' => $unit === null ? null : round(-$take / $unit['base'], 4)],
                fn () => $batch->applyPackDelta(-$take, $cartonQty),
            );
            $remaining -= $take;

            $deductions[] = [
                'product_id' => $line['product_id'],
                'warehouse_id' => $line['warehouse_id'],
                'batch_id' => $batch->id,
                'batch_no' => $batch->batch_no,
                'cartons_taken' => intdiv($take, $cartonQty),
                'packs_taken' => $take,
                'cost' => $take * (float) $batch->cost_per_carton / $cartonQty,
            ];
        }

        if ($remaining > 0) {
            throw new InsufficientStockException([[
                'product_id' => $line['product_id'],
                'warehouse_id' => $line['warehouse_id'],
                'needed' => $line['packs_needed'],
                'available' => $line['packs_needed'] - $remaining,
                'unit' => 'pack',
            ]]);
        }

        return $deductions;
    }

    /**
     * The active warehouse an order line should draw from when the user did not pick one: the first (by id) that
     * can cover the whole quantity, otherwise the one holding the most so the shortfall names a real warehouse.
     * Null when the company has no active warehouse. Give `$packsNeeded` to count in packs, loose ones included,
     * instead of in whole cartons.
     */
    public function suggestWarehouse(string $tenantId, string $productId, int $cartonsNeeded, bool $gift = false, ?int $packsNeeded = null, bool $unexpired = false): ?string
    {
        $best = null;
        $bestAvailable = -1;

        foreach (Warehouse::query()->where('tenant_id', $tenantId)->where('status', 'active')->orderBy('id')->pluck('id') as $warehouseId) {
            $available = $packsNeeded !== null
                ? $this->availablePacks($productId, $warehouseId, $gift, $unexpired)
                : $this->availableCartons($productId, $warehouseId, $gift, $unexpired);

            if ($available >= ($packsNeeded ?? $cartonsNeeded)) {
                return $warehouseId;
            }

            if ($available > $bestAvailable) {
                [$best, $bestAvailable] = [$warehouseId, $available];
            }
        }

        return $best;
    }

    /**
     * Cartons anyone may take: on hand, less what documents have reserved. `$unexpired` leaves out batches that have
     * reached their expiry date.
     */
    public function availableCartons(string $productId, string $warehouseId, bool $gift = false, bool $unexpired = false): int
    {
        return (int) InventoryBatch::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('is_free_gift', $gift)
            ->when($unexpired, fn ($query) => $this->notExpired($query))
            ->whereColumn('qty_cartons', '>', 'reserved_cartons')
            ->sum(DB::raw('qty_cartons - reserved_cartons'));
    }

    /**
     * Packs anyone may take: the unreserved cartons at the product's `carton_qty` packs each, plus every loose pack.
     * `$unexpired` leaves out batches that have reached their expiry date.
     */
    public function availablePacks(string $productId, string $warehouseId, bool $gift = false, bool $unexpired = false): int
    {
        $cartonQty = $this->cartonQty($productId);

        return (int) InventoryBatch::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->where('is_free_gift', $gift)
            ->when($unexpired, fn ($query) => $this->notExpired($query))
            ->inStock()
            ->sum(DB::raw("GREATEST(CAST(qty_cartons AS SIGNED) - CAST(reserved_cartons AS SIGNED), 0) * {$cartonQty} + qty_packs"));
    }

    /**
     * Batches still good today: one is sold up to the day before its expiry date.
     *
     * @param  Builder<InventoryBatch>  $query
     * @return Builder<InventoryBatch>
     */
    private function notExpired(Builder $query): Builder
    {
        return $query->where('exp_date', '>', BusinessDate::todayString());
    }

    /**
     * Packs in a product's stock unit (carton).
     */
    private function cartonQty(string $productId): int
    {
        return max(1, (int) DB::table('product_units')->where('product_id', $productId)->max('base_qty'));
    }

    /**
     * Sums cartons_needed across lines targeting the same product+warehouse
     * pair. Two lines for the same pair must not each be checked against the
     * full available quantity independently — that would double-count stock
     * one of them would already consume.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return Collection<string, array{product_id: string, warehouse_id: string, gift: bool, unexpired: bool, in_packs: bool, needed: int}>
     */
    private function groupByProductWarehouse(array $lines): Collection
    {
        return collect($lines)
            ->groupBy(fn (array $line) => $line['product_id'].'|'.$line['warehouse_id'].'|'.(int) ($line['gift'] ?? false).'|'.(int) ($line['unexpired'] ?? false))
            ->map(function (Collection $group) {
                $inPacks = $group->contains(fn (array $line) => isset($line['packs_needed']));
                $cartonQty = $inPacks ? $this->cartonQty($group->first()['product_id']) : 1;

                return [
                    'product_id' => $group->first()['product_id'],
                    'warehouse_id' => $group->first()['warehouse_id'],
                    'gift' => (bool) ($group->first()['gift'] ?? false),
                    'unexpired' => (bool) ($group->first()['unexpired'] ?? false),
                    'in_packs' => $inPacks,
                    'needed' => $inPacks
                        ? $group->sum(fn (array $line) => $line['packs_needed'] ?? $line['cartons_needed'] * $cartonQty)
                        : $group->sum('cartons_needed'),
                ];
            });
    }
}
