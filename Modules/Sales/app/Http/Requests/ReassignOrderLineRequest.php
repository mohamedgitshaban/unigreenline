<?php

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReassignOrderLineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('order-preparations.reassign');
    }

    public function rules(): array
    {
        return [
            'warehouse_id' => ['required', 'string', Rule::exists('warehouses', 'id')->where('tenant_id', $this->user()->tenant_id)],
        ];
    }
}
