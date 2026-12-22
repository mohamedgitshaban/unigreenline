<?php

namespace Modules\Sales\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Accounting\Support\PaymentMethods;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\Invoice;

class StoreCollectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Collection::class);
    }

    public function rules(): array
    {
        $tenantId = $this->user()->tenant_id;

        return [
            // The collection form picks the customer first, then one of his invoices; when it says who the customer is,
            // the invoice has to be his.
            'customer_id' => ['sometimes', 'string', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'invoice_id' => ['required', 'string', Rule::exists('invoices', 'id')->where('tenant_id', $tenantId)],
            'amount' => ['required', 'numeric', 'min:0.01'],
            // How the customer paid, from GET /collections/payment-methods; the money goes to that method's account. Left out, the company's cash method.
            'payment_method_id' => ['nullable', 'string', PaymentMethods::rule($tenantId)],
            'reference' => ['nullable', 'string', 'max:255'],
            'payment_date' => ['sometimes', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || ! $this->filled('customer_id')) {
                return;
            }

            $belongsToCustomer = Invoice::query()
                ->whereKey($this->input('invoice_id'))
                ->where('customer_id', $this->input('customer_id'))
                ->exists();

            if (! $belongsToCustomer) {
                $validator->errors()->add('invoice_id', __('sales.validation.invoice_not_customers'));
            }
        }];
    }
}
