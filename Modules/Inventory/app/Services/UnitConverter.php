<?php

namespace Modules\Inventory\Services;

use Illuminate\Database\Eloquent\Collection;
use Modules\Inventory\Exceptions\UnitConversionException;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\ProductUnit;
use Modules\Inventory\Support\BatchQuantity;

/**
 * Converts between a product's packaging units. Every quantity is counted
 * in the product's smallest unit ("base units"); stock lives in the largest
 * unit (the carton, `carton_qty` base units). Every product has a ladder; one
 * packed in a single unit has just that unit, worth one base unit.
 */
class UnitConverter
{
    /**
     * Every unit the product can be bought, stocked and sold in, smallest first.
     *
     * @return Collection<int, ProductUnit>
     */
    public function levels(Product $product): Collection
    {
        return $product->units;
    }

    /**
     * Base units in the chosen unit; null `$unitId` means "legacy": no unit chosen.
     */
    public function baseQty(Product $product, ?string $unitId, string $field = 'unit_id'): ?int
    {
        if ($unitId === null) {
            return null;
        }

        $level = $this->levels($product)->firstWhere('unit_id', $unitId);

        if ($level === null) {
            throw UnitConversionException::forField($field, __('inventory.errors.unit_not_packaging_unit', ['product' => $product->name]));
        }

        return $level->base_qty;
    }

    /**
     * A quantity in the chosen unit as whole stock cartons and the loose packs left over (always fewer than a
     * carton): 45 packets at 30 to the carton are 1 carton and 15 packs.
     *
     * @return array{cartons: int, packs: int}
     */
    public function toCartonsAndPacks(Product $product, int $qty, string $unitId, string $field = 'qty'): array
    {
        $base = $this->baseQty($product, $unitId, preg_replace('/qty$/', 'unit_id', $field));

        return BatchQuantity::split($qty * $base, $product->carton_qty);
    }

    /**
     * Whole stock cartons for a quantity in the chosen unit.
     */
    public function toCartons(Product $product, int $qty, string $unitId, string $field = 'qty'): int
    {
        $base = $this->baseQty($product, $unitId, preg_replace('/qty$/', 'unit_id', $field));
        $baseUnits = $qty * $base;

        if ($baseUnits % $product->carton_qty !== 0) {
            throw UnitConversionException::forField(
                $field,
                __('inventory.errors.qty_not_whole_cartons', ['qty' => $qty, 'base_units' => $baseUnits, 'carton_qty' => $product->carton_qty]),
            );
        }

        return intdiv($baseUnits, $product->carton_qty);
    }
}
