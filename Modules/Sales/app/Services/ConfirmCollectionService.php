<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Accounting\Support\JournalLabel;
use Modules\Core\Models\User;
use Modules\Core\Services\AuditLogService;
use Modules\Sales\Exceptions\CollectionNotPendingException;
use Modules\Sales\Models\Collection;

/**
 * Finance saying it received what a sales rep collected: the money leaves "Collections Held by Sales Reps" for the
 * account the customer paid into, and the collection stops being pending. Only a pending collection can be confirmed.
 */
class ConfirmCollectionService
{
    /** Where a pending collection's money sits until finance has it. */
    public const HELD_ACCOUNT = '1130';

    public function __construct(
        private readonly JournalPostingService $journalPosting,
        private readonly AuditLogService $auditLog,
        private readonly CollectionConfirmationNotifier $notifier,
    ) {}

    public function confirm(Collection $collection, User $by, ?string $ipAddress = null): Collection
    {
        return DB::transaction(function () use ($collection, $by, $ipAddress) {
            $locked = Collection::query()->with(['account', 'invoice'])->lockForUpdate()->findOrFail($collection->id);

            if (! $locked->isPending()) {
                throw new CollectionNotPendingException;
            }

            $amount = round((float) $locked->amount, 2);

            $this->journalPosting->post(
                $locked->tenant_id,
                $locked->id,
                new JournalLabel('accounting.journal.collection_confirmed', ['collection' => $locked->number ?? $locked->id], 'collection'),
                [
                    ['account_code' => $locked->account->code, 'debit' => $amount],
                    ['account_code' => self::HELD_ACCOUNT, 'credit' => $amount],
                ],
                $by->id,
            );

            $locked->update(['status' => Collection::STATUS_CONFIRMED, 'confirmed_by' => $by->id, 'confirmed_at' => now()]);

            $this->auditLog->record([
                'module' => 'sales',
                'entity_type' => 'Collection',
                'entity_id' => $locked->id,
                'operation' => 'UPDATE',
                'user_id' => $by->id,
                'user_name' => $by->name,
                'tenant_id' => $locked->tenant_id,
                'prev_values' => ['status' => Collection::STATUS_PENDING],
                'new_values' => ['status' => Collection::STATUS_CONFIRMED],
                'ip_address' => $ipAddress,
            ]);

            $this->notifier->tellCollector($locked, 'confirmed');

            return $locked;
        });
    }
}
