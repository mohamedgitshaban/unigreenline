<?php

namespace Modules\Accounting\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Accounting\Http\Requests\Concerns\ChecksPaymentAccount;
use Modules\Accounting\Models\PaymentMethod;

class StorePaymentMethodRequest extends FormRequest
{
    use ChecksPaymentAccount;

    public function authorize(): bool
    {
        return $this->user()->can('create', PaymentMethod::class);
    }

    public function rules(): array
    {
        $tenantId = $this->user()->tenant_id;

        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('payment_methods')->where('tenant_id', $tenantId)],
            'kind' => ['required', Rule::in(PaymentMethod::KINDS)],
            // Every method is tied to the chart account its payments move through.
            'account_id' => ['required', 'string', $this->paymentAccountRule($tenantId)],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
