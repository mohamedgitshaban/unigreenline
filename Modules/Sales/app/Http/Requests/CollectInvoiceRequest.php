<?php

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Sales\Models\Collection;
use Modules\Sales\Support\PaymentAccounts;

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
            'method' => ['sometimes', Rule::in(Collection::METHODS)],
            // Where the money goes: an asset account of the chart that accepts payments (GET /collections/payment-methods).
            'account_id' => ['nullable', 'string', PaymentAccounts::rule($this->user()->tenant_id)],
            'reference' => ['nullable', 'string', 'max:255'],
            'payment_date' => ['sometimes', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
