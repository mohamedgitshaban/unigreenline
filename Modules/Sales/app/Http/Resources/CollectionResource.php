<?php

namespace Modules\Sales\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Accounting\Http\Resources\PaymentMethodResource;
use Modules\Core\Http\Resources\UserResource;
use Modules\CRM\Http\Resources\CustomerResource;

class CollectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'invoice' => InvoiceResource::make($this->invoice),
            'customer' => CustomerResource::make($this->customer),
            'collected_by' => UserResource::make($this->collectedBy),
            'amount' => $this->amount,
            'payment_method' => $this->whenLoaded('paymentMethod', fn () => PaymentMethodResource::summary($this->paymentMethod)),
            'account' => $this->whenLoaded('account', fn () => $this->account ? [
                'id' => $this->account->id,
                'code' => $this->account->code,
                'name' => $this->account->name,
            ] : null),
            'reference' => $this->reference,
            'payment_date' => $this->payment_date->toDateString(),
            'notes' => $this->notes,
        ];
    }
}
