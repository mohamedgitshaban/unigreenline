<?php

namespace Modules\Inventory\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InventoryBatchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'product' => ProductResource::make($this->whenLoaded('product')),
            'warehouse' => WarehouseResource::make($this->whenLoaded('warehouse')),
            'batch_no' => $this->batch_no,
            'mfg_date' => $this->mfg_date?->toDateString(),
            'exp_date' => $this->exp_date->toDateString(),
            'rcv_date' => $this->rcv_date->toDateString(),
            'qty_cartons' => $this->qty_cartons,
            'qty_packs' => $this->qty_packs,
            'cost_per_carton' => $this->when($request->user()?->hasRole('Administrator'), fn () => $this->cost_per_carton),
            'is_free_gift' => (bool) $this->is_free_gift,
            // On the batch lists: a newer receipt of this product is in the same warehouse, so what this batch cost may differ.
            'is_old_batch' => $this->whenHas('is_old_batch'),
            'source_po_id' => $this->source_po_id,
        ];
    }
}
