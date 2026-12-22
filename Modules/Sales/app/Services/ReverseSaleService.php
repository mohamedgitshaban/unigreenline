<?php

namespace Modules\Sales\Services;

use Modules\Accounting\Models\JournalLine;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Accounting\Support\JournalLabel;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\StockMovement;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Support\StockMovementContext;
use Modules\Sales\Exceptions\DeliveryNotCancellableException;
use Modules\Sales\Models\SalesOrder;

/**
 * Takes back what dispatching an order did: the cartons and loose packs go back into the batches they came from
 * (read off the stock ledger, less anything already put back), the cost of goods sold is reversed by what the books
 * still hold for the order, and its invoices are voided (reversing the revenue and the customer's balance). The order
 * and delivery rows are left to the caller, who also has to have dealt with collections and returns first.
 *
 * Used by cancelling a delivery and by an administrator deleting or re-issuing an order. The caller holds the transaction.
 */
class ReverseSaleService
{
    public function __construct(
        private readonly VoidInvoiceService $voidInvoice,
        private readonly JournalPostingService $journalPosting,
    ) {}

    /**
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function reverse(SalesOrder $order, ?string $reason = null, array $actor = []): void
    {
        if ($order->stock_deducted) {
            $this->restoreStock($order, $reason, $actor);
            $this->reverseCostOfGoodsSold($order, $actor);
        }

        foreach ($order->invoices()->where('status', '!=', 'void')->get() as $invoice) {
            $this->voidInvoice->void($invoice, $actor, cancelling: true);
        }

        $order->update(['stock_deducted' => false]);
    }

    /**
     * Puts back, batch by batch, what the order still holds out of stock: what the sale took less what an earlier
     * cancellation returned, in cartons and in loose packs.
     *
     * @param  array{actor_id?: ?string}  $actor
     */
    private function restoreStock(SalesOrder $order, ?string $reason, array $actor): void
    {
        $held = StockMovement::query()
            ->where('tenant_id', $order->tenant_id)
            ->where('reference_type', 'sales_order')
            ->where('reference_id', $order->id)
            ->whereIn('type', ['sale', 'sale_cancel'])
            ->selectRaw('batch_id, sum(qty_cartons) as cartons, sum(qty_packs) as packs')
            ->groupBy('batch_id')
            ->get();

        $touchedWarehouses = [];

        foreach ($held as $row) {
            $cartons = -(int) $row->cartons;
            $packs = -(int) $row->packs;

            if ($cartons === 0 && $packs === 0) {
                continue;
            }

            $batch = InventoryBatch::query()->whereKey($row->batch_id)->lockForUpdate()->first();

            if ($batch === null) {
                throw new DeliveryNotCancellableException(__('sales.errors.delivery_batch_missing'));
            }

            // Loose packs the sale opened may have been sold on since; they cannot be taken out twice.
            if ($batch->qty_cartons + $cartons < 0 || $batch->qty_packs + $packs < 0) {
                throw new DeliveryNotCancellableException(__('sales.errors.stock_used_since'));
            }

            StockMovementContext::run(
                ['type' => 'sale_cancel', 'reference_type' => 'sales_order', 'reference_id' => $order->id, 'user_id' => $actor['actor_id'] ?? null, 'notes' => $reason],
                function () use ($batch, $cartons, $packs) {
                    $batch->qty_cartons += $cartons;
                    $batch->qty_packs += $packs;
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
     * The mirror image of what the books still hold as the order's cost of sale (what was posted when the stock left,
     * less anything already reversed), so loose packs and repeated edits come out exactly.
     *
     * @param  array{actor_id?: ?string}  $actor
     */
    private function reverseCostOfGoodsSold(SalesOrder $order, array $actor): void
    {
        $cost = round((float) JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.tenant_id', $order->tenant_id)
            ->where('journal_entries.ref', $order->id)
            ->where('journal_lines.account_code', '5100')
            ->selectRaw('coalesce(sum(journal_lines.debit), 0) - coalesce(sum(journal_lines.credit), 0) as net')
            ->value('net'), 2);

        if ($cost <= 0) {
            return;
        }

        $this->journalPosting->post(
            $order->tenant_id,
            $order->id,
            new JournalLabel('accounting.journal.cost_of_goods_sold_cancelled', ['order' => $order->number ?? $order->id], 'sales_order'),
            [
                ['account_code' => '1300', 'debit' => $cost],
                ['account_code' => '5100', 'credit' => $cost],
            ],
            $actor['actor_id'] ?? null,
        );
    }
}
