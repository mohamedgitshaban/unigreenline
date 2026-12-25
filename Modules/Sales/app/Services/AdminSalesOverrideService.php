<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Models\User;
use Modules\Core\Services\AuditLogService;
use Modules\Sales\Exceptions\AdminOverrideException;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\Delivery;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\ReturnRecord;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;
use Modules\Sales\Support\CartonCalculator;

/**
 * What an administrator may do to the sales chain (order, invoice, delivery, collection, return) that nobody else may:
 * edit or delete any of them in any state. Whatever the document did is undone with it, in the order it was done
 * backwards (returns, collections, then the sale itself), so stock, the books, the customer's balance and the invoice
 * all end up as if it had never happened:
 *
 *  - deleting an order puts its stock back, reverses its cost of sale and invoice, removes its collections, returns and
 *    delivery, and deletes it (its invoices stay, void, as spec §4.8 says invoices are never hard-deleted);
 *  - editing an order that was invoiced or delivered re-issues it: the sale is reversed, the change applied, the order
 *    brought back to the status it had (stock taken again, a new invoice issued, the delivery kept) and the
 *    collections put back on the new invoice. Edits that change no item, price, discount, customer or payment
 *    terms (notes, dates...) are made in place. An edit that adds goods (more of an item, another product or
 *    warehouse) is not re-issued on the spot: the warehouse has not seen those goods, so the sale is reversed and
 *    the order goes back to the warehouse, with only the items that grew waiting for it, and is invoiced the
 *    ordinary way once the warehouse says they are ready;
 *  - deleting a collection or a return undoes its effect on the invoice, the customer and the books;
 *  - cancelling a delivery or voiding an invoice goes through even though money was collected or goods returned.
 *
 * Everything for one request is a single transaction: if any step cannot be undone (stock sold on since, a new total
 * below what was paid) nothing changes. The controllers send a request here only for an Administrator; everyone else
 * keeps the old locks in the ordinary services.
 */
class AdminSalesOverrideService
{
    /** What an edit has to change for the sale to be re-issued rather than edited in place. */
    private const REISSUING_FIELDS = ['customer_id', 'warehouse_id', 'payment_method_id', 'invoice_discount', 'invoice_discount_pct', 'shipping_cost', 'grace_period'];

    public function __construct(
        private readonly UnwindSalesChainService $unwind,
        private readonly ReverseSaleService $reverseSale,
        private readonly CancelDeliveryService $cancelDelivery,
        private readonly VoidInvoiceService $voidInvoice,
        private readonly UpdateSalesOrderService $updateOrder,
        private readonly UpdateSalesOrderStatusService $changeStatus,
        private readonly AuditLogService $auditLog,
    ) {}

    public static function appliesTo(User $user): bool
    {
        return $user->hasRole('Administrator');
    }

