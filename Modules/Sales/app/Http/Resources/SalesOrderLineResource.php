<?php

namespace Modules\Sales\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use Modules\Core\Http\Resources\UserResource;
use Modules\Inventory\Http\Resources\ProductResource;

class SalesOrderLineResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product' => ProductResource::make($this->product),
            'warehouse_id' => $this->warehouse_id ?? $this->salesOrder?->warehouse_id,
            // Named, where the line's warehouse was loaded, so a screen need not look it up from the id.
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse ? ['id' => $this->warehouse->id, 'name' => $this->warehouse->name] : null),
            'batch_no' => $this->batch_no,
            'qty' => $this->qty,
            'unit' => $this->unit,
            'unit_id' => $this->unit_id,
            'base_qty' => $this->base_qty,
            'is_gift' => (bool) $this->is_gift,
            'unit_price' => $this->unit_price,
            'discount_pct' => $this->discount_pct,
            'free_qty' => $this->free_qty,
            'subtotal' => $this->subtotal,
            // The warehouse's word on this item: pending, ready, or short (with a note on how much is there).
            'fulfilment_status' => $this->fulfilment_status,
            'fulfilment_note' => $this->fulfilment_note,
            'fulfilment_by' => $this->whenLoaded('fulfilmentBy', fn () => UserResource::make($this->fulfilmentBy)),
            'fulfilment_at' => $this->fulfilment_at?->toIso8601String(),
            // Only on an invoice's lines: how many of this line's units can still be returned.
            'returnable_qty' => $this->whenHas('returnable_qty'),
            // On an order's or invoice's lines once the stock has left: the batches it was drawn from, and whether any is older
            // than the newest stock. What a batch cost is for the administrator only, as everywhere else.
            'from_old_batch' => $this->whenHas('batches_used', fn (array $batches) => in_array(true, array_column($batches, 'is_old_batch'), true)),
            'batches' => $this->whenHas('batches_used', fn (array $batches) => $request->user()?->hasRole('Administrator') ? $batches : array_map(fn (array $batch) => Arr::except($batch, 'cost_per_carton'), $batches)),
        ];
    }
}
