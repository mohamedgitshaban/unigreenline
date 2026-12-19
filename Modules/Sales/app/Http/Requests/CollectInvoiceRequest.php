<?php

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Accounting\Support\PaymentMethods;
use Modules\Sales\Models\Collection;

/**
 * Everything is optional: left out, the whole remaining balance is collected in cash today.
 */
class CollectInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Collection::class);
    }

    public function rules(): array
    {
        return [
            'amount' => ['sometimes', 'numeric', 'min:0.01'],
            // From GET /collections/payment-methods; left out, the company's cash method.
            'payment_method_id' => ['sometimes', 'nullable', 'string', PaymentMethods::rule($this->user()->tenant_id)],
            'reference' => ['nullable', 'string', 'max:255'],
            'payment_date' => ['sometimes', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
