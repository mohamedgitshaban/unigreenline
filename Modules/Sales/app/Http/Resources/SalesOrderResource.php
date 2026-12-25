<?php

namespace Modules\Sales\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Accounting\Http\Resources\PaymentMethodResource;
use Modules\Core\Http\Resources\UserResource;
use Modules\CRM\Http\Resources\CustomerResource;
use Modules\Inventory\Http\Resources\WarehouseResource;
use Modules\Sales\Models\SalesOrderLine;
use Modules\Sales\Services\UpdateSalesOrderStatusService;

class SalesOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'customer' => CustomerResource::make($this->customer),
            'sales_rep' => UserResource::make($this->salesRep),
            'warehouse' => WarehouseResource::make($this->warehouse),
            'status' => $this->status,
            // Where the warehouse is with it: pending, ready (every item) or short (an item the warehouse lacks). Only a ready order can be invoiced.
            'readiness' => $this->readiness(),
            // The statuses PUT /sales-orders/{id}/status would accept from this user right now: none without the permission, and no invoicing or delivery until the warehouse says every item is ready.
            'allowed_transitions' => $this->allowedTransitions($request),
            // The method a cash sale is paid by; null means the order is on credit.
            'payment_method' => $this->whenLoaded('paymentMethod', fn () => PaymentMethodResource::summary($this->paymentMethod)),
            'grace_period' => $this->grace_period,
            'due_date' => $this->due_date?->toDateString(),
            'invoice_discount' => $this->invoice_discount,
            'invoice_discount_pct' => $this->invoice_discount_pct,
            'shipping_cost' => $this->shipping_cost,
            'shipping_charged' => $this->shipping_charged,
            'subtotal' => $this->subtotal,
            'tax_amount' => $this->tax_amount,
            'total' => $this->total,
            'stock_deducted' => $this->stock_deducted,
            'notes' => $this->notes,
            'order_date' => $this->order_date->toDateString(),
            'delivery_date' => $this->delivery_date?->toDateString(),
            // Paginated at GET /sales-orders/{id}/lines and /sales-orders/{id}/invoices.
            'lines_count' => $this->whenCounted('lines'),
            'invoices_count' => $this->whenCounted('invoices'),
            // hasOne, and doesn't exist until the order reaches `delivered`
            // (UpdateSalesOrderStatusService::upsertDelivery) — eager-loaded
            // but genuinely null before that, so this can't just be
            // `new DeliveryResource($this->whenLoaded('delivery'))`: wrapping
            // a loaded-but-null relation in a Resource crashes when toArray()
            // reads a property off it, it only degrades gracefully when the
            // relation was never loaded at all.
            'delivery' => $this->whenLoaded(
                'delivery',
                fn () => $this->delivery ? new DeliveryResource($this->delivery) : null
            ),
        ];
    }

    /**
     * @return list<string>
     */
    private function allowedTransitions(Request $request): array
    {
        if (! $request->user()?->can('sales-orders.change-status')) {
            return [];
        }

        $next = UpdateSalesOrderStatusService::ALLOWED_TRANSITIONS[$this->status] ?? [];

        if ($this->status !== 'invoiced' && $this->readiness() !== SalesOrderLine::FULFILMENT_READY) {
            $next = array_diff($next, ['invoiced', 'delivered']);
        }

        return array_values($next);
    }
}
