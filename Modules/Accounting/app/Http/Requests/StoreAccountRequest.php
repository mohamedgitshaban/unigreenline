<?php

namespace Modules\Accounting\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Accounting\Http\Requests\Concerns\ChecksPaymentFlag;
use Modules\Accounting\Models\Account;

class StoreAccountRequest extends FormRequest
{
    use ChecksPaymentFlag;

    public function authorize(): bool
    {
        return $this->user()->can('create', Account::class);
    }

    public function rules(): array
    {
        $tenantId = $this->user()->tenant_id;

        return [
            'code' => ['required', 'string', 'max:20', Rule::unique('chart_of_accounts')->where('tenant_id', $tenantId)],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(Account::TYPES)],
            'parent_id' => ['nullable', 'string', Rule::exists('chart_of_accounts', 'id')->where('tenant_id', $tenantId)],
            'active' => ['sometimes', 'boolean'],
            'accepts_payments' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isEmpty()) {
                $this->checkPaymentFlag($validator, $this->input('type'), $this->input('code'), $this->boolean('accepts_payments'));
            }
        }];
    }
}
