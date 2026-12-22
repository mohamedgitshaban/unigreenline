<?php

namespace Modules\Sales\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\User;
use Modules\Core\Services\AuditLogService;
use Modules\Inventory\Support\WarehouseAccess;
use Modules\Sales\Exceptions\OrderPreparationException;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;

/**
 * The warehouse's side of an order, before it is invoiced: saying the items are ready, or that some are short.
 * A user works only on the items drawn from warehouses they may see (an administrator or owner, on all of them).
 * Only an order still being prepared (draft or picking) can be worked on.
 */
class PrepareOrderService
{
    public function __construct(
        private readonly WarehouseAccess $access,
        private readonly AuditLogService $auditLog,
        private readonly OrderPreparationNotifier $notifier,
    ) {}

    /**
     * Marks the user's items ready (every one of theirs not yet ready, or just `$lineIds`). Telling the rep when this
     * makes the whole order ready.
     *
     * @param  array<int, string>|null  $lineIds
     */
    public function markReady(SalesOrder $order, User $by, ?array $lineIds = null, ?string $ipAddress = null): SalesOrder
    {
        return DB::transaction(function () use ($order, $by, $lineIds, $ipAddress) {
            $locked = $this->open($order);
            $before = $locked->readiness();
            $mine = $this->mine($locked, $by);

            if ($lineIds !== null) {
                $this->assertOnOrder($locked, $lineIds);
                $mine = $this->only($mine, $lineIds);
            }

            $mine->each(fn (SalesOrderLine $line) => $line->update([
                'fulfilment_status' => SalesOrderLine::FULFILMENT_READY,
                'fulfilment_note' => null,
                'fulfilment_by' => $by->id,
                'fulfilment_at' => now(),
            ]));

            $after = $locked->refresh()->readiness();
            $this->record($locked, $by, $before, $after, $ipAddress);

            if ($after === SalesOrderLine::FULFILMENT_READY && $before !== SalesOrderLine::FULFILMENT_READY) {
                $this->notifier->ready($locked);
            }

            return $locked;
        });
    }

    /**
     * Says these items are short, with a note on what is there, and tells the rep and whoever can move them.
     *
     * @param  array<int, array{line_id: string, note?: ?string}>  $reports
     */
    public function reportShort(SalesOrder $order, User $by, array $reports, ?string $ipAddress = null): SalesOrder
    {
        return DB::transaction(function () use ($order, $by, $reports, $ipAddress) {
            $locked = $this->open($order);
            $before = $locked->readiness();
            $notes = collect($reports)->mapWithKeys(fn (array $report) => [$report['line_id'] => $report['note'] ?? null]);

            $this->assertOnOrder($locked, $notes->keys()->all());
            $lines = $this->only($this->mine($locked, $by), $notes->keys()->all());

            $lines->each(fn (SalesOrderLine $line) => $line->update([
                'fulfilment_status' => SalesOrderLine::FULFILMENT_SHORT,
                'fulfilment_note' => $notes[$line->id],
                'fulfilment_by' => $by->id,
                'fulfilment_at' => now(),
            ]));

            $this->record($locked, $by, $before, $locked->refresh()->readiness(), $ipAddress);
            $this->notifier->short($locked, $lines->fresh(), $by);

            return $locked;
        });
    }

    private function open(SalesOrder $order): SalesOrder
    {
        $locked = SalesOrder::query()->lockForUpdate()->findOrFail($order->id);

        if (in_array($locked->status, ['invoiced', 'delivered'], true)) {
            throw new OrderPreparationException(__('sales.errors.order_already_invoiced'));
        }

        if ($locked->status === 'cancelled') {
            throw new OrderPreparationException(__('sales.errors.order_cancelled'));
        }

        return $locked;
    }

    /**
     * The order's items the user may work on, as they now stand.
     *
     * @return Collection<int, SalesOrderLine>
     */
    private function mine(SalesOrder $order, User $by): Collection
    {
        $visible = $this->access->idsFor($by);

        $mine = $order->lines()->get()->filter(
            fn (SalesOrderLine $line) => $visible === null || in_array($line->warehouse_id ?? $order->warehouse_id, $visible, true),
        )->values();

        if ($mine->isEmpty()) {
            throw new AuthorizationException;
        }

        return $mine;
    }

    /**
     * @param  Collection<int, SalesOrderLine>  $mine
     * @param  array<int, string>  $lineIds
     * @return Collection<int, SalesOrderLine>
     */
    private function only(Collection $mine, array $lineIds): Collection
    {
        $chosen = $mine->whereIn('id', $lineIds)->values();

        if ($chosen->count() !== count(array_unique($lineIds))) {
            throw new AuthorizationException;
        }

        return $chosen;
    }

    /**
     * @param  array<int, string>  $lineIds
     */
    private function assertOnOrder(SalesOrder $order, array $lineIds): void
    {
        if ($order->lines()->whereIn('id', $lineIds)->count() !== count(array_unique($lineIds))) {
            throw new OrderPreparationException(__('sales.errors.line_not_on_order'));
        }
    }

    private function record(SalesOrder $order, User $by, string $before, string $after, ?string $ipAddress): void
    {
        $this->auditLog->record([
            'module' => 'sales',
            'entity_type' => 'SalesOrder',
            'entity_id' => $order->id,
            'operation' => 'UPDATE',
            'user_id' => $by->id,
            'user_name' => $by->name,
            'tenant_id' => $order->tenant_id,
            'warehouse_id' => $order->warehouse_id,
            'prev_values' => ['readiness' => $before],
            'new_values' => ['readiness' => $after],
            'ip_address' => $ipAddress,
        ]);
    }
}
