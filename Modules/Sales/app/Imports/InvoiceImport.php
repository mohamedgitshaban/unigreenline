<?php

namespace Modules\Sales\Imports;

use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Accounting\Support\JournalLabel;
use Modules\Accounting\Support\PaymentMethods;
use Modules\Core\Exceptions\ImportRowException;
use Modules\Core\Imports\ImportDefinition;
use Modules\Core\Support\DataScope;
use Modules\CRM\Models\Customer;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\Product;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Support\DefaultWarehouse;
use Modules\Inventory\Support\StockMovementContext;
use Modules\Sales\Models\Delivery;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\ReturnRecord;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Services\ProcessReturnService;

/**
 * Brings in historical / opening invoices. Each row creates an invoice for
 * an existing customer (matched by name) and posts the same journal entry a
 * live invoice would (Dr Receivable / Cr Sales Revenue + VAT Payable); any
 * already-paid amount is posted as a cash receipt, and the customer's
 * balance rises by what is still owed. Invoices have no natural key, so
 * re-importing the same file creates duplicates and `update_existing` has no
 * effect here.
 *
 * Also reads the company's "Invoice Data" sheet, which has one row per product line
 * (Invoice Number, Date, Customer Code, Product Code, Units, Price, Discount %) and mixes two kinds of
 * document in one numbering. Everything the sheet leaves out is filled in the way a live order would have it:
 *  - a sale (SI-…) becomes what selling and delivering it would have left behind: a delivered sales order
 *    (default warehouse, the importing user as its rep, cash or credit by the customer's payment terms, due
 *    after the customer's credit days — {@see self::CREDIT_DAYS} when he has none — for credit) with its lines, a delivery, and the invoice, which
 *    keeps the company's own number — so importing the sheet again skips what is already there. The invoice
 *    posts Dr Receivable / Cr Sales Revenue, and the stock sold leaves the warehouse's batches oldest first,
 *    posting Dr Cost of Goods Sold / Cr Inventory at what those batches cost. Sold-out stock is reported as a
 *    warning, not an error.
 *  - a return (RT-…, negative prices): one return per line, credited at what the customer paid, put back into
 *    the product's latest batch, and taken off the customer's oldest open invoices.
 * A document whose lines add up to nothing (everything given free) is recorded the same way, as a zero-value order and a
 * paid invoice of 0: the goods did leave the warehouse, so they come out of stock and their cost is charged to Cost of
 * Goods Sold, but there is no receivable and no revenue.
 */
class InvoiceImport extends ImportDefinition
{
    /** Days a credit customer has to pay when the sheet gives no due date and the customer has no credit days of his own. */
    public const CREDIT_DAYS = 30;

    /** @var array<string, array{0: string, 1: int, 2: int}> SKU => [name, units short, lines] for stock that ran out. */
    private array $shortfalls = [];

    public function warnings(): array
    {
        $warnings = parent::warnings();

        foreach ($this->shortfalls as $sku => [$name, $short, $lines]) {
            $warnings[] = "{$sku} {$name}: {$short} unit(s) in {$lines} sale line(s) were sold with no stock behind them (more was sold than the production orders delivered); no stock was deducted for those.";
        }

        return $warnings;
    }

    public function sheetNames(): array
    {
        return ['Invoice Data 2024, 25, 26', 'Invoice Data', 'Invoices'];
    }

    public function aliases(): array
    {
        return [
            'invoice_number' => 'number',
            'date' => 'issued_date',
            'customer_name' => 'customer',
        ];
    }

    public function prepare(array $rows, array $headings): array
    {
        $this->workbookFormat = in_array('invoice_number', $headings, true);

        if (! $this->workbookFormat) {
            return $rows;
        }

        $documents = [];

        foreach ($rows as $sheetRow => $row) {
            $number = $row['number'] ?? null;

            // The sheet's formulas run past its last invoice, leaving rows with nothing but a formula in them.
            if ($number === null) {
                continue;
            }

            $document = $documents[$number] ?? [
                'row' => $sheetRow,
                'number' => $number,
                'customer_code' => $row['customer_code'] ?? null,
                'customer' => $row['customer'] ?? null,
                'issued_date' => $row['issued_date'] ?? null,
                'conflict' => false,
                'lines' => [],
            ];

            $document['conflict'] = $document['conflict']
                || ($row['customer_code'] ?? null) !== $document['customer_code']
                || ($row['issued_date'] ?? null) !== $document['issued_date'];

            // A line with no quantity or price is worth nothing, as in the sheet's own totals.
            $document['lines'][] = [
                'product_code' => $row['product_code'] ?? null,
                'units' => $row['units'] ?? '0',
                'price' => $row['price'] ?? '0',
                'discount' => $row['discount'] ?? '0',
            ];

            $documents[$number] = $document;
        }

        $prepared = [];

        foreach ($documents as $document) {
            $total = round(array_sum(array_map($this->lineTotal(...), $document['lines'])), 2);

            $prepared[$document['row']] = [
                'number' => $document['number'],
                'customer_code' => $document['customer_code'],
                'customer' => $document['customer'],
                'issued_date' => $document['issued_date'],
                'subtotal' => (string) abs($total),
                'kind' => match (true) {
                    $total < 0 => 'return',
                    $total === 0.0 => 'free',
                    default => 'invoice',
                },
                'conflict' => $document['conflict'],
                'lines' => $document['lines'],
            ];
        }

        return $prepared;
    }

