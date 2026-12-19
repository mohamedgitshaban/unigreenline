<?php

namespace Modules\HR\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Accounting\Support\PaymentMethods;

class PayPayrollRunRequest extends FormRequest
{
    /**
     * The route's permission has already been checked; tenant ownership of the
     * record is checked by the controller.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // How the net pay is handed over, from GET /collections/payment-methods; the payment is credited to that method's account.
            'payment_method_id' => ['required', 'string', PaymentMethods::rule($this->user()->tenant_id)],
            'payment_date' => ['sometimes', 'date'],
        ];
    }
}
