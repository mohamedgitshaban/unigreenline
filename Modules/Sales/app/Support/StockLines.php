<?php

namespace Modules\Sales\Support;

/**
 * Turns sales order lines into the flat lines the FEFO stock service checks and deducts. An ordinary line asks
 * regular stock for what is paid for and gift stock for its free quantity; a gift line asks gift stock only
 * (see CartonCalculator::packStockNeeds). Order creation, editing and the stock deduction all build their lines
 * here, so the availability check and the real deduction can never disagree.
 *
 * A sale takes exactly the packs ordered (`packs_needed`), recorded in the unit the line was ordered in: a
 * packaging unit (`unit_id` with its size in packs), or plain packs. A plain `Carton` line has no unit to record, so
 * its movement stays in cartons. `cartons_needed` is the same quantity rounded up to whole cartons.
 */
class StockLines
{
    /**
     * @param  iterable<int, object>  $lines  Eloquent order lines with their product loaded.
     * @return array<int, array{product_id: string, warehouse_id: string, cartons_needed: int, packs_needed: int, unit: array{id: ?string, base: int}|null, gift: bool, unexpired: bool}>
     */
    public static function fromOrderLines(iterable $lines, string $orderWarehouseId): array
    {
        $out = [];

        foreach ($lines as $line) {
            $cartonQty = $line->product->carton_qty;
            $cartons = CartonCalculator::stockNeeds((bool) $line->is_gift, $line->qty, $line->free_qty, $line->unit, $cartonQty, $line->base_qty);
            $packs = CartonCalculator::packStockNeeds((bool) $line->is_gift, $line->qty, $line->free_qty, $line->unit, $cartonQty, $line->base_qty);

            array_push($out, ...self::entries(
                $line->product_id, $line->warehouse_id ?? $orderWarehouseId, $cartons, $packs, self::unitOf($line->unit_id, $line->unit, $line->base_qty),
            ));
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $computedLines  Lines as priced by CreateSalesOrderService.
     * @return array<int, array{product_id: string, warehouse_id: string, cartons_needed: int, packs_needed: int, unit: array{id: ?string, base: int}|null, gift: bool, unexpired: bool}>
     */
    public static function fromComputed(array $computedLines, string $orderWarehouseId): array
    {
        $out = [];

        foreach ($computedLines as $line) {
            array_push($out, ...self::entries(
                $line['product_id'],
                $line['warehouse_id'] ?? $orderWarehouseId,
                ['regular' => $line['regular_cartons'], 'gift' => $line['gift_cartons']],
                ['regular' => $line['regular_packs'], 'gift' => $line['gift_packs']],
                self::unitOf($line['unit_id'] ?? null, $line['unit'], $line['base_qty'] ?? null),
            ));
        }

        return $out;
    }

    /**
     * The unit a sale is recorded in on the stock ledger and how many packs one of it holds, or null when the line
     * was ordered in plain cartons.
     *
     * @return array{id: ?string, base: int}|null
     */
    private static function unitOf(?string $unitId, string $unit, ?int $baseQty): ?array
    {
        if ($unitId !== null && $baseQty !== null) {
            return ['id' => $unitId, 'base' => $baseQty];
        }

        return $unit === 'Pack' ? ['id' => null, 'base' => 1] : null;
    }

    /**
     * @param  array{regular: int, gift: int}  $cartons
     * @param  array{regular: int, gift: int}  $packs
     * @param  array{id: ?string, base: int}|null  $unit
     * @return array<int, array{product_id: string, warehouse_id: string, cartons_needed: int, packs_needed: int, unit: array{id: ?string, base: int}|null, gift: bool, unexpired: bool}>
     */
    private static function entries(string $productId, string $warehouseId, array $cartons, array $packs, ?array $unit): array
    {
        $entries = [];

        foreach (['regular' => false, 'gift' => true] as $kind => $gift) {
            if ($packs[$kind] > 0) {
                $entries[] = [
                    'product_id' => $productId,
                    'warehouse_id' => $warehouseId,
                    'cartons_needed' => $cartons[$kind],
                    'packs_needed' => $packs[$kind],
                    'unit' => $unit,
                    'gift' => $gift,
                    // A sale never takes stock past its expiry date.
                    'unexpired' => true,
                ];
            }
        }

        return $entries;
    }
}