    public function columns(): array
    {
        return ['Customer', 'Issued Date', 'Due Date', 'Subtotal', 'Tax Amount', 'Paid'];
    }

    public function requiredColumns(): array
    {
        return ['Customer', 'Issued Date', 'Subtotal'];
    }

    public function exampleRow(): array
    {
        return ['Nile Vet Clinic', '2026-01-15', '2026-02-14', 1000, 140, 0];
    }

    public function dateColumns(): array
    {
        return ['issued_date', 'due_date'];
    }

    public function rules(): array
    {
        return [
            'number' => [$this->workbookFormat ? 'required' : 'nullable', 'string', 'max:40'],
            'customer_code' => ['nullable', 'string', 'max:40'],
            'customer' => ['required_without:customer_code', 'nullable', 'string'],
            'issued_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:issued_date'],
            'subtotal' => ['required', 'numeric', 'min:'.($this->workbookFormat ? '0' : '0.01')],
            'tax_amount' => ['nullable', 'numeric', 'min:0'],
            'paid' => ['nullable', 'numeric', 'min:0'],
            'kind' => ['nullable', Rule::in(['invoice', 'return', 'free'])],
            'conflict' => ['nullable', 'boolean'],
            'lines' => ['nullable', 'array'],
            'lines.*.product_code' => ['nullable', 'string', 'max:100'],
            'lines.*.units' => ['required', 'numeric', 'min:0'],
            'lines.*.price' => ['required', 'numeric'],
            'lines.*.discount' => ['required', 'numeric', 'between:0,1'],
        ];
    }

    public function persist(array $row, bool $updateExisting): string
    {
        $customer = $this->findCustomer($row);

        if (! app(DataScope::class)->canSee($this->user, $customer->sales_rep_id)) {
            throw new ImportRowException('customer', __('sales.import.invoices_own_customers_only'));
        }

        if ($row['conflict'] ?? false) {
            throw new ImportRowException('number', __('sales.import.invoice_lines_disagree', ['number' => $row['number']]));
        }

        return match ($row['kind'] ?? 'invoice') {
            'return' => $this->persistReturn($row, $customer),
            default => ($row['lines'] ?? []) === [] ? $this->persistInvoice($row, $customer) : $this->persistOrder($row, $customer),
        };
    }

    public function module(): string
    {
        return 'sales';
    }

    public function entity(): string
    {
        return 'Invoice';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function findCustomer(array $row): Customer
    {
        $query = Customer::query()->where('tenant_id', $this->user->tenant_id);

        if (isset($row['customer_code'])) {
            return $query->where('code', $row['customer_code'])->first()
                ?? throw new ImportRowException('customer_code', __('sales.import.no_customer_with_code', ['code' => $row['customer_code']]));
        }

        return $query->where('name', $row['customer'])->first()
            ?? throw new ImportRowException('customer', __('sales.import.no_customer_named', ['name' => $row['customer']]));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function persistInvoice(array $row, Customer $customer): string
    {
        $number = $row['number'] ?? null;

        if ($number !== null && Invoice::query()->where('tenant_id', $this->user->tenant_id)->where('number', $number)->exists()) {
            return 'skipped';
        }

        $subtotal = round((float) $row['subtotal'], 2);
        $tax = round((float) ($row['tax_amount'] ?? 0), 2);
        $total = round($subtotal + $tax, 2);
        $paid = round((float) ($row['paid'] ?? 0), 2);

        if ($paid > $total) {
            throw new ImportRowException('paid', __('sales.import.paid_exceeds_total'));
        }

        $balance = round($total - $paid, 2);
        $dueDate = $row['due_date'] ?? null;
        $isCash = $customer->pay_terms === 'Cash';

        $invoice = new Invoice([
            'tenant_id' => $this->user->tenant_id,
            'customer_id' => $customer->id,
            'issued_date' => $row['issued_date'],
            'due_date' => $dueDate,
            'subtotal' => $subtotal,
            'tax_amount' => $tax,
            'total' => $total,
            'paid' => $paid,
            'balance' => $balance,
            // A cash customer's invoice is money to pick up, not debt: it is never overdue.
            'status' => match (true) {
                $balance === 0.0 => 'paid',
                ! $isCash && $dueDate !== null && Carbon::parse($dueDate)->lt(today()) => 'overdue',
                $paid > 0 => 'partial',
                default => 'outstanding',
            },
            // A cash customer's invoice is a cash sale: it names the company's cash payment method.
            'payment_method_id' => $isCash ? PaymentMethods::default($this->user->tenant_id)->id : null,
        ]);

        if ($number !== null) {
            $invoice->number = $number;
        }

        $invoice->save();

        $journal = app(JournalPostingService::class);

        $journal->post(
            $this->user->tenant_id,
            $invoice->id,
            new JournalLabel('accounting.journal.imported_invoice', ['invoice' => $invoice->number ?? $invoice->id], 'invoice'),
            array_values(array_filter([
                ['account_code' => '1200', 'debit' => $total],
                ['account_code' => '4100', 'credit' => $subtotal],
                ['account_code' => '2300', 'credit' => $tax],
            ], fn (array $line) => ($line['debit'] ?? 0) > 0 || ($line['credit'] ?? 0) > 0)),
            $this->user->id,
            $invoice->issued_date,
        );

        if ($paid > 0) {
            $journal->post(
                $this->user->tenant_id,
                $invoice->id,
                new JournalLabel('accounting.journal.imported_payment', ['invoice' => $invoice->number ?? $invoice->id], 'invoice'),
                [['account_code' => '1110', 'debit' => $paid], ['account_code' => '1200', 'credit' => $paid]],
                $this->user->id,
                $invoice->issued_date,
            );
        }

        if ($balance > 0 && ! $isCash) {
            $customer->increment('balance', $balance);
        }

        return 'created';
    }

    /**
     * A sale as a delivered order: lines, delivery, invoice, journal, and the stock that left.
     *
     * @param  array<string, mixed>  $row
     */
    private function persistOrder(array $row, Customer $customer): string
    {
        $tenantId = $this->user->tenant_id;

        if (Invoice::query()->where('tenant_id', $tenantId)->where('number', $row['number'])->exists()) {
            return 'skipped';
        }

        $date = Carbon::parse($row['issued_date']);
        $lines = $this->orderLines($row['lines']);

        // Nothing was actually sent (every line has no quantity): there is no order to record.
        if ($lines === []) {
            return 'skipped';
        }

        $warehouseId = DefaultWarehouse::id($tenantId);
        $isCash = $customer->pay_terms === 'Cash';
        $graceDays = $isCash ? 0 : ($customer->credit_days ?? self::CREDIT_DAYS);
        $dueDate = $date->copy()->addDays($graceDays);
        $subtotal = round(array_sum(array_column($lines, 'subtotal')), 2);

        $order = SalesOrder::create([
            'tenant_id' => $tenantId,
            'customer_id' => $customer->id,
            'sales_rep_id' => $this->user->id,
            'warehouse_id' => $warehouseId,
            'status' => 'delivered',
            'payment_method_id' => $isCash ? PaymentMethods::default($tenantId)->id : null,
            'grace_period' => $graceDays,
            'due_date' => $dueDate->toDateString(),
            'invoice_discount' => 0,
            'shipping_cost' => 0,
            'shipping_charged' => false,
            'subtotal' => $subtotal,
            'tax_amount' => 0,
            'total' => $subtotal,
            'stock_deducted' => true,
            'notes' => "Imported invoice {$row['number']}",
            'order_date' => $date->toDateString(),
            'delivery_date' => $date->toDateString(),
        ]);

        foreach ($lines as $line) {
            $order->lines()->create([
                'product_id' => $line['product']->id,
                'warehouse_id' => $warehouseId,
                'qty' => $line['qty'],
                'unit' => 'Pack',
                'base_qty' => $line['qty'],
                'unit_price' => $line['price'],
                'discount_pct' => $line['discount_pct'],
                'free_qty' => 0,
                'is_gift' => false,
                'subtotal' => $line['subtotal'],
            ]);
        }

        $invoice = new Invoice([
            'tenant_id' => $tenantId,
            'so_id' => $order->id,
            'customer_id' => $customer->id,
            'issued_date' => $date->toDateString(),
            'due_date' => $dueDate->toDateString(),
            'subtotal' => $subtotal,
            'tax_amount' => 0,
            'total' => $subtotal,
            'paid' => 0,
            'balance' => $subtotal,
            // A document of free goods owes nothing: it is paid as soon as it exists.
            'status' => match (true) {
                $subtotal <= 0 => 'paid',
                ! $isCash && $dueDate->lt(today()) => 'overdue',
                default => 'outstanding',
            },
            'payment_method_id' => $order->payment_method_id,
        ]);
        $invoice->number = $row['number'];
        $invoice->save();

        Delivery::create([
            'tenant_id' => $tenantId,
            'so_id' => $order->id,
            'invoice_id' => $invoice->id,
            'customer_id' => $customer->id,
            'delivery_date' => $date->toDateString(),
            'status' => 'delivered',
            'delivered_at' => $date->copy()->startOfDay(),
        ]);

        $journal = app(JournalPostingService::class);

        if ($subtotal > 0) {
            $journal->post($tenantId, $invoice->id, new JournalLabel('accounting.journal.imported_invoice', ['invoice' => $row['number']], 'invoice'), [
                ['account_code' => '1200', 'debit' => $subtotal],
                ['account_code' => '4100', 'credit' => $subtotal],
            ], $this->user->id, $date);
        }

        $cost = $this->takeStock($order, $lines, $warehouseId, $date, $row['number']);

        if ($cost > 0) {
            $journal->post($tenantId, $order->id, new JournalLabel('accounting.journal.cost_of_goods_sold_imported', ['invoice' => $row['number']], 'sales_order'), [
                ['account_code' => '5100', 'debit' => $cost],
                ['account_code' => '1300', 'credit' => $cost],
            ], $this->user->id, $date);
        }

        if (! $isCash && $subtotal > 0) {
            $customer->increment('balance', $subtotal);
        }

        return 'created';
    }

    /**
     * The document's lines as order lines: the product found, quantity and price as numbers, empty lines dropped.
     *
     * @param  array<int, array{product_code: ?string, units: mixed, price: mixed, discount: mixed}>  $lines
     * @return list<array{product: Product, qty: int, price: float, discount_pct: float, subtotal: float}>
     */
    private function orderLines(array $lines): array
    {
        $products = [];
        $orderLines = [];

        foreach ($lines as $line) {
            $qty = (int) round((float) $line['units']);

            if ($qty < 1) {
                continue;
            }

            $code = $line['product_code'] ?? null;
            $products[$code] ??= ($code === null ? null : Product::query()->where('tenant_id', $this->user->tenant_id)->where('sku', $code)->first())
                ?? throw new ImportRowException('product_code', __('sales.import.no_product_with_code', ['code' => $code ?? '']));

            $price = round((float) $line['price'], 2);
            $discount = (float) $line['discount'];

            $orderLines[] = [
                'product' => $products[$code],
                'qty' => $qty,
                'price' => $price,
                'discount_pct' => round($discount * 100, 2),
                'subtotal' => round($qty * $price * (1 - $discount), 2),
            ];
        }

        return $orderLines;
    }

    /**
     * Takes the sold quantities out of the warehouse's batches, oldest expiry first, and writes them to the stock
     * ledger on the day of the sale. What no batch can cover is remembered for the warnings and left alone.
     *
     * @param  list<array{product: Product, qty: int}>  $lines
     * @return float What the stock taken cost.
     */
    private function takeStock(SalesOrder $order, array $lines, string $warehouseId, Carbon $date, string $number): float
    {
        $cost = 0.0;

        StockMovementContext::run(
            ['type' => 'sale', 'reference_type' => 'sales_order', 'reference_id' => $order->id, 'user_id' => $this->user->id, 'notes' => "Imported invoice {$number}"],
            function () use ($lines, $warehouseId, &$cost): void {
                foreach ($lines as $line) {
                    $remaining = $line['qty'];

                    $batches = InventoryBatch::query()
                        ->where('tenant_id', $this->user->tenant_id)
                        ->where('product_id', $line['product']->id)
                        ->where('warehouse_id', $warehouseId)
                        ->where('is_free_gift', false)
                        ->whereColumn('qty_cartons', '>', 'reserved_cartons')
                        ->orderBy('exp_date')->orderBy('rcv_date')->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    foreach ($batches as $batch) {
                        $take = min($remaining, $batch->freeCartons());

                        if ($take < 1) {
                            continue;
                        }

                        $batch->decrement('qty_cartons', $take);
                        $cost += $take * (float) $batch->cost_per_carton;
                        $remaining -= $take;

                        if ($remaining === 0) {
                            break;
                        }
                    }

                    if ($remaining > 0) {
                        $sku = $line['product']->sku;
                        $short = $this->shortfalls[$sku] ?? [$line['product']->name, 0, 0];
                        $this->shortfalls[$sku] = [$short[0], $short[1] + $remaining, $short[2] + 1];
                    }
                }
            },
        );

        StockMovement::query()->where('reference_type', 'sales_order')->where('reference_id', $order->id)->update(['occurred_at' => $date->copy()->startOfDay()]);
        Warehouse::query()->find($warehouseId)?->recalculateStockValue();

        return round($cost, 2);
    }

    /**
     * Lowers the customer's open invoices by a credit, oldest first, recording it as returned against each.
     *
     * @return ?string The first invoice credited, or null when there was no open invoice to credit.
     */
    private function creditOpenInvoices(Customer $customer, float $credit): ?string
    {
        $first = null;

        $invoices = Invoice::query()
            ->where('tenant_id', $this->user->tenant_id)
            ->where('customer_id', $customer->id)
            ->where('status', '!=', 'void')
            ->where('balance', '>', 0)
            ->orderBy('issued_date')->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($invoices as $invoice) {
            if ($credit <= 0) {
                break;
            }

            $take = min($credit, round((float) $invoice->balance, 2));
            $balance = round((float) $invoice->balance - $take, 2);

            $invoice->update([
                'returned_total' => round((float) $invoice->returned_total + $take, 2),
                'balance' => $balance,
                'status' => $balance > 0 ? $invoice->status : ($invoice->paid > 0 ? 'paid' : 'returned'),
            ]);

            $first ??= $invoice->id;
            $credit = round($credit - $take, 2);
        }

        return $first;
    }

    /**
     * One return per line of the document, each credited at what the customer paid for it and put back in stock.
     *
     * @param  array<string, mixed>  $row
     */
    private function persistReturn(array $row, Customer $customer): string
    {
        $reason = "Imported return {$row['number']}";

        if (ReturnRecord::query()->where('tenant_id', $this->user->tenant_id)->where('reason', $reason)->exists()) {
            return 'skipped';
        }

        $created = false;
        $warehouseId = DefaultWarehouse::id($this->user->tenant_id);

        foreach ($row['lines'] as $line) {
            $amount = round(abs($this->lineTotal($line)), 2);

            if ($amount <= 0) {
                continue;
            }

            $code = $line['product_code'] ?? null;
            $product = $code === null ? null : Product::query()->where('tenant_id', $this->user->tenant_id)->where('sku', $code)->first();

            if ($product === null) {
                throw new ImportRowException('product_code', __('sales.import.no_product_with_code', ['code' => $code ?? '']));
            }

            // The goods go back on the shelf, into the product's latest batch (the sheet does not say which one they left).
            $batch = InventoryBatch::query()
                ->where('tenant_id', $this->user->tenant_id)
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouseId)
                ->where('is_free_gift', false)
                ->orderByDesc('rcv_date')->orderByDesc('id')
                ->first();

            $invoiceId = $this->creditOpenInvoices($customer, $amount);

            if ($invoiceId === null) {
                $this->warn("{$row['number']}: the customer {$customer->name} has no open invoice left, so the credit of {$amount} for {$code} only lowered the balance.");
            }

            app(ProcessReturnService::class)->process([
                'tenant_id' => $this->user->tenant_id,
                'invoice_id' => $invoiceId,
                'customer_id' => $customer->id,
                'product_id' => $product->id,
                'warehouse_id' => $batch === null ? null : $warehouseId,
                'batch_no' => $batch?->batch_no,
                'type' => 'Sales Return',
                'qty' => max(1, (int) round((float) $line['units'])),
                'unit' => 'Pack',
                'amount' => $amount,
                'restocked' => $batch !== null,
                'reason' => $reason,
                'return_date' => $row['issued_date'],
                'actor_id' => $this->user->id,
                'actor_name' => $this->user->name,
            ]);

            $created = true;
        }

        return $created ? 'created' : 'skipped';
    }

    /**
     * What a line comes to: units × price, less its discount (a fraction: 1 is free). Negative on a return.
     *
     * @param  array{units: mixed, price: mixed, discount: mixed}  $line
     */
    private function lineTotal(array $line): float
    {
        $number = fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0;

        return $number($line['units']) * $number($line['price']) * (1 - $number($line['discount']));
    }
}
