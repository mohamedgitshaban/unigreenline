<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Accounting\Support\JournalLabel;
use Modules\Core\Services\AuditLogService;
use Modules\Core\Support\BusinessDate;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Exceptions\InsufficientStockException;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Support\StockMovementContext;
use Modules\Purchasing\Models\Supplier;
use Modules\Sales\Exceptions\ReturnBatchNotFoundException;
use Modules\Sales\Models\CustomerCredit;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\ReturnRecord;
use Modules\Sales\Support\CartonCalculator;

/**
 * Records a return and moves stock accordingly (spec §5.9):
 *  - "Purchase Return" (going back to the supplier) always deducts from the
 *    matching batch — stock physically leaves, regardless of `restocked`.
 *  - The four customer-facing types (Sales Return/Damaged/Expired
 *    Return/Wrong Item) only move stock when `restocked` is true, adding
 *    back to the matching batch — false means it's written off, not
 *    returned to sellable stock.
 * Neither direction ever fabricates a batch: the returns table has no
 * expiry field, so the matching batch must already exist.
 * Every return is also posted to the ledger and moves the customer's or
 * supplier's balance — see postToLedger().
 */
class ProcessReturnService
{
    /** A return's credit may overshoot what is left of the invoice by this much (per-line rounding). */
    private const CREDIT_ROUNDING = 0.05;

    public function __construct(
        private readonly AuditLogService $auditLog,
        private readonly JournalPostingService $journalPosting,
    ) {}

    /**
     * @param  array{
     *     tenant_id: string, invoice_id?: ?string, customer_id?: ?string, supplier_id?: ?string,
     *     product_id?: ?string, warehouse_id?: ?string, batch_no?: ?string, type: string,
     *     qty: int, unit: string, amount: float, restocked?: bool, reason?: ?string, return_date?: ?string,
     *     so_line_id?: ?string, tax_amount?: float, apply_to_invoice?: bool,
     *     actor_id?: ?string, actor_name?: ?string, ip_address?: ?string,
     * }  $data
     */
    public function process(array $data): ReturnRecord
    {
        $restocked = $data['restocked'] ?? false;

        return DB::transaction(function () use ($data, $restocked) {
            $stockValue = 0.0;
            $data['return_id'] = (string) Str::ulid();

            if ($data['type'] !== 'Purchase Return' && ($data['apply_to_invoice'] ?? false) && ($data['invoice_id'] ?? null) !== null) {
                $data = $this->settleOnInvoice($data);
            }

            if ($data['type'] === 'Purchase Return') {
                $stockValue = $this->deductFromBatch($data);
            } elseif ($restocked) {
                $stockValue = $this->addToBatch($data);
            }

            $return = new ReturnRecord;
            $return->id = $data['return_id'];
            $return->fill([
                'tenant_id' => $data['tenant_id'],
                'invoice_id' => $data['invoice_id'] ?? null,
                'so_line_id' => $data['so_line_id'] ?? null,
                'customer_id' => $data['customer_id'] ?? null,
                'supplier_id' => $data['supplier_id'] ?? null,
                'product_id' => $data['product_id'] ?? null,
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'batch_no' => $data['batch_no'] ?? null,
                'type' => $data['type'],
                'qty' => $data['qty'],
                'unit' => $data['unit'],
                'amount' => $data['amount'],
                'tax_amount' => $data['tax_amount'] ?? 0,
                'restocked' => $restocked,
                'reason' => $data['reason'] ?? null,
                'status' => 'completed',
                'return_date' => $data['return_date'] ?? BusinessDate::todayString(),
            ]);
            $return->save();

            $this->postToLedger($return, $data, $stockValue);

            $this->recordCustomerCredit($return, $data);

            $this->auditLog->record([
                'module' => 'sales',
                'entity_type' => 'ReturnRecord',
                'entity_id' => $return->id,
                'operation' => 'INSERT',
                'user_id' => $data['actor_id'] ?? null,
                'user_name' => $data['actor_name'] ?? null,
                'tenant_id' => $data['tenant_id'],
                'warehouse_id' => $data['warehouse_id'] ?? null,
                'new_values' => ['type' => $data['type'], 'qty' => $data['qty'], 'restocked' => $restocked],
                'ip_address' => $data['ip_address'] ?? null,
            ]);

            return $return;
        });
    }

