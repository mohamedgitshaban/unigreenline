<?php

namespace Modules\Sales\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\UserResource;

/**
 * An order as the warehouse sees it: what it needs to prepare, where the order stands overall, and the items in the
 * warehouses the viewer works in (the controller leaves only those in `lines`).
 */
class OrderPreparationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'order_date' => $this->order_date->toDateString(),
            'customer' => $this->customer ? ['id' => $this->customer->id, 'name' => $this->customer->name] : null,
            'sales_rep' => UserResource::make($this->salesRep),
            'notes' => $this->notes,
            // For the whole order, across every warehouse it draws from: pending, short or ready.
            'readiness' => $this->readiness(),
            'lines' => SalesOrderLineResource::collection($this->lines),
        ];
    }
}
