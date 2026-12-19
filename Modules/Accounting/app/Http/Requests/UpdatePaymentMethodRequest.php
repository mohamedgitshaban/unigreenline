<?php

namespace Modules\Accounting\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Accounting\Http\Requests\Concerns\ChecksPaymentAccount;
use Modules\Accounting\Models\PaymentMethod;

class UpdatePaymentMethodRequest extends FormRequest
{
    use ChecksPaymentAccount;

    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('paymentMethod'));
    }

    public function rules(): array
    {
        $tenantId = $this->user()->tenant_id;

        return [
            'name' => ['sometimes', 'string', 'max:255', Rule::unique('payment_methods')->where('tenant_id', $tenantId)->ignore($this->route('paymentMethod'))],
            'kind' => ['sometimes', Rule::in(PaymentMethod::KINDS)],
            'account_id' => ['sometimes', 'string', $this->paymentAccountRule($tenantId)],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Payments with no method named go to the cash one, so the last active cash method can neither be retired nor
     * turned into another kind.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            /** @var PaymentMethod $method */
            $method = $this->route('paymentMethod');

            $staysCash = $this->input('kind', $method->kind) === PaymentMethod::KIND_CASH && $this->boolean('active', $method->active);

            if ($validator->errors()->isEmpty() && $method->isCash() && $method->active && ! $staysCash && $this->isTheOnlyCashMethod($method)) {
                $validator->errors()->add('kind', 'The company needs at least one active cash payment method.');
            }
        }];
    }

    private function isTheOnlyCashMethod(PaymentMethod $method): bool
    {
        return PaymentMethod::query()
            ->where('tenant_id', $method->tenant_id)
            ->where('kind', PaymentMethod::KIND_CASH)
            ->where('active', true)
            ->whereKeyNot($method->id)
            ->doesntExist();
    }
}
