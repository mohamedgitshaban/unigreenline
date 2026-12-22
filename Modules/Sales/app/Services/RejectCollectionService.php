<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Support\JournalLabel;
use Modules\Core\Models\User;
use Modules\Core\Services\AuditLogService;
use Modules\Sales\Exceptions\CollectionNotPendingException;
use Modules\Sales\Models\Collection;

/**
 * Finance saying it did not receive what a sales rep collected: the collection is undone (the invoice is open again
 * for that amount, the customer owes it again, the books get the opposite entry) and kept, marked rejected with the
 * reason, so the history shows it was taken and why it did not count. Only a pending collection can be rejected.
 */
class RejectCollectionService
{
    public function __construct(
        private readonly ReverseCollectionService $reverse,
        private readonly AuditLogService $auditLog,
        private readonly CollectionConfirmationNotifier $notifier,
    ) {}

    public function reject(Collection $collection, User $by, string $reason, ?string $ipAddress = null): Collection
    {
        return DB::transaction(function () use ($collection, $by, $reason, $ipAddress) {
            $locked = Collection::query()->with(['account', 'invoice'])->lockForUpdate()->findOrFail($collection->id);

            if (! $locked->isPending()) {
                throw new CollectionNotPendingException;
            }

            $this->reverse->undo(
                $locked,
                new JournalLabel('accounting.journal.collection_rejected', ['collection' => $locked->number ?? $locked->id], 'collection'),
                $by->id,
            );

            $locked->update([
                'status' => Collection::STATUS_REJECTED,
                'rejected_by' => $by->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);

            $this->auditLog->record([
                'module' => 'sales',
                'entity_type' => 'Collection',
                'entity_id' => $locked->id,
                'operation' => 'UPDATE',
                'user_id' => $by->id,
                'user_name' => $by->name,
                'tenant_id' => $locked->tenant_id,
                'prev_values' => ['status' => Collection::STATUS_PENDING],
                'new_values' => ['status' => Collection::STATUS_REJECTED, 'rejection_reason' => $reason],
                'ip_address' => $ipAddress,
            ]);

            $this->notifier->tellCollector($locked, 'rejected');

            return $locked;
        });
    }
}
