<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Collection;
use Modules\Core\Models\Notification;
use Modules\Core\Models\User;
use Modules\Inventory\Models\Warehouse;
use Modules\Sales\Models\SalesOrder;
use Modules\Sales\Models\SalesOrderLine;

/**
 * Tells the people an order's preparation concerns: the rep when everything is ready or something is short, the
 * administrators who can move an item when one is short, and the warehouse an item was moved to.
 */
class OrderPreparationNotifier
{
    public function ready(SalesOrder $order): void
    {
        $this->tell($order, [$order->sales_rep_id], 'order.ready', 'check', 'sales.notifications.order_ready', $this->params($order));
    }

    /**
     * @param  Collection<int, SalesOrderLine>  $lines  The items reported short.
     */
    public function short(SalesOrder $order, Collection $lines, User $by): void
    {
        $lines->loadMissing('product', 'warehouse');

        $items = $lines->map(fn (SalesOrderLine $line) => trim(($line->product?->name ?? '').($line->fulfilment_note ? " ({$line->fulfilment_note})" : '')))->implode(', ');

        $decisionMakers = User::query()->where('tenant_id', $order->tenant_id)->where('status', 'active')->get()
            ->filter(fn (User $user) => $user->id !== $by->id && $user->can('order-preparations.reassign'))
            ->pluck('id')->all();

        $this->tell($order, [$order->sales_rep_id, ...$decisionMakers], 'order.short', 'alert', 'sales.notifications.order_short', $this->params($order) + ['items' => $items]);
    }

    public function reassigned(SalesOrder $order, SalesOrderLine $line, Warehouse $to, User $by): void
    {
        $line->loadMissing('product');

        $warehouse = Warehouse::query()->with('users')->find($to->id);
        $recipients = [$order->sales_rep_id, $warehouse?->manager_id, ...($warehouse?->users->pluck('id')->all() ?? [])];

        $this->tell($order, array_values(array_filter(array_diff($recipients, [$by->id]))), 'order.reassigned', 'package', 'sales.notifications.order_reassigned', $this->params($order) + [
            'items' => (string) $line->product?->name,
            'warehouse' => $to->name,
        ]);
    }

    /**
     * @param  array<int, ?string>  $userIds
     * @param  array<string, mixed>  $params
     */
    private function tell(SalesOrder $order, array $userIds, string $type, string $icon, string $key, array $params): void
    {
        foreach (array_unique(array_filter($userIds)) as $userId) {
            Notification::announce([
                'tenant_id' => $order->tenant_id,
                'user_id' => $userId,
                'type' => $type,
                'icon' => $icon,
                'link_module' => 'sales',
                'link_entity' => 'SalesOrder',
                'link_id' => $order->id,
                'link_url' => "/api/v1/sales-orders/{$order->id}",
                'unread' => true,
            ], $key, $params);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function params(SalesOrder $order): array
    {
        $order->loadMissing('customer');

        return ['order' => $order->number ?? $order->id, 'customer' => $order->customer?->name];
    }
}
