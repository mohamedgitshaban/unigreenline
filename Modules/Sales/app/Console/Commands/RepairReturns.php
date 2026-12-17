<?php

namespace Modules\Sales\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Core\Models\Tenant;
use Modules\Core\Support\BusinessDate;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\CustomerCredit;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\ReturnRecord;

/**
 * Puts right the returns that were booked before a return was held to what its invoice billed and to what the
 * customer still owed on it. Two things went wrong then, and both are found from the invoice:
 *
 *  - Credited beyond what the invoice billed (a return on a free-goods invoice, say): the receivable and the revenue
 *    it took back were never there, so they are put back (Dr 1200 / Cr 4100) and the invoice's `returned_total` is
 *    brought down to its total.
 *  - Credited against money the customer had already paid: that part is not a lower receivable but credit the customer
 *    has with us, so it is moved from receivables to Customer Credits (Dr 1200 / Cr 2500), recorded as a customer
 *    credit, and added to `credit_balance`.
 *
 * Without --apply nothing is written: it lists what it would do. Running it twice does nothing the second time. A
 * non-cash customer whose balance is too low to take the correction back (the old code never let a balance go below
 * zero, so the figure cannot be known) is left for a person to look at.
 */
class RepairReturns extends Command
{
    private const ROUNDING = 0.05;

    protected $signature = 'returns:repair
        {--apply : Post the corrections (without it, only list them)}
        {--tenant= : Slug of the company (default: every company)}';

    protected $description = 'Move returns booked beyond an invoice (or against what was paid) to where they belong; lists them unless --apply';

    public function handle(JournalPostingService $journal): int
    {
        $apply = (bool) $this->option('apply');
        $tenants = Tenant::query()->when($this->option('tenant'), fn ($query, $slug) => $query->where('slug', $slug))->get();
        $rows = [];
        $done = 0;

        foreach ($tenants as $tenant) {
            $invoiceIds = ReturnRecord::query()->where('tenant_id', $tenant->id)->whereNotNull('invoice_id')->distinct()->pluck('invoice_id');

            foreach (Invoice::query()->where('tenant_id', $tenant->id)->whereIn('id', $invoiceIds)->where('status', '!=', 'void')->orderBy('number')->get() as $invoice) {
                $fix = $this->fixFor($invoice);

                if ($fix === null) {
                    continue;
                }

                $customer = Customer::query()->find($invoice->customer_id);
                $undoesDeduction = ! $invoice->is_cash && $customer !== null;
                $tooLow = $undoesDeduction && (float) $customer->balance + self::ROUNDING < $fix['beyond_billed'] + $fix['customer_credit'];

                $rows[] = [
                    $invoice->number, $customer?->name, $invoice->total, $invoice->paid, $invoice->returned_total,
                    number_format($fix['beyond_billed'], 2, '.', ''), number_format($fix['customer_credit'], 2, '.', ''),
                    $tooLow ? 'check by hand' : ($apply ? 'repaired' : 'would repair'),
                ];

                if ($apply && ! $tooLow) {
                    DB::transaction(fn () => $this->repair($journal, $invoice, $customer, $fix, $undoesDeduction));
                    $done++;
                }
            }
        }

        if ($rows === []) {
            $this->info('Every return agrees with its invoice: nothing to repair.');

            return self::SUCCESS;
        }

        $this->table(['Invoice', 'Customer', 'Total', 'Paid', 'Returned', 'Beyond billed', 'To customer credit', ''], $rows);
        $this->line($apply ? "Repaired {$done} invoice(s)." : 'Nothing was written: run again with --apply to post these.');

        return self::SUCCESS;
    }

    /**
     * What is wrong on this invoice, or null when its returns are right.
     *
     * @return array{beyond_billed: float, customer_credit: float, reference: string}|null
     */
    private function fixFor(Invoice $invoice): ?array
    {
        $reference = 'REPAIR-'.$invoice->number;
        $credited = (float) $invoice->returned_total;
        $beyondBilled = round(max(0, $credited - (float) $invoice->total), 2);
        $againstPaid = round(max(0, (float) $invoice->paid + ($credited - $beyondBilled) - (float) $invoice->total), 2);

        $returnNumbers = ReturnRecord::query()->where('invoice_id', $invoice->id)->pluck('number')->all();
        $alreadyCredited = (float) CustomerCredit::query()
            ->where('customer_id', $invoice->customer_id)
            ->whereIn('reference', [...$returnNumbers, $reference])
            ->sum('amount');
        $customerCredit = round(max(0, $againstPaid - $alreadyCredited), 2);

        if ($beyondBilled <= self::ROUNDING) {
            $beyondBilled = 0.0;
        }

        if ($customerCredit <= self::ROUNDING) {
            $customerCredit = 0.0;
        }

        return $beyondBilled === 0.0 && $customerCredit === 0.0
            ? null
            : ['beyond_billed' => $beyondBilled, 'customer_credit' => $customerCredit, 'reference' => $reference];
    }

    /**
     * @param  array{beyond_billed: float, customer_credit: float, reference: string}  $fix
     */
    private function repair(JournalPostingService $journal, Invoice $invoice, ?Customer $customer, array $fix, bool $undoesDeduction): void
    {
        if ($fix['beyond_billed'] > 0) {
            $journal->post($invoice->tenant_id, $fix['reference'], "Takes back a return credited beyond what invoice {$invoice->number} billed", [
                ['account_code' => '1200', 'debit' => $fix['beyond_billed']],
                ['account_code' => '4100', 'credit' => $fix['beyond_billed']],
            ]);

            $invoice->forceFill(['returned_total' => round((float) $invoice->returned_total - $fix['beyond_billed'], 2)])->save();
        }

        if ($fix['customer_credit'] > 0) {
            $journal->post($invoice->tenant_id, $fix['reference'], "Moves goods returned after payment on invoice {$invoice->number} from receivables to customer credit", [
                ['account_code' => '1200', 'debit' => $fix['customer_credit']],
                ['account_code' => '2500', 'credit' => $fix['customer_credit']],
            ]);

            CustomerCredit::create([
                'tenant_id' => $invoice->tenant_id,
                'customer_id' => $invoice->customer_id,
                'amount' => $fix['customer_credit'],
                'method' => 'Other',
                'reference' => $fix['reference'],
                'payment_date' => BusinessDate::todayString(),
                'notes' => "Credit for goods returned on invoice {$invoice->number} after it was paid.",
            ]);

            Customer::query()->whereKey($invoice->customer_id)->increment('credit_balance', $fix['customer_credit']);
        }

        if ($undoesDeduction && $customer !== null) {
            Customer::query()->whereKey($customer->id)->increment('balance', $fix['beyond_billed'] + $fix['customer_credit']);
        }
    }
}
