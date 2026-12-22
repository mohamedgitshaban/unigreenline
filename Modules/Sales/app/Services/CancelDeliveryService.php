<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Services\AuditLogService;
use Modules\Sales\Exceptions\DeliveryNotCancellableException;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\Delivery;
use Modules\Sales\Models\ReturnRecord;
use Modules\Sales\Models\SalesOrder;

/**
 * Cancels a delivery whose goods have left the warehouse, undoing everything the sale did: the cartons go back
 * into the batches they were taken from (read off the stock ledger), the cost of goods sold is reversed, the
 * invoice is voided (reversing the revenue and the customer's balance), and the order and delivery end up
 * cancelled. Refused once money was collected or goods were returned against the invoice, since those have to
 * be dealt with first.
 */
class CancelDeliveryService
{
    public function __construct(
        private readonly ReverseSaleService $reverseSale,
        private readonly UnwindSalesChainService $unwind,
        private readonly AuditLogService $auditLog,
    ) {}

    /**
     * `$override` is for an administrator: the collections and returns made against the order are undone and removed
     * first, instead of the cancellation being refused.
     *
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function cancel(Delivery $delivery, ?string $reason = null, array $actor = [], bool $override = false): Delivery
    {
        return DB::transaction(function () use ($delivery, $reason, $actor, $override) {
            $locked = Delivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'cancelled') {
                throw new DeliveryNotCancellableException(__('sales.errors.delivery_already_cancelled'));
            }

            $order = SalesOrder::query()->whereKey($locked->so_id)->lockForUpdate()->firstOrFail();

            if (! $order->stock_deducted || ! in_array($order->status, ['invoiced', 'delivered'], true)) {
                throw new DeliveryNotCancellableException(__('sales.errors.delivery_not_dispatched'));
            }

            $invoices = $order->invoices()->get();
            $invoiceIds = $invoices->pluck('id');

            if ($override) {
                $this->unwind->removeReturns($invoiceIds, $actor);
                $this->unwind->removeCollections($invoiceIds, $actor);
            } else {
                if (Collection::query()->counted()->whereIn('invoice_id', $invoiceIds)->exists()) {
                    throw new DeliveryNotCancellableException(__('sales.errors.delivery_has_collections'));
                }

                if (ReturnRecord::query()->whereIn('invoice_id', $invoiceIds)->exists()) {
                    throw new DeliveryNotCancellableException(__('sales.errors.delivery_has_returns'));
                }
            }

            $this->reverseSale->reverse($order, $reason, $actor);

            $order->update(['status' => 'cancelled']);
            $locked->update([
                'status' => 'cancelled',
                'notes' => trim(($locked->notes ? $locked->notes."\n" : '').'Cancelled'.($reason ? ": {$reason}" : '')),
            ]);

            $this->auditLog->record([
                'module' => 'sales',
                'entity_type' => 'Delivery',
                'entity_id' => $locked->id,
                'operation' => 'UPDATE',
                'user_id' => $actor['actor_id'] ?? null,
                'user_name' => $actor['actor_name'] ?? null,
                'tenant_id' => $locked->tenant_id,
                'warehouse_id' => $order->warehouse_id,
                'prev_values' => ['status' => $delivery->status],
                'new_values' => ['status' => 'cancelled', 'reason' => $reason],
                'ip_address' => $actor['ip_address'] ?? null,
            ]);

            return $locked->fresh();
        });
    }
}
