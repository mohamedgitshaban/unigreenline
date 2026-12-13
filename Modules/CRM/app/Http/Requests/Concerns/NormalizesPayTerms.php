<?php

namespace Modules\CRM\Http\Requests\Concerns;

use Modules\CRM\Support\PaymentTerms;

/**
 * Reads whatever was typed as pay terms down to Cash or Credit before validation, taking the days from the words
 * ("Net 45") unless `credit_days` was sent on its own. Words that mean neither are left alone, so the rule refuses them.
 */
trait NormalizesPayTerms
{
    protected function prepareForValidation(): void
    {
        $words = $this->input('pay_terms');

        if (! is_string($words) || trim($words) === '' || ($parsed = PaymentTerms::parse($words)) === null) {
            return;
        }

        $this->merge(['pay_terms' => $parsed['terms']] + ($parsed['days'] !== null && ! $this->has('credit_days') ? ['credit_days' => $parsed['days']] : []));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['pay_terms.in' => 'Pay terms must be Cash or Credit.'];
    }
}