    /**
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function deleteCollection(Collection $collection, array $actor = []): void
    {
        DB::transaction(function () use ($collection, $actor) {
            $locked = Collection::query()->whereKey($collection->id)->lockForUpdate()->firstOrFail();

            $this->unwind->removeCollection($locked, $actor);
        });
    }

    /**
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function deleteReturn(ReturnRecord $return, array $actor = []): void
    {
        DB::transaction(function () use ($return, $actor) {
            $locked = ReturnRecord::query()->whereKey($return->id)->lockForUpdate()->firstOrFail();

            $this->unwind->removeReturn($locked, $actor);
        });
    }

    /**
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function cancelDelivery(Delivery $delivery, ?string $reason = null, array $actor = []): Delivery
    {
        return $this->cancelDelivery->cancel($delivery, $reason, $actor, override: true);
    }

    /**
     * An invoice whose goods have left is undone with its order (the delivery is cancelled); one that has not
     * dispatched anything, or was imported, only loses its collections and returns before it is voided.
     *
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function voidInvoice(Invoice $invoice, array $actor = []): Invoice
    {
        return DB::transaction(function () use ($invoice, $actor) {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $order = $locked->so_id !== null ? SalesOrder::query()->whereKey($locked->so_id)->lockForUpdate()->first() : null;

            if ($order?->stock_deducted) {
                $delivery = Delivery::query()->where('so_id', $order->id)->where('status', '!=', 'cancelled')->first();

                if ($delivery !== null) {
                    $this->cancelDelivery->cancel($delivery, null, $actor, override: true);
                } else {
                    $this->unwindOrder($order, null, $actor);
                    $order->update(['status' => 'cancelled']);
                }

                return $locked->fresh();
            }

            if ($locked->status !== 'void') {
                $this->unwind->removeReturns([$locked->id], $actor);
                $this->unwind->removeCollections([$locked->id], $actor);

                return $this->voidInvoice->void($locked->fresh(), $actor);
            }

            return $this->voidInvoice->void($locked, $actor);
        });
    }

    /**
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function deleteOrder(SalesOrder $order, array $actor = []): void
    {
        DB::transaction(function () use ($order, $actor) {
            $locked = SalesOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            $this->unwindOrder($locked, 'Order deleted', $actor);

            // Deliveries restrict the deletion of their order; the invoices stay, void, with no order.
            Delivery::query()->where('so_id', $locked->id)->delete();

            $locked->delete();

            $this->auditLog->record([
                'module' => 'sales',
                'entity_type' => 'SalesOrder',
                'entity_id' => $locked->id,
                'operation' => 'DELETE',
                'user_id' => $actor['actor_id'] ?? null,
                'user_name' => $actor['actor_name'] ?? null,
                'tenant_id' => $locked->tenant_id,
                'warehouse_id' => $locked->warehouse_id,
                'prev_values' => ['number' => $locked->number, 'customer_id' => $locked->customer_id, 'status' => $locked->status, 'total' => (string) $locked->total],
                'ip_address' => $actor['ip_address'] ?? null,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data  Validated request data, `lines` optional.
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function updateOrder(SalesOrder $order, array $data, array $actor = []): SalesOrder
    {
        return DB::transaction(function () use ($order, $data, $actor) {
            $locked = SalesOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'draft') {
                return $this->updateOrder->update($locked, $data, $actor);
            }

            $dispatched = in_array($locked->status, ['invoiced', 'delivered'], true);

            if (! $dispatched || ! $this->changesWhatWasSold($locked, $data)) {
                return $this->updateOrder->apply($locked, $data, $actor, checkStock: ! $dispatched);
            }

            return $this->reissue($locked, $data, $actor);
        });
    }

    /**
     * Reverses the sale, applies the change to the order, and runs it forward again to the status it had.
     *
     * @param  array<string, mixed>  $data
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    private function reissue(SalesOrder $order, array $data, array $actor): SalesOrder
    {
        $invoiceIds = $order->invoices()->pluck('id');

        if (ReturnRecord::query()->whereIn('invoice_id', $invoiceIds)->exists()) {
            throw new AdminOverrideException(__('sales.errors.override_returns_block_edit'));
        }

        $previousStatus = $order->status;
        $delivery = Delivery::query()->where('so_id', $order->id)->first();
        $deliveredOn = $delivery?->only(['delivery_date', 'delivered_at']);
        $demandBefore = $this->pickingDemand($order);

        $collected = $this->unwind->removeCollections($invoiceIds, $actor);
        $this->reverseSale->reverse($order, 'Order edited', $actor);

        // Back to where an order is before it is invoiced, so the change goes through the ordinary rules.
        $order->update(['status' => 'draft']);
        $edited = $this->updateOrder->apply($order->refresh(), $data, $actor);

        $grown = array_keys(array_filter($this->pickingDemand($edited), fn (int $packs, string $key) => $packs > ($demandBefore[$key] ?? 0), ARRAY_FILTER_USE_BOTH));

        if ($grown !== []) {
            return $this->sendBackToWarehouse($edited, $grown, $collected, $delivery, $previousStatus, $actor);
        }

        // Nothing the warehouse has not already prepared was added, so the edit does not send the order back to its queue.
        $edited->lines()->update([
            'fulfilment_status' => SalesOrderLine::FULFILMENT_READY,
            'fulfilment_by' => $actor['actor_id'] ?? null,
            'fulfilment_at' => now(),
        ]);

        $reissued = $this->changeStatus->transition($edited->refresh(), $previousStatus, $actor);

        $invoice = $reissued->invoices()->where('status', '!=', 'void')->latest()->firstOrFail();
        $this->unwind->reapply($collected, $invoice, $actor);

        if ($deliveredOn !== null) {
            Delivery::query()->where('so_id', $order->id)->update($deliveredOn);
        }

        $this->auditLog->record([
            'module' => 'sales',
            'entity_type' => 'SalesOrder',
            'entity_id' => $order->id,
            'operation' => 'UPDATE',
            'user_id' => $actor['actor_id'] ?? null,
            'user_name' => $actor['actor_name'] ?? null,
            'tenant_id' => $order->tenant_id,
            'warehouse_id' => $order->warehouse_id,
            'prev_values' => ['status' => $previousStatus],
            'new_values' => ['status' => $previousStatus, 'reissued' => 'invoice '.($invoice->number ?? $invoice->id), 'collections_kept' => count($collected)],
            'ip_address' => $actor['ip_address'] ?? null,
        ]);

        return $reissued->fresh(['lines']);
    }

    /**
     * The order after an edit that added goods: the sale stays reversed (stock back, invoice void) and the order waits
     * as a draft for the warehouse, with the items that grew pending and the others still ready. Money collected on
     * the old invoice is not carried over to an order that has no invoice, so such an edit is refused until the
     * collections are deleted.
     *
     * @param  list<string>  $grown  Keys (product|warehouse) of what the warehouse has to prepare again.
     * @param  list<array<string, mixed>>  $collected
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    private function sendBackToWarehouse(SalesOrder $edited, array $grown, array $collected, ?Delivery $delivery, string $previousStatus, array $actor): SalesOrder
    {
        if ($collected !== []) {
            throw new AdminOverrideException(__('sales.errors.override_collections_block_regrowth'));
        }

        foreach ($edited->lines()->get() as $line) {
            if (in_array($line->product_id.'|'.($line->warehouse_id ?? $edited->warehouse_id), $grown, true)) {
                continue;
            }

            $line->update([
                'fulfilment_status' => SalesOrderLine::FULFILMENT_READY,
                'fulfilment_by' => $actor['actor_id'] ?? null,
                'fulfilment_at' => now(),
            ]);
        }

        $delivery?->update(['status' => 'cancelled', 'notes' => trim(($delivery->notes ? $delivery->notes."\n" : '').'Cancelled: order edited, back to the warehouse')]);

        $this->auditLog->record([
            'module' => 'sales',
            'entity_type' => 'SalesOrder',
            'entity_id' => $edited->id,
            'operation' => 'UPDATE',
            'user_id' => $actor['actor_id'] ?? null,
            'user_name' => $actor['actor_name'] ?? null,
            'tenant_id' => $edited->tenant_id,
            'warehouse_id' => $edited->warehouse_id,
            'prev_values' => ['status' => $previousStatus],
            'new_values' => ['status' => 'draft', 'sent_back_to_warehouse' => (string) count($grown)],
            'ip_address' => $actor['ip_address'] ?? null,
        ]);

        return $edited->fresh(['lines']);
    }

    /**
     * What the warehouse has to pick for the order, in packs, per product and warehouse (a line without a warehouse of
     * its own is picked from the order's).
     *
     * @return array<string, int>
     */
    private function pickingDemand(SalesOrder $order): array
    {
        $demand = [];

        foreach ($order->lines()->with('product')->get() as $line) {
            $needs = CartonCalculator::packStockNeeds((bool) $line->is_gift, $line->qty, $line->free_qty, $line->unit, $line->product->carton_qty, $line->base_qty);
            $key = $line->product_id.'|'.($line->warehouse_id ?? $order->warehouse_id);
            $demand[$key] = ($demand[$key] ?? 0) + $needs['regular'] + $needs['gift'];
        }

        return $demand;
    }

    /**
     * Whether the edit touches what was sold or how it is paid for; notes, dates and the rep do not.
     *
     * @param  array<string, mixed>  $data
     */
    private function changesWhatWasSold(SalesOrder $order, array $data): bool
    {
        if (array_key_exists('lines', $data)) {
            return true;
        }

        foreach (self::REISSUING_FIELDS as $field) {
            if (! array_key_exists($field, $data) || ($field === 'warehouse_id' && $data[$field] === null)) {
                continue;
            }

            $new = $data[$field];
            $old = $order->getAttribute($field);

            $differs = is_numeric($new) && is_numeric($old)
                ? abs((float) $new - (float) $old) > 0.00001
                : (string) $new !== (string) $old;

            if ($differs) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns, collections, then the sale itself: what an order did to stock, the books and the customer, undone.
     *
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    private function unwindOrder(SalesOrder $order, ?string $reason, array $actor): void
    {
        $invoiceIds = $order->invoices()->pluck('id');

        $this->unwind->removeReturns($invoiceIds, $actor);
        $this->unwind->removeCollections($invoiceIds, $actor);
        $this->reverseSale->reverse($order, $reason, $actor);
    }
}
