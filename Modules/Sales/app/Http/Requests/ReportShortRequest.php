<?php

namespace Modules\Sales\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReportShortRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('order-preparations.prepare');
    }

    public function rules(): array
    {
        return [
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.line_id' => ['required', 'string', 'distinct'],
            // What the warehouse has of it, or why it cannot be prepared; shown to the rep and the administrator.
            'lines.*.note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
