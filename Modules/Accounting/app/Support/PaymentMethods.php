<?php

namespace Modules\Accounting\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Modules\Accounting\Exceptions\NoPaymentMethodException;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\PaymentMethod;

/**
 * The one place that answers "which payment method?": the method a request names, or — when it names none — the
 * company's cash method. Seeded for a new company next to its chart of accounts.
 */
class PaymentMethods
{
    /**
     * Gives a company the methods every company starts with, on its Cash and Bank accounts. Safe to repeat: a method
     * that exists is left alone, and one whose account is missing is skipped.
     */
    public static function seedDefaults(string $tenantId): void
    {
        $accounts = Account::query()->where('tenant_id', $tenantId)->pluck('id', 'code');

        foreach (PaymentMethod::DEFAULTS as $default) {
            if (isset($accounts[$default['account']])) {
                PaymentMethod::query()->firstOrCreate(
                    ['tenant_id' => $tenantId, 'name' => $default['name']],
                    ['account_id' => $accounts[$default['account']], 'kind' => $default['kind'], 'active' => true],
                );
            }
        }
    }

    /** The method a payment takes when none is named: the oldest active cash one. */
    public static function default(string $tenantId): PaymentMethod
    {
        return PaymentMethod::query()
            ->with('account')
            ->where('tenant_id', $tenantId)
            ->where('kind', PaymentMethod::KIND_CASH)
            ->where('active', true)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first() ?? throw new NoPaymentMethodException;
    }

    /** The method with this id, or the default one when none is named. */
    public static function resolve(string $tenantId, ?string $id): PaymentMethod
    {
        if ($id === null || $id === '') {
            return self::default($tenantId);
        }

        return PaymentMethod::query()->with('account')->where('tenant_id', $tenantId)->findOrFail($id);
    }

    /**
     * The active method a spreadsheet cell names: by name, or by the older words `cash` and `bank` (the Cash and Bank
     * Transfer methods). A standard name the company no longer has (Cheque, Credit Card...) falls back to its first
     * method of the same kind. Null when nothing matches.
     */
    public static function named(string $tenantId, string $name): ?PaymentMethod
    {
        $name = trim($name);
        $name = ['cash' => 'Cash', 'bank' => 'Bank Transfer'][strtolower($name)] ?? $name;

        $methods = PaymentMethod::query()->with('account')->where('tenant_id', $tenantId)->where('active', true)->orderBy('created_at')->orderBy('id')->get();
        $kind = collect(PaymentMethod::DEFAULTS)->first(fn (array $default) => strcasecmp($default['name'], $name) === 0)['kind'] ?? null;

        return $methods->first(fn (PaymentMethod $method) => strcasecmp($method->name, $name) === 0)
            ?? ($kind === null ? null : $methods->first(fn (PaymentMethod $method) => $method->kind === $kind));
    }

    /** Validation rule: the id of one of the company's active payment methods. */
    public static function rule(string $tenantId): Exists
    {
        return Rule::exists('payment_methods', 'id')->where('tenant_id', $tenantId)->where('active', true);
    }
}
