<?php

namespace Modules\Accounting\Http\Requests\Concerns;

use Illuminate\Validation\Validator;
use Modules\Accounting\Models\Account;

/**
 * An account can be marked as one money is received into (a till, a bank, a wallet) only if it is an asset account;
 * the system accounts other than Cash and Bank are not, and Cash and Bank always are.
 */
trait ChecksPaymentFlag
{
    protected function checkPaymentFlag(Validator $validator, string $type, string $code, bool $acceptsPayments): void
    {
        if ($acceptsPayments && $type !== 'Asset') {
            $validator->errors()->add('accepts_payments', 'Only an asset account can accept payments.');
        } elseif ($acceptsPayments && in_array($code, Account::SYSTEM_CODES, true) && ! in_array($code, Account::PAYMENT_CODES, true)) {
            $validator->errors()->add('accepts_payments', 'This system account is not one that money is received into.');
        } elseif ($this->has('accepts_payments') && ! $acceptsPayments && in_array($code, Account::PAYMENT_CODES, true)) {
            $validator->errors()->add('accepts_payments', 'The Cash and Bank accounts always accept payments.');
        }
    }
}
