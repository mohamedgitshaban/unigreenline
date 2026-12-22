<?php

namespace Modules\Sales\Services;

use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Accounting\Support\JournalLabel;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Support\StockMovementContext;
use Modules\Sales\Exceptions\AdminOverrideException;
use Modules\Sales\Models\CustomerCredit;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\ReturnRecord;

/**
 * Takes a customer return's effects back, as if it had never been made: the goods it put back into stock come out
 * of their batches again, the invoice is owed (and has been returned against) as before, the customer owes what he
 * owed — or loses the credit the return gave him — and the credit note's journal entry is mirrored. The return
 * itself is left for the caller to remove. Refused when the stock it put back has been sold on since.
 *
 * What was credited to receivables and to customer credits is read off the return's own journal entry, which is
 * exactly what ProcessReturnService posted. The caller holds the transaction.
 */
class ReverseReturnService
{
    public function __construct(private readonly JournalPostingService $journalPosting) {}

    public function undo(ReturnRecord $return, ?string $actorId = null): void
    {
        if ($return->type === 'Purchase Return') {
            throw new AdminOverrideException(__('sales.errors.override_purchase_return'));
        }

        $entry = JournalEntry::query()
            ->where('tenant_id', $return->tenant_id)
            ->where('ref', $return->id)
            ->where('type', 'system')
            ->whereNull('reversed_at')
            ->with('lines')
            ->first();

        $creditedTo = fn (string $code): float => round((float) ($entry?->lines->where('account_code', $code)->sum('credit') ?? 0), 2);

        $this->takeStockBack($return);
        $this->reopenInvoice($return);
        $this->restoreCustomer($return, $creditedTo('1200'), $creditedTo('2500'));

        if ($entry !== null) {
            $this->mirror($entry, $return, $actorId);
        }
    }

    private function takeStockBack(ReturnRecord $return): void
    {
        $held = StockMovement::query()
            ->where('tenant_id', $return->tenant_id)
            ->where('reference_type', 'return')
            ->where('reference_id', $return->id)
            ->where('type', 'sale_return')
            ->selectRaw('batch_id, sum(qty_cartons) as cartons, sum(qty_packs) as packs')
            ->groupBy('batch_id')
            ->get();

        $touchedWarehouses = [];

        foreach ($held as $row) {
            $cartons = (int) $row->cartons;
            $packs = (int) $row->packs;

            if ($cartons <= 0 && $packs <= 0) {
                continue;
            }

            $batch = InventoryBatch::query()->whereKey($row->batch_id)->lockForUpdate()->first();

            if ($batch === null || $batch->freeCartons() < $cartons || $batch->qty_packs < $packs) {
                throw new AdminOverrideException(__('sales.errors.stock_used_since'));
            }

            StockMovementContext::run(
                ['type' => 'sale_return_cancel', 'reference_type' => 'return', 'reference_id' => $return->id],
                function () use ($batch, $cartons, $packs) {
                    $batch->qty_cartons -= $cartons;
                    $batch->qty_packs -= $packs;
                    $batch->save();
                },
            );

            $touchedWarehouses[$batch->warehouse_id] = true;
        }

        foreach (array_keys($touchedWarehouses) as $warehouseId) {
            Warehouse::find($warehouseId)?->recalculateStockValue();
        }
    }

    /**
     * A return applied to an invoice lowered what was owed on it and added to what had been returned against it.
     */
    private function reopenInvoice(ReturnRecord $return): void
    {
        $credit = round((float) $return->amount + (float) $return->tax_amount, 2);

        if ($return->invoice_id === null || $credit <= 0) {
            return;
        }

        $invoice = Invoice::query()->whereKey($return->invoice_id)->lockForUpdate()->first();

        if ($invoice === null || $invoice->status === 'void') {
            return;
        }

        $returned = max(0, round((float) $invoice->returned_total - $credit, 2));
        $balance = round((float) $invoice->total - (float) $invoice->paid - $returned, 2);

        $invoice->update([
            'returned_total' => $returned,
            'balance' => $balance,
            'status' => match (true) {
                $balance <= 0 => (float) $invoice->paid > 0 ? 'paid' : 'returned',
                (float) $invoice->paid > 0 => 'partial',
                default => 'outstanding',
            },
        ]);
    }

    /**
     * @param  float  $receivable  What the return took off what the customer owed.
     * @param  float  $heldCredit  What it gave him as credit instead, because he had already paid.
     */
    private function restoreCustomer(ReturnRecord $return, float $receivable, float $heldCredit): void
    {
        if ($return->customer_id === null) {
            return;
        }

        $customer = Customer::query()->whereKey($return->customer_id)->lockForUpdate()->first();

        if ($customer === null) {
            return;
        }

        // A cash invoice never raised the customer's balance, so goods returned against it never lowered it either.
        $onCashInvoice = $return->invoice_id !== null && Invoice::query()->whereKey($return->invoice_id)->whereNotNull('payment_method_id')->exists();

        if ($receivable > 0 && ! $onCashInvoice) {
            $customer->balance = round((float) $customer->balance + $receivable, 2);
        }

        if ($heldCredit > 0) {
            if ((float) $customer->credit_balance < $heldCredit) {
                throw new AdminOverrideException(__('sales.errors.credit_used_since'));
            }

            $customer->credit_balance = round((float) $customer->credit_balance - $heldCredit, 2);

            CustomerCredit::query()
                ->where('tenant_id', $return->tenant_id)
                ->where('customer_id', $return->customer_id)
                ->where('reference', $return->number)
                ->delete();
        }

        $customer->save();
    }

    private function mirror(JournalEntry $entry, ReturnRecord $return, ?string $actorId): void
    {
        $lines = $entry->lines->map(fn ($line) => array_filter([
            'account_code' => $line->account_code,
            'debit' => (float) $line->credit ?: null,
            'credit' => (float) $line->debit ?: null,
        ], fn ($value) => $value !== null))->all();

        $this->journalPosting->post(
            $return->tenant_id,
            $return->id,
            new JournalLabel('accounting.journal.sales_return_deleted', ['return' => $return->number ?? $return->id], 'return'),
            $lines,
            $actorId,
            null,
            'reversal',
            $entry->id,
        );

        $entry->update(['reversed_at' => now()]);
    }
}
