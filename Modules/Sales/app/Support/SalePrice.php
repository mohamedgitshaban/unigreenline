<?php

namespace Modules\Sales\Support;

use Modules\Inventory\Models\Product;

/**
 * What the customer pays for one unit of a product: the price of its smallest unit (the pack) times the packs that
 * unit holds, so a pack, a carton and any packaging unit in between are each priced from the same figure.
 */
final class SalePrice
{
    /**
     * @param  int  $baseQty  Packs in the unit the line is sold in.
     */
    public static function forBase(Product $product, int $baseQty): float
    {
        return round((float) $product->pack_selling_price * $baseQty, 2);
    }
}
