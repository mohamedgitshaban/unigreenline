<?php

namespace Modules\Inventory\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Inventory\Models\StockMovement;

class StockMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var StockMovement $this */
        return [
            'id' => $this->id,
            'occurred_at' => $this->occurred_at->toIso8601String(),
            'direction' => $this->direction(),
            // What it moved in the smallest unit (negative when stock left): the figure to add up. The carton and
            // loose-pack changes below are for showing it, and do not add up on their own.
            'qty_base' => $this->baseQty(),
            'qty_cartons' => $this->qty_cartons,
            'qty_packs' => $this->qty_packs,
            'unit_qty' => $this->unit_qty === null ? null : (float) $this->unit_qty,
            'unit' => $this->unitPayload(),
            'type' => $this->type,
            'type_label' => StockMovement::label($this->type),
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse ? ['id' => $this->warehouse->id, 'name' => $this->warehouse->name] : null),
            'product' => $this->whenLoaded('product', fn () => $this->product ? ['id' => $this->product->id, 'name' => $this->product->name, 'sku' => $this->product->sku] : null),
            'batch_no' => $this->batch_no,
            'is_free_gift' => $this->is_free_gift,
            'counterpart_warehouse' => $this->whenLoaded('counterpartWarehouse', fn () => $this->counterpartWarehouse ? ['id' => $this->counterpartWarehouse->id, 'name' => $this->counterpartWarehouse->name] : null),
            'reference_type' => $this->reference_type,
            'reference_id' => $this->reference_id,
            'user' => $this->whenLoaded('user', fn () => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null),
            'notes' => $this->notes,
            // What the stock cost is shown only to those who see batch costs (the same rule as the batches).
            'unit_cost' => $this->when($request->user()?->hasRole('Administrator'), fn () => $this->unit_cost),
        ];
    }

    /**
     * The unit the order was placed in. A pack-level movement that names no unit (a legacy `Pack` line) is shown
     * in packs; a movement of whole cartons only has none.
     *
     * @return array{id: ?string, name: ?string}|null
     */
    private function unitPayload(): ?array
    {
        /** @var StockMovement $this */
        if ($this->unit_id !== null) {
            return ['id' => $this->unit_id, 'name' => $this->unit?->name];
        }

        return $this->unit_qty === null ? null : ['id' => null, 'name' => 'Pack'];
    }
}
