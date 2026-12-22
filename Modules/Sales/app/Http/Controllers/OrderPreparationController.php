<?php

namespace Modules\Sales\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Support\WarehouseAccess;
use Modules\Sales\Http\Requests\PrepareOrderRequest;
use Modules\Sales\Http\Requests\ReassignOrderLineRequest;
use Modules\Sales\Http\Requests\ReportShortRequest;
use Modules\Sales\Http\Resources\OrderPreparationResource;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;
use Modules\Sales\Services\PrepareOrderService;
use Modules\Sales\Services\ReassignOrderLineService;

/**
 * The warehouse's work queue for sales orders: the orders that still have items to prepare in the warehouses the
 * user works in, where they say the items are ready or short, and where an administrator moves a short item to
 * another warehouse. An order cannot be invoiced until every item is ready.
 */
class OrderPreparationController extends Controller
{
    public function __construct(private readonly WarehouseAccess $access) {}

    /**
     * Orders waiting for the user's warehouses (GET /order-preparations); `?state=pending` or `?state=short` narrows it to
     * orders with an item not looked at yet, or one reported short.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $visible = $this->access->idsFor($user);

        $query = SalesOrder::query()
            ->where('sales_orders.tenant_id', $user->tenant_id)
            ->whereIn('sales_orders.status', ['draft', 'picking'])
            ->whereHas('lines', fn (BuilderContract $lines) => $this->inWarehouses($lines, $visible)->where('fulfilment_status', '!=', SalesOrderLine::FULFILMENT_READY));

        if (in_array($request->query('state'), [SalesOrderLine::FULFILMENT_PENDING, SalesOrderLine::FULFILMENT_SHORT], true)) {
            $query->whereHas('lines', fn (BuilderContract $lines) => $this->inWarehouses($lines, $visible)->where('fulfilment_status', $request->query('state')));
        }

        $orders = $query->withReadiness()
            ->with(['customer', 'salesRep', 'lines.product', 'lines.warehouse', 'lines.fulfilmentBy'])
            ->orderBy('sales_orders.order_date')
            ->orderBy('sales_orders.id')
            ->paginate($request->integer('per_page', 15))
            ->withQueryString();

        $orders->getCollection()->each(fn (SalesOrder $order) => $this->keepVisibleLines($order, $visible));

        return OrderPreparationResource::collection($orders);
    }

    public function show(Request $request, string $id)
    {
        return new OrderPreparationResource($this->visibleOrder($request->user(), $id));
    }

    /**
     * Says the user's items are ready (POST /order-preparations/{id}/ready); `line_ids` limits it to some of them.
     */
    public function ready(PrepareOrderRequest $request, string $id, PrepareOrderService $prepare)
    {
        $order = $this->orderOf($request->user(), $id);

        $prepare->markReady($order, $request->user(), $request->validated('line_ids'), $request->ip());

        return new OrderPreparationResource($this->visibleOrder($request->user(), $id));
    }

    /**
     * Says these items are short (POST /order-preparations/{id}/short): not enough in the warehouse. The rep and the
     * administrators who can move items are told.
     */
    public function short(ReportShortRequest $request, string $id, PrepareOrderService $prepare)
    {
        $order = $this->orderOf($request->user(), $id);

        $prepare->reportShort($order, $request->user(), $request->validated('lines'), $request->ip());

        return new OrderPreparationResource($this->visibleOrder($request->user(), $id));
    }

    /**
     * Moves one item to another warehouse (POST /order-preparations/{id}/lines/{line}/reassign), which must have enough of it.
     */
    public function reassign(ReassignOrderLineRequest $request, string $id, string $line, ReassignOrderLineService $reassign)
    {
        $order = $this->orderOf($request->user(), $id);
        $item = $order->lines()->findOrFail($line);
        $to = Warehouse::query()->where('tenant_id', $request->user()->tenant_id)->findOrFail($request->validated('warehouse_id'));

        $reassign->reassign($order, $item, $to, $request->user(), $request->ip());

        return new OrderPreparationResource($this->visibleOrder($request->user(), $id));
    }

    private function orderOf(User $user, string $id): SalesOrder
    {
        return SalesOrder::query()->where('tenant_id', $user->tenant_id)->findOrFail($id);
    }

    /**
     * The order with readiness and with only the items in the user's warehouses; 403 when none of them are.
     */
    private function visibleOrder(User $user, string $id): SalesOrder
    {
        $order = SalesOrder::query()
            ->where('tenant_id', $user->tenant_id)
            ->withReadiness()
            ->with(['customer', 'salesRep', 'lines.product', 'lines.warehouse', 'lines.fulfilmentBy'])
            ->findOrFail($id);

        $this->keepVisibleLines($order, $this->access->idsFor($user));

        if ($order->lines->isEmpty()) {
            throw new AuthorizationException;
        }

        return $order;
    }

    /**
     * @param  array<int, string>|null  $visible
     */
    private function keepVisibleLines(SalesOrder $order, ?array $visible): void
    {
        if ($visible === null) {
            return;
        }

        $order->setRelation('lines', $order->lines->filter(
            fn (SalesOrderLine $line) => in_array($line->warehouse_id ?? $order->warehouse_id, $visible, true),
        )->values());
    }

    /**
     * Narrows an order's items to those in the given warehouses (an item with none of its own is in the order's).
     *
     * @param  array<int, string>|null  $visible
     */
    private function inWarehouses(BuilderContract $lines, ?array $visible): BuilderContract
    {
        if ($visible === null) {
            return $lines;
        }

        return $lines->where(fn (Builder $in) => $in
            ->whereIn('sales_order_lines.warehouse_id', $visible)
            ->orWhere(fn (Builder $own) => $own->whereNull('sales_order_lines.warehouse_id')->whereIn('sales_orders.warehouse_id', $visible)));
    }
}
