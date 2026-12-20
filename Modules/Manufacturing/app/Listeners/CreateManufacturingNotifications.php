<?php

namespace Modules\Manufacturing\Listeners;

use Modules\Core\Models\Notification;
use Modules\Core\Models\User;
use Modules\Manufacturing\Events\FinishedGoodsReceived;
use Modules\Manufacturing\Events\ManufacturingEvent;
use Modules\Manufacturing\Events\MaterialShortageDetected;
use Modules\Manufacturing\Events\MrpPlanningCompleted;
use Modules\Manufacturing\Events\ProductionOrderCancelled;
use Modules\Manufacturing\Events\ProductionOrderCompleted;
use Modules\Manufacturing\Events\QualityCheckFailed;
use Modules\Manufacturing\Models\ProductionOrder;

/**
 * Tells the right people when something they would want to know happens: an order they raised or
 * are assigned to finishes or is cancelled; and the managers of production hear about material
 * shortages, failed quality checks and finished planning runs. In-app notifications only; these
 * events are dispatched after the transaction that caused them commits, so nobody is told about
 * something that was rolled back.
 */
class CreateManufacturingNotifications
{
    public function handle(ManufacturingEvent $event): void
    {
        $message = $this->message($event);

        if ($message === null) {
            return;
        }

        $order = $event->productionOrderId ? ProductionOrder::query()->find($event->productionOrderId) : null;
        $recipients = collect([$order?->created_by, $order?->assigned_to]);

        if ($message['managers']) {
            $recipients = $recipients->merge(
                User::query()->where('tenant_id', $event->tenantId)->get()->filter(fn (User $u) => $u->can('production-orders.confirm'))->pluck('id'),
            );
        }

        foreach ($recipients->filter()->unique() as $userId) {
            Notification::announce([
                'tenant_id' => $event->tenantId,
                'user_id' => $userId,
                'type' => $message['type'],
                'icon' => $message['icon'],
                'link_module' => 'manufacturing',
                'link_id' => $event->productionOrderId ?? ($event->data['run_id'] ?? null),
                'unread' => true,
            ], "manufacturing.notifications.{$message['type']}", $message['params']);
        }
    }

    /**
     * What to say, as a notification type (which names the `manufacturing.notifications.*` language lines) and the
     * values for their placeholders; the words themselves are chosen when the notification is read.
     *
     * @return array{type: string, params: array<string, mixed>, icon: string, managers: bool}|null
     */
    private function message(ManufacturingEvent $event): ?array
    {
        $number = $event->productionOrderId ? (ProductionOrder::query()->whereKey($event->productionOrderId)->value('number') ?? $event->productionOrderId) : null;

        return match (true) {
            $event instanceof MaterialShortageDetected => [
                'type' => 'material_shortage', 'icon' => 'alert', 'managers' => true,
                'params' => ['number' => $number, 'count' => count($event->data['shortages'] ?? [])],
            ],
            $event instanceof QualityCheckFailed => [
                'type' => 'quality_failed', 'icon' => 'alert', 'managers' => true,
                'params' => ['subject' => [
                    'term' => $number ? 'manufacturing.notifications.quality_failed.subject_on' : 'manufacturing.notifications.quality_failed.subject',
                    'params' => [
                        'name' => $event->data['name'] ?? ['term' => 'manufacturing.notifications.quality_failed.default_name', 'default' => 'A check'],
                        'number' => $number,
                    ],
                ]],
            ],
            $event instanceof ProductionOrderCompleted => [
                'type' => 'production_completed', 'icon' => 'check', 'managers' => false,
                'params' => ['number' => $number],
            ],
            $event instanceof ProductionOrderCancelled => [
                'type' => 'production_cancelled', 'icon' => 'x', 'managers' => false,
                'params' => [
                    'number' => $number,
                    'reason' => $event->data['reason'] ?? ['term' => 'manufacturing.notifications.production_cancelled.default_reason', 'default' => 'The order was cancelled.'],
                ],
            ],
            $event instanceof FinishedGoodsReceived => [
                'type' => 'goods_received', 'icon' => 'package', 'managers' => false,
                'params' => ['number' => $number, 'count' => $event->data['good'] ?? 0],
            ],
            $event instanceof MrpPlanningCompleted => [
                'type' => 'mrp_completed', 'icon' => 'calendar', 'managers' => true,
                'params' => [
                    'number' => $event->data['number'] ?? '',
                    'manufacture' => $event->data['stats']['manufacture'] ?? 0,
                    'purchase' => $event->data['stats']['purchase'] ?? 0,
                ],
            ],
            default => null,
        };
    }
}
