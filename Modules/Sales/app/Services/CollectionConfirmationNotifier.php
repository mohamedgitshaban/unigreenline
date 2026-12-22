<?php

namespace Modules\Sales\Services;

use Modules\Core\Models\Notification;
use Modules\Core\Models\User;
use Modules\Sales\Models\Collection;

/**
 * Tells finance a collection is waiting for them, and tells the rep who took it what finance decided.
 */
class CollectionConfirmationNotifier
{
    /**
     * Everyone who can confirm collections is asked, except whoever took this one.
     */
    public function askFinance(Collection $collection): void
    {
        $params = $this->params($collection);

        User::query()->where('tenant_id', $collection->tenant_id)->where('status', 'active')->get()
            ->filter(fn (User $user) => $user->id !== $collection->collected_by && $user->can('collections.confirm'))
            ->each(fn (User $user) => $this->announce($collection, $user->id, 'collection.pending', 'alert', 'sales.notifications.collection_pending', $params));
    }

    /**
     * @param  'confirmed'|'rejected'  $outcome
     */
    public function tellCollector(Collection $collection, string $outcome): void
    {
        if ($collection->collected_by === null) {
            return;
        }

        $this->announce(
            $collection, $collection->collected_by, "collection.{$outcome}", $outcome === 'confirmed' ? 'check' : 'x',
            "sales.notifications.collection_{$outcome}", $this->params($collection),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function params(Collection $collection): array
    {
        $collection->loadMissing('collectedBy', 'customer');

        return [
            'collection' => $collection->number ?? $collection->id,
            'amount' => number_format((float) $collection->amount, 2, '.', ''),
            'customer' => $collection->customer?->name,
            'rep' => $collection->collectedBy?->name,
            'reason' => $collection->rejection_reason,
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function announce(Collection $collection, string $userId, string $type, string $icon, string $key, array $params): void
    {
        Notification::announce([
            'tenant_id' => $collection->tenant_id,
            'user_id' => $userId,
            'type' => $type,
            'icon' => $icon,
            'link_module' => 'sales',
            'link_entity' => 'Collection',
            'link_id' => $collection->id,
            'link_url' => "/api/v1/collections/{$collection->id}",
            'unread' => true,
        ], $key, $params);
    }
}
