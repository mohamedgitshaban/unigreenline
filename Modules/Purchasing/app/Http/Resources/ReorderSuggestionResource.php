<?php

namespace Modules\Purchasing\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product from ReorderSuggestionService::query(), with the cartons on hand and on order it was selected with.
 */
class ReorderSuggestionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $onHand = (int) $this->on_hand_cartons;
        $onOrder = (int) $this->on_order_cartons;
        $minimum = (int) $this->min_stock_cartons;

        return [
            'product' => ['id' => $this->id, 'name' => $this->name, 'sku' => $this->sku, 'brand' => $this->brand],
            'supplier' => $this->supplier !== null ? ['id' => $this->supplier->id, 'name' => $this->supplier->name] : null,
            'lead_time_days' => $this->lead_time_days,
            'min_stock_cartons' => $minimum,
            'on_hand_cartons' => $onHand,
            'on_order_cartons' => $onOrder,
            'suggested_cartons' => max(0, $minimum - $onHand - $onOrder),
            'covered_by_open_orders' => $onHand + $onOrder >= $minimum,
        ];
    }
}
