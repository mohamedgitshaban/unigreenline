<?php

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RejectCollectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('collections.reject');
    }

    public function rules(): array
    {
        return [
            // Why finance did not receive the money; shown to the rep who took it.
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
