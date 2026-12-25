<?php

namespace Modules\CRM\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\UserResource;

class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'sales_rep' => UserResource::make($this->salesRep),
            'name' => $this->name,
            'type' => $this->type,
            'classification' => $this->classification,
            'phone' => $this->phone,
            'email' => $this->email,
            'governorate' => $this->governorate,
            'province' => $this->province,
            'city' => $this->city,
            'area' => $this->area,
            'address' => $this->address,
            'credit_limit' => $this->credit_limit,
            'pay_terms' => $this->pay_terms,
            'credit_days' => $this->credit_days,
            // What the customer owes on credit invoices.
            'balance' => $this->balance,
            // What is waiting to be collected on cash invoices (not part of `balance`).
            'awaiting_collection' => $this->whenHas('awaiting_collection', fn ($amount) => number_format((float) $amount, 2, '.', '')),
            // What the company owes the customer: credit from goods returned on invoices that were already paid.
            'credit_balance' => $this->credit_balance,
            'status' => $this->status,
            // Paginated at GET /customers/{id}/visits, /orders and /invoices.
            // orders/invoices aren't Eloquent relations on this model (Sales
            // already depends on CRM for Customer; the reverse would create
            // a cycle) — the controller selects those two counts as subqueries.
            'visits_count' => $this->whenCounted('visits'),
            'orders_count' => $this->whenCounted('orders'),
            'invoices_count' => $this->whenCounted('invoices'),
        ];
    }
}
