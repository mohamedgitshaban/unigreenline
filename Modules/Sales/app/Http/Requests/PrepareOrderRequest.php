<?php

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PrepareOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('order-preparations.prepare');
    }

    public function rules(): array
    {
        return [
            // Left out, every item of the order that is in the user's warehouses.
            'line_ids' => ['sometimes', 'array', 'min:1'],
            'line_ids.*' => ['string', 'distinct'],
        ];
    }
}
