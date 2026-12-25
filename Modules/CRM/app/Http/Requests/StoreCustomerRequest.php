<?php

namespace Modules\CRM\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Core\Rules\PhoneNumber;
use Modules\Core\Support\DataScope;
use Modules\CRM\Http\Requests\Concerns\NormalizesPayTerms;
use Modules\CRM\Models\Customer;
use Modules\CRM\Support\PaymentTerms;

class StoreCustomerRequest extends FormRequest
{
    use NormalizesPayTerms;

    public function authorize(): bool
    {
        return $this->user()->can('create', Customer::class);
    }

    public function rules(): array
    {
        $tenantId = $this->user()->tenant_id;

        return [
            'sales_rep_id' => ['nullable', 'string', Rule::exists('users', 'id')->where('tenant_id', $tenantId)],
            'code' => ['nullable', 'string', 'max:40', Rule::unique('customers', 'code')->where('tenant_id', $tenantId)],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(['Clinic', 'Farm', 'Poultry', 'Distributor', 'Retailer', 'Other'])],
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
            'allow_duplicate' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $requested = $this->input('sales_rep_id');

                if ($requested && ! app(DataScope::class)->canAssignTo($this->user(), $requested)) {
                    $validator->errors()->add('sales_rep_id', __('crm.validation.customers_own_team_only'));
                }
            },
        ];
    }
}
