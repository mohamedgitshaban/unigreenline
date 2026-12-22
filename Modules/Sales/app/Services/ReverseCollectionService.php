<?php

namespace Modules\Sales\Services;

use Modules\Accounting\Services\JournalPostingService;
use Modules\Accounting\Support\JournalLabel;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\Invoice;

/**
 * Takes a collection's effects back: what the invoice has been paid goes down, the customer owes it again (unless it
 * was a cash sale, which never raised what he owes), and the books get the opposite entry. The collection itself is
 * left as it is for the caller to mark rejected or remove, so rejecting a pending collection and an administrator
 * deleting one in any state share this one reversal.
 *
 * The caller holds the transaction.
 */
class ReverseCollectionService
{
    public function __construct(private readonly JournalPostingService $journalPosting) {}

    public function undo(Collection $collection, JournalLabel $label, ?string $actorId = null): void
    {
        $collection->loadMissing('account');

        $invoice = Invoice::query()->with('customer')->lockForUpdate()->findOrFail($collection->invoice_id);
        $amount = round((float) $collection->amount, 2);

        // A voided invoice has been closed at nothing; there is no balance to give back to it.
        if ($invoice->status !== 'void') {
            $paid = max(0, round((float) $invoice->paid - $amount, 2));
            $balance = round((float) $invoice->total - $paid - (float) $invoice->returned_total, 2);

            $invoice->update([
                'paid' => $paid,
                'balance' => $balance,
                'status' => match (true) {
                    $balance <= 0 => $paid > 0 ? 'paid' : 'returned',
                    $paid > 0 => 'partial',
                    default => 'outstanding',
                },
            ]);

            if (! $invoice->isCashSale()) {
                $invoice->customer()->update(['balance' => round((float) $invoice->customer->balance + $amount, 2)]);
            }
        }

        $this->journalPosting->post(
            $collection->tenant_id,
            $collection->id,
            $label,
            [
                ['account_code' => '1200', 'debit' => $amount],
                ['account_code' => $collection->isPending() ? ConfirmCollectionService::HELD_ACCOUNT : $collection->account->code, 'credit' => $amount],
            ],
            $actorId,
        );
    }
}
