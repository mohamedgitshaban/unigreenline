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
 * unit (the carton, `carton_qty` base units). A product with no explicit
 * ladder is treated as Pack (1) → Carton (carton_qty), as before units existed.
 */
class UnitConverter
{
    /**
     * Every unit the product can be bought, stocked and sold in, smallest first. A product that has no packaging
     * ladder yet still has one unit: its pack unit, worth one base unit.
     *
     * @return Collection<int, ProductUnit>
     */
    public function levels(Product $product): Collection
    {
        if ($product->units->isNotEmpty() || $product->pack_unit_id === null) {
            return $product->units;
        }

        $level = new ProductUnit(['unit_id' => $product->pack_unit_id, 'position' => 0, 'contains' => null, 'base_qty' => 1]);
        $level->setRelation('unit', $product->packUnit);

        return new Collection([$level]);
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
