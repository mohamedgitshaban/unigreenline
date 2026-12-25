<?php

namespace Modules\Core\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A phone number as people write it: digits (Arabic-Indic ones too), optionally with a leading +, spaces, dashes,
 * dots or brackets between them, and at least three digits. Letters are refused.
 */
class PhoneNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/^\+?[\p{N}\s\-().]{3,30}$/u', $value) || preg_match_all('/\p{N}/u', $value) < 3) {
            $fail(__('core.validation.phone_number'));
        }
    }
}
