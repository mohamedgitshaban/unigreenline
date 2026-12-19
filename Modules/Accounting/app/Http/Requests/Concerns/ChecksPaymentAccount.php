<?php

namespace Modules\Accounting\Http\Requests\Concerns;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Modules\Accounting\Models\Account;

/**
 * A payment method's account is one money moves through — an active asset account: the system Cash and Bank accounts
 * or a till, bank or wallet the company added. The other system accounts (receivables, inventory...) are not.
 */
trait ChecksPaymentAccount
{
    protected function paymentAccountRule(string $tenantId): Exists
    {
        return Rule::exists('chart_of_accounts', 'id')
            ->where('tenant_id', $tenantId)
            ->where('type', 'Asset')
            ->where('active', true)
            ->where(fn ($query) => $query->whereNotIn('code', array_diff(Account::SYSTEM_CODES, Account::PAYMENT_CODES)));
    }
}
