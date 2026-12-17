<?php

namespace Modules\Sales\Support;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Modules\Accounting\Exceptions\UnknownAccountCodeException;
use Modules\Accounting\Models\Account;
use Modules\Sales\Models\Collection;

/**
 * The chart accounts a collection can be paid into: the active asset accounts marked as accepting payments (the
 * system Cash and Bank accounts, plus any till, bank or wallet the company adds). A payment names one of them, or —
 * when it names none — Cash goes to the Cash account and every other method to the Bank account.
 */
class PaymentAccounts
{
    /** The account a payment with no account named goes to, by its method. */
    public const CASH_CODE = '1110';

    public const BANK_CODE = '1120';

    /**
     * @return EloquentCollection<int, Account>
     */
    public static function forTenant(string $tenantId): EloquentCollection
    {
        return Account::query()
            ->where('tenant_id', $tenantId)
            ->where('type', 'Asset')
            ->where('active', true)
            ->where('accepts_payments', true)
            ->orderBy('code')
            ->get();
    }

    /** Validation rule: the id of one of the tenant's payment accounts. */
    public static function rule(string $tenantId): Exists
    {
        return Rule::exists('chart_of_accounts', 'id')
            ->where('tenant_id', $tenantId)
            ->where('type', 'Asset')
            ->where('active', true)
            ->where('accepts_payments', true);
    }

    /** The method a payment into this account is recorded as unless the request names one. */
    public static function methodFor(Account $account): string
    {
        return $account->code === self::CASH_CODE ? 'Cash' : 'Bank Transfer';
    }

    /**
     * The account a payment is booked to: the one named, else the one whose code the entry is to debit, else Cash or
     * Bank by method.
     *
     * @param  array{account_id?: ?string, debit_account_code?: ?string, method?: ?string}  $data
     */
    public static function resolve(string $tenantId, array $data): Account
    {
        $query = Account::query()->where('tenant_id', $tenantId);

        if (! empty($data['account_id'])) {
            return $query->findOrFail($data['account_id']);
        }

        $code = $data['debit_account_code'] ?? (($data['method'] ?? Collection::DEFAULT_METHOD) === 'Cash' ? self::CASH_CODE : self::BANK_CODE);

        return $query->where('code', $code)->first() ?? throw new UnknownAccountCodeException($code);
    }
}
