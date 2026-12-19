<?php

namespace Modules\Accounting\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Accounting\Models\PaymentMethod;

class PaymentMethodResource extends JsonResource
{
    /**
     * The short form other documents carry (a collection, an invoice, an expense...): which method, not its account.
     *
     * @return array{id: string, name: string, kind: string}|null
     */
    public static function summary(?PaymentMethod $method): ?array
    {
        return $method === null ? null : ['id' => $method->id, 'name' => $method->name, 'kind' => $method->kind];
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'kind' => $this->kind,
            'active' => $this->active,
            'is_cash' => $this->isCash(),
            // The account a payment by this method moves through.
            'account' => $this->whenLoaded('account', fn () => $this->account === null ? null : [
                'id' => $this->account->id,
                'code' => $this->account->code,
                'name' => $this->account->name,
            ]),
            // Set on the pick-list: the method a payment takes when none is named.
            'default' => $this->when(isset($this->resource->default), fn () => (bool) $this->resource->default),
        ];
    }
}
