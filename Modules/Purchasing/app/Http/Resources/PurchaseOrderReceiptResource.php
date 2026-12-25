<?php

namespace Modules\Purchasing\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A received purchase order as the warehouse that received it may see it: where it stands and nothing about what it
 * cost or who supplied it (costs stay with the people who handle purchasing).
 */
class PurchaseOrderReceiptResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'po_number' => $this->po_number,
            'status' => $this->status,
            'stock_added' => $this->stock_added,
            'received_date' => $this->received_date?->toDateString(),
            'warehouse' => ['id' => $this->warehouse->id, 'name' => $this->warehouse->name],
        ];
    }
}
