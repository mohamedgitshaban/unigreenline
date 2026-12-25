<?php

namespace Modules\Inventory\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Inventory\Models\Product;

/**
 * One unit of a product's packaging ladder. The caller loads the unit's `product` relation, which is what lets a unit
 * say what one of it sells for and whether it is the unit stock is kept in.
 */
class ProductUnitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var Product $product */
        $product = $this->product;

        return [
            'unit_id' => $this->unit_id,
            'name' => $this->unit?->name,
            'contains' => $product->countInNextLargerUnit($this->resource),
            'base_qty' => $this->base_qty,
            // The smallest unit is the one every quantity is counted in; the largest is the one stock is kept in.
            'is_base_unit' => $this->base_qty === 1,
            'is_stock_unit' => $this->base_qty === $product->carton_qty,
            // The price of one of this unit: the pack price times how many packs it holds.
            'selling_price' => number_format((float) $product->pack_selling_price * $this->base_qty, 2, '.', ''),
        ];
    }
}
