<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Accounting\Support\JournalLabel;
use Modules\Core\Services\AuditLogService;
use Modules\Core\Support\BusinessDate;
use Modules\Inventory\Services\FefoStockService;
use Modules\Sales\Exceptions\InvalidStatusTransitionException;
use Modules\Sales\Exceptions\OrderNotReadyException;
use Modules\Sales\Models\Delivery;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;
use Modules\Sales\Support\StockLines;

/**
 * Drives the sales order status lifecycle (spec §5.1, §5.4, §6):
 *  - → invoiced or delivered needs the warehouse to have marked every item ready
 *  - draft/picking → invoiced or delivered deducts stock (idempotent via
 *    stock_deducted) and auto-creates the invoice (idempotent — skipped if
 *    one already exists for this order) with its journal entry
 *  - → delivered additionally creates/updates the one delivery row for
 *    this order
 * Everything for one transition is a single atomic operation.
 */
class UpdateSalesOrderStatusService
{
    /** @var array<string, array<int, string>> */
    private const ALLOWED_TRANSITIONS = [
        'draft' => ['picking', 'invoiced', 'delivered', 'cancelled'],
        'picking' => ['invoiced', 'delivered', 'cancelled'],
        'invoiced' => ['delivered'],
        'delivered' => [],
        'cancelled' => [],
    ];

    public function __construct(
        private readonly FefoStockService $fefoStock,
        private readonly JournalPostingService $journalPosting,
        private readonly AuditLogService $auditLog,
    ) {}

