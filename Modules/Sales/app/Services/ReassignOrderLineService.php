<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Models\User;
use Modules\Core\Services\AuditLogService;
use Modules\Inventory\Models\Warehouse;
use Modules\Inventory\Services\FefoStockService;
use Modules\Sales\Exceptions\OrderPreparationException;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;
use Modules\Sales\Support\StockLines;

/**
 * An administrator moving one item of an order to another warehouse, usually because the first one reported it short.
 * The other warehouse has to have enough of it; the item then goes back to `pending` for that warehouse to prepare.
 */
class ReassignOrderLineService
{
    public function __construct(
        private readonly FefoStockService $stock,
        private readonly AuditLogService $auditLog,
        private readonly OrderPreparationNotifier $notifier,
    ) {}

    public function reassign(SalesOrder $order, SalesOrderLine $line, Warehouse $to, User $by, ?string $ipAddress = null): SalesOrder
    {
        return DB::transaction(function () use ($order, $line, $to, $by, $ipAddress) {
            $locked = SalesOrder::query()->lockForUpdate()->findOrFail($order->id);

            if (in_array($locked->status, ['invoiced', 'delivered'], true)) {
                throw new OrderPreparationException(__('sales.errors.order_already_invoiced'));
            }

            if ($locked->status === 'cancelled') {
                throw new OrderPreparationException(__('sales.errors.order_cancelled'));
            }

            $current = $locked->lines()->findOrFail($line->id);
            $from = $current->warehouse_id ?? $locked->warehouse_id;

            if ($from === $to->id) {
                throw new OrderPreparationException(__('sales.errors.line_already_in_warehouse'));
            }

            $this->assertEnoughStock($locked, $current, $to);

            $before = $locked->readiness();

            $current->update([
                'warehouse_id' => $to->id,
                'fulfilment_status' => SalesOrderLine::FULFILMENT_PENDING,
                'fulfilment_note' => null,
                'fulfilment_by' => null,
                'fulfilment_at' => null,
            ]);

            $this->auditLog->record([
                'module' => 'sales',
                'entity_type' => 'SalesOrder',
                'entity_id' => $locked->id,
                'operation' => 'UPDATE',
                'user_id' => $by->id,
                'user_name' => $by->name,
                'tenant_id' => $locked->tenant_id,
                'warehouse_id' => $to->id,
                'prev_values' => ['line' => $current->id, 'warehouse_id' => $from, 'readiness' => $before],
                'new_values' => ['line' => $current->id, 'warehouse_id' => $to->id, 'readiness' => $locked->refresh()->readiness()],
                'ip_address' => $ipAddress,
            ]);

            $this->notifier->reassigned($locked, $current, $to, $by);

            return $locked;
        });
    }

    private function assertEnoughStock(SalesOrder $order, SalesOrderLine $line, Warehouse $to): void
    {
        $line->loadMissing('product');
        $moved = $line->replicate()->forceFill(['warehouse_id' => $to->id])->setRelation('product', $line->product);

        $shortfalls = $this->stock->checkAvailability(StockLines::fromOrderLines([$moved], $order->warehouse_id));

        if ($shortfalls !== []) {
            throw new OrderPreparationException(__('sales.errors.other_warehouse_short', [
                'available' => $shortfalls[0]['available'],
                'needed' => $shortfalls[0]['needed'],
                'unit' => __('sales.units.'.($shortfalls[0]['unit'] ?? 'carton')),
            ]));
        }
    }
}