    /**
     * The accounting side of a return (`amount` is the credit-note value, net of tax):
     *  - customer-facing: Dr Sales Revenue / Cr Accounts Receivable, and the customer's
     *    balance drops by the same amount (floored at zero) — but for a return applied to an
     *    invoice only what the customer still owed on it comes off receivables, and the rest
     *    is Cr Customer Credits (2500), money we now owe him (see settleOnInvoice());
     *    if the goods went back into stock, Dr Inventory / Cr Cost of Goods Sold for what they cost;
     *  - purchase return: Dr Accounts Payable / Cr Inventory, and what we owe the
     *    supplier drops by the amount.
     *
     * @param  array<string, mixed>  $data
     */
    private function postToLedger(ReturnRecord $return, array $data, float $stockValue): void
    {
        $amount = round((float) $data['amount'], 2);
        $lines = [];

        if ($data['type'] === 'Purchase Return') {
            $lines = [
                ['account_code' => '2100', 'debit' => $amount],
                ['account_code' => '1300', 'credit' => $amount],
            ];

            if ($amount > 0 && $return->supplier_id !== null) {
                Supplier::query()->whereKey($return->supplier_id)->increment('balance', $amount);
            }
        } else {
            // A return made from an invoice also gives back the VAT that was charged on those units.
            $tax = round((float) ($data['tax_amount'] ?? 0), 2);
            $credit = round($amount + $tax, 2);
            $receivable = round((float) ($data['receivable_credit'] ?? $credit), 2);

            $lines = [
                ['account_code' => '4100', 'debit' => $amount],
                ['account_code' => '2300', 'debit' => $tax],
                ['account_code' => '1200', 'credit' => $receivable],
                ['account_code' => '2500', 'credit' => round($credit - $receivable, 2)],
            ];

            if ($stockValue > 0) {
                $lines[] = ['account_code' => '1300', 'debit' => round($stockValue, 2)];
                $lines[] = ['account_code' => '5100', 'credit' => round($stockValue, 2)];
            }

            // A cash invoice never raised the customer's balance, so goods returned against it must not lower what he owes on credit.
            $onCashInvoice = $return->invoice_id !== null && Invoice::query()->whereKey($return->invoice_id)->whereNotNull('payment_method_id')->exists();

            if ($receivable > 0 && $return->customer_id !== null && ! $onCashInvoice) {
                $customer = Customer::query()->find($return->customer_id);
                $customer?->forceFill(['balance' => max(0, (float) $customer->balance - $receivable)])->save();
            }
        }

        $lines = array_values(array_filter($lines, fn (array $line) => ($line['debit'] ?? 0) > 0 || ($line['credit'] ?? 0) > 0));

        if ($lines === []) {
            return;
        }

        $this->journalPosting->post(
            $return->tenant_id,
            $return->id,
            new JournalLabel(
                $return->type === 'Purchase Return' ? 'accounting.journal.purchase_return' : 'accounting.journal.sales_return',
                ['return' => $return->number ?? $return->id],
                'return',
            ),
            $lines,
            $data['actor_id'] ?? null,
            $return->return_date,
        );
    }

    private function cartonsFor(array $data): int
    {
        $product = Product::findOrFail($data['product_id']);

        return CartonCalculator::cartonsNeeded($data['qty'], 0, $data['unit'], $product->carton_qty);
    }

    /**
     * @return float Cost of the cartons that left.
     */
    private function deductFromBatch(array $data): float
    {
        $cartons = $this->cartonsFor($data);

        $batch = InventoryBatch::query()
            ->where('tenant_id', $data['tenant_id'])
            ->where('product_id', $data['product_id'])
            ->where('warehouse_id', $data['warehouse_id'])
            ->where('batch_no', $data['batch_no'])
            ->lockForUpdate()
            ->first();

        if (! $batch) {
            throw new ReturnBatchNotFoundException($data['product_id'], $data['warehouse_id'], $data['batch_no']);
        }

        if ($batch->freeCartons() < $cartons) {
            throw new InsufficientStockException([[
                'product_id' => $data['product_id'],
                'warehouse_id' => $data['warehouse_id'],
                'needed' => $cartons,
                'available' => $batch->freeCartons(),
            ]]);
        }

        $value = $cartons * (float) $batch->cost_per_carton;

        StockMovementContext::run(
            ['type' => 'return_to_supplier', 'reference_type' => 'return', 'reference_id' => $data['return_id'] ?? null, 'notes' => $data['reason'] ?? null],
            fn () => $batch->decrement('qty_cartons', $cartons),
        );

        if ($batch->fresh()->isEmpty()) {
            $batch->delete();
        }

        Warehouse::find($data['warehouse_id'])?->recalculateStockValue();

        return $value;
    }

