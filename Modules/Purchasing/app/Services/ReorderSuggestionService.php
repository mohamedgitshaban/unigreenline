<?php

namespace Modules\Purchasing\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Support\BusinessDate;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Purchasing\Models\PurchaseOrder;
use Modules\Purchasing\Models\PurchaseOrderLine;

/**
 * What the buyer still has to buy: the active products whose usable stock is under their minimum
 * (`min_stock_cartons`). Usable stock is what can be sold, so free-gift batches and batches past their expiry date
 * do not count. The cartons already on open purchase orders are worked out beside it, so the buyer does not order
 * again what is on its way.
 */
class ReorderSuggestionService
{
    /**
     * Products below their minimum, the biggest gap first. Each carries `on_hand_cartons` and `on_order_cartons`,
     * counted in one warehouse when `$warehouseId` is given and in all of them otherwise.
     *
     * @return Builder<Product>
     */
    public function query(string $tenantId, ?string $warehouseId = null): Builder
    {
        $onHand = InventoryBatch::query()
            ->where('is_free_gift', false)
            ->whereDate('exp_date', '>=', BusinessDate::todayString())
            ->when($warehouseId, fn (Builder $query, string $id) => $query->where('warehouse_id', $id))
            ->selectRaw('product_id, sum(qty_cartons) as cartons')
            ->groupBy('product_id');

        $onOrder = PurchaseOrderLine::query()
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_lines.po_id')
            ->whereIn('purchase_orders.status', PurchaseOrder::OPEN_STATUSES)
            ->when($warehouseId, fn (Builder $query, string $id) => $query->where('purchase_orders.warehouse_id', $id))
            ->selectRaw('purchase_order_lines.product_id, sum(purchase_order_lines.qty_cartons) as cartons')
            ->groupBy('purchase_order_lines.product_id');

        return Product::query()
            ->where('products.tenant_id', $tenantId)
            ->where('products.active', true)
            ->where('products.min_stock_cartons', '>', 0)
            ->leftJoinSub($onHand, 'stock', 'stock.product_id', '=', 'products.id')
            ->leftJoinSub($onOrder, 'incoming', 'incoming.product_id', '=', 'products.id')
            ->whereRaw('coalesce(stock.cartons, 0) < products.min_stock_cartons')
            ->select('products.*')
            ->selectRaw('coalesce(stock.cartons, 0) as on_hand_cartons')
            ->selectRaw('coalesce(incoming.cartons, 0) as on_order_cartons')
            ->with('supplier:id,name')
            ->orderByRaw('products.min_stock_cartons - coalesce(stock.cartons, 0) - coalesce(incoming.cartons, 0) desc')
            ->orderBy('products.name')
            ->orderBy('products.id');
    }
}
