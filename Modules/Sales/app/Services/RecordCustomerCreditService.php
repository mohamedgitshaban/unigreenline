<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Accounting\Support\JournalLabel;
use Modules\Accounting\Support\PaymentMethods;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\CustomerCredit;

/**
 * Books money received from a customer that settles no invoice as credit on the customer's account: the
 * customer's credit balance goes up, and the entry is Dr the payment method's account (Cash, Bank...) / Cr Customer Credits (2500),
 * dated on the payment date.
 */
class RecordCustomerCreditService
{
    public function __construct(private readonly JournalPostingService $journalPosting) {}

    /**
     * @param  array{amount: float|int|string, reference?: ?string, payment_date: string, payment_method_id?: ?string, notes?: ?string, collected_by?: ?string, actor_id?: ?string}  $data
     */
    public function record(Customer $customer, array $data): CustomerCredit
    {
        $amount = round((float) $data['amount'], 2);
        $method = PaymentMethods::resolve($customer->tenant_id, $data['payment_method_id'] ?? null);

        return DB::transaction(function () use ($customer, $data, $amount, $method) {
            $credit = CustomerCredit::create([
                'tenant_id' => $customer->tenant_id,
                'customer_id' => $customer->id,
                'collected_by' => $data['collected_by'] ?? null,
                'amount' => $amount,
                'payment_method_id' => $method->id,
                'reference' => $data['reference'] ?? null,
                'payment_date' => $data['payment_date'],
                'notes' => $data['notes'] ?? null,
            ]);

            $customer->increment('credit_balance', $amount);

            $this->journalPosting->post(
                $customer->tenant_id,
                $credit->id,
                new JournalLabel('accounting.journal.customer_credit_received', ['customer' => $customer->name], 'customer_credit'),
                [
                    ['account_code' => $method->account->code, 'debit' => $amount],
                    ['account_code' => '2500', 'credit' => $amount],
                ],
                $data['actor_id'] ?? null,
                Carbon::parse($data['payment_date']),
            );

            return $credit;
        });
    }
}
