<?php

namespace Modules\Sales\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\CRM\Http\Resources\CustomerResource;

class InvoiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'sales_order' => SalesOrderResource::make($this->salesOrder),
            'customer' => CustomerResource::make($this->customer),
            'issued_date' => $this->issued_date->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'subtotal' => $this->subtotal,
            'tax_amount' => $this->tax_amount,
            'shipping_amount' => $this->shipping_amount,
            'total' => $this->total,
            'paid' => $this->paid,
            'returned_total' => $this->returned_total,
            'balance' => $this->balance,
            'status' => $this->status,
            // A cash customer's invoice: open until collected, never overdue, and not counted as debt.
            'is_cash' => (bool) $this->is_cash,
            'awaiting_collection' => (bool) $this->is_cash && in_array($this->status, ['outstanding', 'partial'], true) && (float) $this->balance > 0,
            // Invoices have no line items of their own — they mirror the
            // originating sales order's lines (spec has no invoice_lines table).
            // Paginated at GET /invoices/{id}/lines and /invoices/{id}/collections.
            'lines_count' => $this->whenCounted('lines'),
            'collections_count' => $this->whenCounted('collections'),
            // On one invoice's own page: the payments that settled it, oldest first.
            'collections' => $this->whenLoaded('collections', fn () => $this->collections->sortBy('payment_date')->values()->map(fn ($collection) => [
                'id' => $collection->id,
                'number' => $collection->number,
                'amount' => $collection->amount,
                'method' => $collection->method,
                'reference' => $collection->reference,
                'payment_date' => $collection->payment_date->toDateString(),
            ])),
        ];
    }
}
