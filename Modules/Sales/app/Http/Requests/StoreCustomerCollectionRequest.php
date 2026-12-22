<?php

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Accounting\Support\PaymentMethods;
use Modules\Sales\Models\Collection;

class StoreCustomerCollectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Collection::class);
    }

    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'min:0.01'],
            // How the customer paid, from GET /collections/payment-methods; the money goes to that method's account. Left out, the company's cash method.
            'payment_method_id' => ['nullable', 'string', PaymentMethods::rule($this->user()->tenant_id)],
            'reference' => ['nullable', 'string', 'max:255'],
            // Left out, the payment is dated the day it is entered.
            'payment_date' => ['sometimes', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
