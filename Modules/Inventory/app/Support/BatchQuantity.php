<?php

namespace Modules\Inventory\Support;

/**
 * A batch holds whole cartons plus loose packs (always fewer than a carton). These two helpers convert between
 * that pair and a single count of packs, the product's smallest unit, so stock can be taken or put back exactly.
 */
final class BatchQuantity
{
    /**
     * Every pack in a batch: its whole cartons at `$cartonQty` packs each, plus its loose packs.
     */
    public static function total(int $cartons, int $packs, int $cartonQty): int
    {
        return $cartons * $cartonQty + $packs;
    }

    /**
     * A count of packs as whole cartons and the loose packs left over.
     *
     * @return array{cartons: int, packs: int}
     */
    public static function split(int $totalPacks, int $cartonQty): array
    {
        $cartonQty = max(1, $cartonQty);

        return ['cartons' => intdiv($totalPacks, $cartonQty), 'packs' => $totalPacks % $cartonQty];
    }
}