    /**
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function transition(SalesOrder $order, string $newStatus, array $actor = []): SalesOrder
    {
        $oldStatus = $order->status;

        if (! in_array($newStatus, self::ALLOWED_TRANSITIONS[$oldStatus] ?? [], true)) {
            throw new InvalidStatusTransitionException($oldStatus, $newStatus);
        }

        return DB::transaction(function () use ($order, $oldStatus, $newStatus, $actor) {
            if (in_array($newStatus, ['invoiced', 'delivered'], true)) {
                // The warehouse has to say every item is ready before the order is invoiced and the stock leaves.
                if ($order->lines()->where('fulfilment_status', '!=', SalesOrderLine::FULFILMENT_READY)->exists()) {
                    throw new OrderNotReadyException;
                }

                $this->deductStockIfNeeded($order, $actor);
                $this->createInvoiceIfNeeded($order, $actor);
            }

            if ($newStatus === 'delivered') {
                $this->upsertDelivery($order);
            }

            $order->update(['status' => $newStatus]);

            $this->auditLog->record([
                'module' => 'sales',
                'entity_type' => 'SalesOrder',
                'entity_id' => $order->id,
                'operation' => 'UPDATE',
                'user_id' => $actor['actor_id'] ?? null,
                'user_name' => $actor['actor_name'] ?? null,
                'tenant_id' => $order->tenant_id,
                'warehouse_id' => $order->warehouse_id,
                'prev_values' => ['status' => $oldStatus],
                'new_values' => ['status' => $newStatus],
                'ip_address' => $actor['ip_address'] ?? null,
            ]);

            return $order->fresh(['lines', 'invoices', 'delivery']);
        });
    }

    /**
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    private function deductStockIfNeeded(SalesOrder $order, array $actor): void
    {
        if ($order->stock_deducted) {
            return;
        }

        $lines = StockLines::fromOrderLines($order->lines()->with('product')->get(), $order->warehouse_id);

        $deductions = $this->fefoStock->deduct($lines, ['type' => 'sale', 'reference_type' => 'sales_order', 'reference_id' => $order->id]);

        $order->update(['stock_deducted' => true]);

        $this->postCostOfGoodsSold($order, $deductions, $actor);
    }

    /**
     * The stock that just left was bought at some cost: take it off the
     * Inventory asset and charge it to Cost of Goods Sold, so the income
     * statement shows margin, not just revenue. Free-gift batches carry a cost
     * of zero and so add nothing. Done in the same step as the deduction, so
     * a repeated transition (stock_deducted) can never post it twice.
     *
     * @param  array<int, array{batch_id: string, cost: float}>  $deductions
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    private function postCostOfGoodsSold(SalesOrder $order, array $deductions, array $actor): void
    {
        $cost = round(array_sum(array_column($deductions, 'cost')), 2);

        if ($cost <= 0) {
            return;
        }

        $this->journalPosting->post(
            $order->tenant_id,
            $order->id,
            new JournalLabel('accounting.journal.cost_of_goods_sold', ['order' => $order->number ?? $order->id], 'sales_order'),
            [
                ['account_code' => '5100', 'debit' => $cost],
                ['account_code' => '1300', 'credit' => $cost],
            ],
            $actor['actor_id'] ?? null,
        );
    }

    private function createInvoiceIfNeeded(SalesOrder $order, array $actor): void
    {
        // A voided invoice (the order was re-issued by an administrator) is replaced by a new one.
        if ($order->invoices()->where('status', '!=', 'void')->exists()) {
            return;
        }

        $invoice = Invoice::create([
            'tenant_id' => $order->tenant_id,
            'so_id' => $order->id,
            'customer_id' => $order->customer_id,
            'issued_date' => BusinessDate::todayString(),
            'due_date' => $order->due_date,
            'subtotal' => $order->subtotal,
            'tax_amount' => $order->tax_amount,
            'shipping_amount' => $order->shipping_charged ? $order->shipping_cost : 0,
            'total' => $order->total,
            'paid' => 0,
            'balance' => $order->total,
            'status' => 'outstanding',
            'payment_method_id' => $order->payment_method_id,
        ]);

        // Revenue is credited net of the order's invoice_discount — the
        // invoice total already has it subtracted (see CreateSalesOrderService),
        // so crediting the gross subtotal would leave the entry unbalanced.
        $netRevenue = round((float) $invoice->subtotal - (float) $order->invoice_discount, 2);

        // A journal line with a zero amount is meaningless and violates the
        // debit-xor-credit CHECK constraint — e.g. a tax-exempt invoice has
        // no VAT Payable line at all, not a $0 one.
        $lines = array_values(array_filter([
            ['account_code' => '1200', 'debit' => (float) $invoice->total],
            ['account_code' => '4100', 'credit' => $netRevenue],
            ['account_code' => '2300', 'credit' => (float) $invoice->tax_amount],
            // Shipping charged to the customer is income of its own, outside the VAT base.
            ['account_code' => '4200', 'credit' => (float) $invoice->shipping_amount],
        ], fn (array $line) => ($line['debit'] ?? 0) > 0 || ($line['credit'] ?? 0) > 0));

        if ($lines !== []) {
            $this->journalPosting->post(
                $order->tenant_id,
                $invoice->id,
                new JournalLabel('accounting.journal.invoice_issued', ['invoice' => $invoice->number ?? $invoice->id, 'order' => $order->number ?? $order->id], 'invoice'),
                $lines,
                $actor['actor_id'] ?? null,
            );
        }

        if ($order->isOnCredit()) {
            $order->customer()->increment('balance', $invoice->total);
        }

        $this->auditLog->record([
            'module' => 'sales',
            'entity_type' => 'Invoice',
            'entity_id' => $invoice->id,
            'operation' => 'INSERT',
            'user_id' => $actor['actor_id'] ?? null,
            'user_name' => $actor['actor_name'] ?? null,
            'tenant_id' => $order->tenant_id,
            'new_values' => ['so_id' => $order->id, 'total' => (string) $invoice->total],
            'ip_address' => $actor['ip_address'] ?? null,
        ]);
    }

    private function upsertDelivery(SalesOrder $order): void
    {
        $invoice = $order->invoices()->where('status', '!=', 'void')->latest()->first();

        Delivery::query()->updateOrCreate(
            ['so_id' => $order->id],
            [
                'tenant_id' => $order->tenant_id,
                'invoice_id' => $invoice?->id,
                'customer_id' => $order->customer_id,
                'delivery_date' => BusinessDate::todayString(),
                'status' => 'delivered',
                'delivered_at' => now(),
            ]
        );
    }
}
