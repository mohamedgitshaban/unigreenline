<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Services\JournalPostingService;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\CustomerCredit;

/**
 * Books money received from a customer that settles no invoice as credit on the customer's account: the
 * customer's credit balance goes up, and the entry is Dr Cash (1110) or Bank (1120) / Cr Customer Credits (2500),
 * dated on the payment date.
 */
class RecordCustomerCreditService
{
    public function __construct(private readonly JournalPostingService $journalPosting) {}

    /**
     * @param  array{amount: float|int|string, method: string, reference?: ?string, payment_date: string, notes?: ?string, collected_by?: ?string, actor_id?: ?string}  $data
     */
    public function record(Customer $customer, array $data): CustomerCredit
    {
        $amount = round((float) $data['amount'], 2);

        return DB::transaction(function () use ($customer, $data, $amount) {
            $credit = CustomerCredit::create([
                'tenant_id' => $customer->tenant_id,
                'customer_id' => $customer->id,
                'collected_by' => $data['collected_by'] ?? null,
                'amount' => $amount,
                'method' => $data['method'],
                'reference' => $data['reference'] ?? null,
                'payment_date' => $data['payment_date'],
                'notes' => $data['notes'] ?? null,
            ]);

            $customer->increment('credit_balance', $amount);

            $this->journalPosting->post(
                $customer->tenant_id,
                $credit->id,
                "Customer credit from {$customer->name}",
                [
                    ['account_code' => $data['method'] === 'Cash' ? '1110' : '1120', 'debit' => $amount],
                    ['account_code' => '2500', 'credit' => $amount],
                ],
                $data['actor_id'] ?? null,
                Carbon::parse($data['payment_date']),
            );

            return $credit;
        });
    }
}
