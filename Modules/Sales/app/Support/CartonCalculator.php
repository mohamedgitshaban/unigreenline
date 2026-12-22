<?php

namespace Modules\Sales\Support;

/**
 * Shared by order creation (stock validation) and the status-transition
 * deduction — both must agree on how many cartons a line needs, or
 * validation and the real deduction could disagree.
 */
class CartonCalculator
{
    /**
     * Pack-unit lines round up to whole cartons — batches only track
     * carton-level quantities, so a sale of a handful of packs still
     * debits a whole carton (spec has no pack-level batch tracking).
     */
    public static function cartonsNeeded(int $qty, int $freeQty, string $unit, int $productCartonQty, ?int $baseQty = null): int
    {
        $unitsNeeded = $qty + $freeQty;

        // Ordered in one of the product's packaging units: count smallest
        // units and round up to whole cartons.
        if ($baseQty !== null) {
            return (int) ceil($unitsNeeded * $baseQty / $productCartonQty);
        }

        return $unit === 'Carton'
            ? $unitsNeeded
            : (int) ceil($unitsNeeded / $productCartonQty);
    }

    /**
     * How many packs, the product's smallest unit, a line takes. A sale takes exactly this many from stock; only the
     * count of whole cartons (`cartonsNeeded`) rounds up, for the places that still plan in cartons.
     */
    public static function packsNeeded(int $qty, int $freeQty, string $unit, int $productCartonQty, ?int $baseQty = null): int
    {
        return ($qty + $freeQty) * ($baseQty ?? ($unit === 'Carton' ? $productCartonQty : 1));
    }

    /**
     * What a line takes from each kind of stock, in packs: the paid quantity from regular stock and the free
     * quantity from gift stock (a gift line takes everything from gift stock).
     *
     * @return array{regular: int, gift: int}
     */
    public static function packStockNeeds(bool $isGift, int $qty, int $freeQty, string $unit, int $productCartonQty, ?int $baseQty = null): array
    {
        if ($isGift) {
            return ['regular' => 0, 'gift' => self::packsNeeded($qty, $freeQty, $unit, $productCartonQty, $baseQty)];
        }

        return [
            'regular' => self::packsNeeded($qty, 0, $unit, $productCartonQty, $baseQty),
            'gift' => $freeQty > 0 ? self::packsNeeded($freeQty, 0, $unit, $productCartonQty, $baseQty) : 0,
        ];
    }

    /**
     * What a line takes from each kind of stock, in whole cartons. An ordinary line pays for `qty` out of regular stock and its
     * free quantity comes out of gift stock; a gift line takes everything from gift stock. Paid and free
     * quantities round up to whole cartons separately, since they come from different batches.
     *
     * @return array{regular: int, gift: int}
     */
    public static function stockNeeds(bool $isGift, int $qty, int $freeQty, string $unit, int $productCartonQty, ?int $baseQty = null): array
    {
        if ($isGift) {
            return ['regular' => 0, 'gift' => self::cartonsNeeded($qty, $freeQty, $unit, $productCartonQty, $baseQty)];
        }

        return [
            'regular' => self::cartonsNeeded($qty, 0, $unit, $productCartonQty, $baseQty),
            'gift' => $freeQty > 0 ? self::cartonsNeeded($freeQty, 0, $unit, $productCartonQty, $baseQty) : 0,
        ];
    }
}
