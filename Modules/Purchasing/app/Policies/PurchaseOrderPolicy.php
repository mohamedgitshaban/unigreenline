<?php

namespace Modules\Purchasing\Policies;

use Modules\Core\Models\User;
use Modules\Inventory\Support\WarehouseAccess;
use Modules\Purchasing\Models\PurchaseOrder;

class PurchaseOrderPolicy
{
    public function __construct(private readonly WarehouseAccess $warehouses) {}

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Requires Approve permission (spec §5.2, §6). Whoever handles purchasing (can view purchase orders) receives an
     * order for any warehouse; the people of a warehouse, who hold only the receive permission, receive just the
     * orders addressed to a warehouse they work in. Asked about receiving in general (no order, as when the supplier's
     * invoice is uploaded first), the route's permission is the whole check.
     */
    public function receive(User $user, ?PurchaseOrder $purchaseOrder = null): bool
    {
        return $purchaseOrder === null
            || $user->can('purchase-orders.view')
            || $this->warehouses->canSee($user, $purchaseOrder->warehouse_id);
    }

    /**
     * Setting what a purchase order costs. Held by Administrator only, unless an
     * admin grants `purchasing.pricing` to a role.
     */
    public function price(User $user): bool
    {
        return true;
    }

    /**
     * Tenant scoping is enforced in UpdatePurchaseOrderRequest, not here.
     */
    public function update(User $user): bool
    {
        return true;
    }

    /**
     * Tenant scoping for delete is enforced in the controller, not here —
     * see PurchaseOrderController::destroy().
     */
    public function delete(User $user): bool
    {
        return true;
    }
}
