<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Exceptions\UnknownAccountCodeException;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Accounting\Support\JournalLabel;
use Modules\Accounting\Support\PaymentMethods;
use Modules\Core\Models\User;
use Modules\Core\Services\AuditLogService;
use Modules\Core\Support\BusinessDate;
use Modules\Sales\Exceptions\InvalidCollectionAmountException;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\Invoice;

/**
 * Records a payment against an invoice (spec §5.5): rejects if the amount
 * is not positive, exceeds the invoice's remaining balance, or the invoice
 * is already fully paid; otherwise updates the invoice, decrements the
 * customer's AR balance (floored at 0), and auto-posts the journal entry
 * (§5.3) — all atomically.
 *
 * What a sales rep collects is not the company's money until finance says it received it: the invoice and the
 * customer's balance are settled at once, but the collection is pending and the money sits in "Collections Held by
 * Sales Reps" (1130) instead of the cash or bank account. A collection taken by someone who can confirm collections
 * themselves (finance, an administrator), by no one in particular (an import), or that brings in no money (a discount)
 * needs no confirmation.
 */
class CreateCollectionService
{
    public function __construct(
        private readonly JournalPostingService $journalPosting,
        private readonly AuditLogService $auditLog,
        private readonly CollectionConfirmationNotifier $notifier,
    ) {}

    /**
     * `payment_method_id` is how the customer paid (GET /collections/payment-methods): the money goes to that method's
     * account, and with none named it is the company's cash method. `debit_account_code` is for a settlement that
     * brings in no money (a discount or free goods given against the invoice): the entry then debits that account and
     * the collection has no payment method.
     *
     * @param  array{invoice_id: string, amount: float, payment_method_id?: ?string, reference?: ?string, payment_date?: ?string, notes?: ?string, collected_by?: ?string, debit_account_code?: ?string, actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $data
     */
    public function create(array $data): Collection
    {
        $invoice = Invoice::findOrFail($data['invoice_id']);
        $amount = (float) $data['amount'];

        if ($amount <= 0) {
            throw new InvalidCollectionAmountException(__('sales.errors.collection_amount_positive'));
        }

        if ($invoice->status === 'paid') {
            throw new InvalidCollectionAmountException(__('sales.errors.invoice_fully_paid'));
        }

        if ($amount > (float) $invoice->balance) {
            throw new InvalidCollectionAmountException(__('sales.errors.collection_exceeds_balance'));
        }

        return DB::transaction(function () use ($invoice, $amount, $data) {
            [$method, $account] = $this->methodAndAccount($invoice, $data);
            $pending = $this->needsFinanceConfirmation($data);

            $newPaid = round((float) $invoice->paid + $amount, 2);
            // What a return already took off the invoice stays off: the balance is what is billed less paid less returned.
            $newBalance = round((float) $invoice->total - $newPaid - (float) $invoice->returned_total, 2);

            $invoice->update([
                'paid' => $newPaid,
                'balance' => $newBalance,
                'status' => $newBalance <= 0 ? 'paid' : 'partial',
            ]);

            // A cash invoice never raised the customer's balance, so collecting it must not lower what he owes on credit.
            if (! $invoice->isCashSale()) {
                $invoice->customer()->update([
                    'balance' => max(0, (float) $invoice->customer->balance - $amount),
                ]);
            }

            $collection = Collection::create([
                'tenant_id' => $invoice->tenant_id,
                'invoice_id' => $invoice->id,
                'customer_id' => $invoice->customer_id,
                'account_id' => $account->id,
                'payment_method_id' => $method?->id,
                'collected_by' => $data['collected_by'] ?? null,
                'amount' => $amount,
                'status' => $pending ? Collection::STATUS_PENDING : Collection::STATUS_CONFIRMED,
                'reference' => $data['reference'] ?? null,
                'payment_date' => $data['payment_date'] ?? BusinessDate::todayString(),
                'notes' => $data['notes'] ?? null,
            ]);

            $collection->setRelation('account', $account);
            $collection->setRelation('paymentMethod', $method);

            $this->journalPosting->post(
                $invoice->tenant_id,
                $collection->id,
                new JournalLabel('accounting.journal.collection_received', ['collection' => $collection->number ?? $collection->id, 'invoice' => $invoice->number ?? $invoice->id], 'collection'),
                [
                    ['account_code' => $pending ? ConfirmCollectionService::HELD_ACCOUNT : $account->code, 'debit' => $amount],
                    ['account_code' => '1200', 'credit' => $amount],
                ],
                $data['actor_id'] ?? null,
                // A payment dated in the past belongs in the books on that day, not on the day it was typed in.
                isset($data['payment_date']) ? Carbon::parse($data['payment_date']) : null,
            );

            $this->auditLog->record([
                'module' => 'sales',
                'entity_type' => 'Collection',
                'entity_id' => $collection->id,
                'operation' => 'INSERT',
                'user_id' => $data['actor_id'] ?? null,
                'user_name' => $data['actor_name'] ?? null,
                'tenant_id' => $invoice->tenant_id,
                'new_values' => ['invoice_id' => $invoice->id, 'amount' => (string) $amount],
                'ip_address' => $data['ip_address'] ?? null,
            ]);

            if ($pending) {
                $this->notifier->askFinance($collection);
            }

            return $collection;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function needsFinanceConfirmation(array $data): bool
    {
        if (! empty($data['debit_account_code']) || empty($data['collected_by'])) {
            return false;
        }

        $collector = User::query()->find($data['collected_by']);

        return $collector !== null && ! $collector->can('collections.confirm');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: ?PaymentMethod, 1: Account}
     */
    private function methodAndAccount(Invoice $invoice, array $data): array
    {
        if (! empty($data['debit_account_code'])) {
            $account = Account::query()->where('tenant_id', $invoice->tenant_id)->where('code', $data['debit_account_code'])->first()
                ?? throw new UnknownAccountCodeException($data['debit_account_code']);

            return [null, $account];
        }

        $method = PaymentMethods::resolve($invoice->tenant_id, $data['payment_method_id'] ?? null);

        return [$method, $method->account];
    }
}
