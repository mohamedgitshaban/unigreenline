<?php

namespace Modules\CRM\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Rules\PhoneNumber;
use Modules\CRM\Http\Requests\Concerns\NormalizesPayTerms;
use Modules\CRM\Support\PaymentTerms;

class UpdateCustomerRequest extends FormRequest
{
    use NormalizesPayTerms;

    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('customer'));
    }

    public function rules(): array
    {
        $tenantId = $this->user()->tenant_id;

        return [
            'sales_rep_id' => ['nullable', 'string', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'code' => ['nullable', 'string', 'max:40', Rule::unique('customers', 'code')->where('tenant_id', $tenantId)->ignore($this->route('customer'))],
            'name' => ['sometimes', 'string', 'max:255'],
            'type' => ['sometimes', Rule::in(['Clinic', 'Farm', 'Poultry', 'Distributor', 'Retailer', 'Other'])],
            'classification' => ['sometimes', 'nullable', Rule::in(['A+', 'A', 'B', 'C'])],
            'phone' => ['nullable', 'string', 'max:50', new PhoneNumber],
            'email' => ['nullable', 'email', 'max:255'],
            'governorate' => ['nullable', 'string', 'max:255'],
            'province' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'area' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:1000'],
            // Left out or null, the customer has no credit limit: unlimited credit.
            'credit_limit' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            // Cash or Credit, however it is typed (see NormalizesPayTerms); `credit_days` is how long a credit customer has to pay.
            'pay_terms' => ['nullable', Rule::in([PaymentTerms::CASH, PaymentTerms::CREDIT])],
            'credit_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ];
    }
}
