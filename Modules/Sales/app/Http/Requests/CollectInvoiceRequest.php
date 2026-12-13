<?php

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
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
            'method' => ['sometimes', Rule::in(['Cash', 'Bank Transfer', 'Cheque', 'Credit Card', 'Other'])],
            'reference' => ['nullable', 'string', 'max:255'],
            'payment_date' => ['sometimes', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