    /**
     * @return float Cost of the cartons that came back.
     */
    private function addToBatch(array $data): float
    {
        $cartons = $this->cartonsFor($data);

        $batch = InventoryBatch::query()
            ->where('tenant_id', $data['tenant_id'])
            ->where('product_id', $data['product_id'])
            ->where('warehouse_id', $data['warehouse_id'])
            ->where('batch_no', $data['batch_no'])
            ->lockForUpdate()
            ->first();

        if (! $batch) {
            throw new ReturnBatchNotFoundException($data['product_id'], $data['warehouse_id'], $data['batch_no']);
        }

        StockMovementContext::run(
            ['type' => 'sale_return', 'reference_type' => 'return', 'reference_id' => $data['return_id'] ?? null, 'notes' => $data['reason'] ?? null],
            fn () => $batch->increment('qty_cartons', $cartons),
        );

        Warehouse::find($data['warehouse_id'])?->recalculateStockValue();

        return $cartons * (float) $batch->cost_per_carton;
    }

    /**
     * A return applied to an invoice lowers what is still owed on it and adds to what has been returned against it.
     * It can credit no more than the invoice billed less what was already returned, so goods that were never billed
     * (a free-goods invoice) credit nothing. What the customer still owed on the invoice is taken off receivables;
     * anything beyond it — he had paid already — is not a receivable any more but credit he has with us.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> The data, with `receivable_credit` (the part that comes off receivables) and `customer_credit` (the part he is owed).
     */
    private function settleOnInvoice(array $data): array
    {
        $invoice = Invoice::query()->where('tenant_id', $data['tenant_id'])->whereKey($data['invoice_id'])->lockForUpdate()->firstOrFail();

        if ($invoice->status === 'void') {
            throw ValidationException::withMessages(['invoice_id' => __('sales.errors.void_invoice_returns')]);
        }

        $data['customer_id'] ??= $invoice->customer_id;
        $credit = round((float) $data['amount'] + (float) ($data['tax_amount'] ?? 0), 2);

        if ($credit <= 0) {
            return $data + ['receivable_credit' => 0.0, 'customer_credit' => 0.0];
        }

        $left = round((float) $invoice->total - (float) $invoice->returned_total, 2);

        if ($credit - $left > self::CREDIT_ROUNDING) {
            throw ValidationException::withMessages(['amount' => $left > 0
                ? __('sales.errors.return_credit_exceeds_invoice', ['credit' => $credit, 'left' => $left])
                : __('sales.errors.nothing_left_to_credit')]);
        }

        $owed = max(0.0, round((float) $invoice->balance, 2));
        $receivable = min($credit, $owed);
        $balance = round($owed - $receivable, 2);

        $invoice->update([
            'returned_total' => round((float) $invoice->returned_total + $credit, 2),
            'balance' => $balance,
            'status' => $balance > 0 ? $invoice->status : ($invoice->paid > 0 ? 'paid' : 'returned'),
        ]);

        return $data + ['receivable_credit' => $receivable, 'customer_credit' => round($credit - $receivable, 2)];
    }

    /**
     * What the customer is owed for returned goods he had already paid for is listed on his statement like any other
     * credit he has with us (its ledger side, Cr Customer Credits, is part of the return's own entry).
     *
     * @param  array<string, mixed>  $data
     */
    private function recordCustomerCredit(ReturnRecord $return, array $data): void
    {
        $amount = round((float) ($data['customer_credit'] ?? 0), 2);

        if ($amount <= 0 || $return->customer_id === null) {
            return;
        }

        CustomerCredit::create([
            'tenant_id' => $return->tenant_id,
            'customer_id' => $return->customer_id,
            'amount' => $amount,
            'reference' => $return->number,
            'payment_date' => $return->return_date,
            'notes' => "Credit for goods returned ({$return->number}) on an invoice that was already paid.",
        ]);

        Customer::query()->whereKey($return->customer_id)->increment('credit_balance', $amount);
    }
}
