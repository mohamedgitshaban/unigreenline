<?php

namespace Modules\Sales\Services;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Services\JournalPostingService;
use Modules\Accounting\Support\JournalLabel;
use Modules\Core\Services\AuditLogService;
use Modules\Sales\Exceptions\AdminOverrideException;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\ReturnRecord;

/**
 * Removes the collections and returns made against invoices, undoing what each did (see
 * {@see ReverseCollectionService} and {@see ReverseReturnService}), and puts collections back on a new invoice
 * afterwards. This is what an administrator's delete or edit of a sales order, invoice or delivery needs before the
 * sale itself can be reversed. Each removal is audited. The caller holds the transaction.
 */
class UnwindSalesChainService
{
    /** The collection columns that are carried over when a collection is put back on another invoice. */
    private const KEPT = [
        'tenant_id', 'customer_id', 'account_id', 'payment_method_id', 'collected_by', 'amount', 'status', 'confirmed_by', 'confirmed_at',
        'rejected_by', 'rejected_at', 'rejection_reason', 'reference', 'payment_date', 'notes',
    ];

    public function __construct(
        private readonly ReverseCollectionService $reverseCollection,
        private readonly ReverseReturnService $reverseReturn,
        private readonly JournalPostingService $journalPosting,
        private readonly AuditLogService $auditLog,
    ) {}

    /**
     * Undoes and deletes every collection on these invoices, whatever its state.
     *
     * @param  iterable<string>  $invoiceIds
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     * @return list<array<string, mixed>> The collections as they were, oldest first, for {@see reapply()}.
     */
    public function removeCollections(iterable $invoiceIds, array $actor = []): array
    {
        $removed = [];

        $collections = Collection::query()->whereIn('invoice_id', collect($invoiceIds)->all())->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();

        foreach ($collections as $collection) {
            $removed[] = $collection->only(self::KEPT) + ['number' => $collection->number];
            $this->removeCollection($collection, $actor);
        }

        return $removed;
    }

    /**
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function removeCollection(Collection $collection, array $actor = []): void
    {
        // A rejected collection was undone when it was rejected; there is nothing left to take back.
        if ($collection->status !== Collection::STATUS_REJECTED) {
            $this->reverseCollection->undo(
                $collection,
                new JournalLabel('accounting.journal.collection_deleted', ['collection' => $collection->number ?? $collection->id], 'collection'),
                $actor['actor_id'] ?? null,
            );
        }

        $this->auditLog->record([
            'module' => 'sales',
            'entity_type' => 'Collection',
            'entity_id' => $collection->id,
            'operation' => 'DELETE',
            'user_id' => $actor['actor_id'] ?? null,
            'user_name' => $actor['actor_name'] ?? null,
            'tenant_id' => $collection->tenant_id,
            'prev_values' => ['number' => $collection->number, 'invoice_id' => $collection->invoice_id, 'amount' => (string) $collection->amount, 'status' => $collection->status],
            'ip_address' => $actor['ip_address'] ?? null,
        ]);

        $collection->delete();
    }

    /**
     * Undoes and deletes every sales return made against these invoices.
     *
     * @param  iterable<string>  $invoiceIds
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function removeReturns(iterable $invoiceIds, array $actor = []): int
    {
        $returns = ReturnRecord::query()->whereIn('invoice_id', collect($invoiceIds)->all())->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->get();

        foreach ($returns as $return) {
            $this->removeReturn($return, $actor);
        }

        return $returns->count();
    }

    /**
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function removeReturn(ReturnRecord $return, array $actor = []): void
    {
        $this->reverseReturn->undo($return, $actor['actor_id'] ?? null);

        $this->auditLog->record([
            'module' => 'sales',
            'entity_type' => 'ReturnRecord',
            'entity_id' => $return->id,
            'operation' => 'DELETE',
            'user_id' => $actor['actor_id'] ?? null,
            'user_name' => $actor['actor_name'] ?? null,
            'tenant_id' => $return->tenant_id,
            'warehouse_id' => $return->warehouse_id,
            'prev_values' => ['number' => $return->number, 'invoice_id' => $return->invoice_id, 'amount' => (string) $return->amount, 'qty' => $return->qty, 'restocked' => $return->restocked],
            'ip_address' => $actor['ip_address'] ?? null,
        ]);

        $return->delete();
    }

    /**
     * Puts collections removed by {@see removeCollections()} on the invoice that replaced theirs, with the same
     * numbers, amounts, collectors and finance state (one still waiting for finance is still waiting, its money held
     * in 1130), taking effect on the invoice, the customer and the books again.
     *
     * @param  list<array<string, mixed>>  $collections
     * @param  array{actor_id?: ?string, actor_name?: ?string, ip_address?: ?string}  $actor
     */
    public function reapply(array $collections, Invoice $invoice, array $actor = []): void
    {
        if ($collections === []) {
            return;
        }

        DB::transaction(function () use ($collections, $invoice, $actor) {
            $invoice = Invoice::query()->with('customer')->lockForUpdate()->findOrFail($invoice->id);
            $paid = round((float) $invoice->paid, 2);

            $paying = array_filter($collections, fn (array $row) => $row['status'] !== Collection::STATUS_REJECTED);
            $collected = round(array_sum(array_column($paying, 'amount')), 2);
            $payable = round((float) $invoice->total - (float) $invoice->returned_total, 2);

            if ($collected - $payable > 0.005) {
                throw new AdminOverrideException(__('sales.errors.override_collections_exceed_total', ['paid' => number_format($collected, 2, '.', ''), 'total' => number_format($payable, 2, '.', '')]));
            }

            foreach ($collections as $row) {
                $collection = new Collection;
                $collection->forceFill($row + ['invoice_id' => $invoice->id]);
                $collection->save();

                $this->auditLog->record([
                    'module' => 'sales',
                    'entity_type' => 'Collection',
                    'entity_id' => $collection->id,
                    'operation' => 'INSERT',
                    'user_id' => $actor['actor_id'] ?? null,
                    'user_name' => $actor['actor_name'] ?? null,
                    'tenant_id' => $invoice->tenant_id,
                    'new_values' => ['number' => $collection->number, 'invoice_id' => $invoice->id, 'amount' => (string) $collection->amount, 'status' => $collection->status, 'reason' => 'order re-issued'],
                    'ip_address' => $actor['ip_address'] ?? null,
                ]);

                if ($collection->status === Collection::STATUS_REJECTED) {
                    continue;
                }

                $amount = round((float) $collection->amount, 2);
                $paid = round($paid + $amount, 2);

                if (! $invoice->isCashSale()) {
                    $invoice->customer()->update(['balance' => max(0, (float) $invoice->customer->fresh()->balance - $amount)]);
                }

                $collection->loadMissing('account');

                $this->journalPosting->post(
                    $invoice->tenant_id,
                    $collection->id,
                    new JournalLabel('accounting.journal.collection_received', ['collection' => $collection->number ?? $collection->id, 'invoice' => $invoice->number ?? $invoice->id], 'collection'),
                    [
                        ['account_code' => $collection->isPending() ? ConfirmCollectionService::HELD_ACCOUNT : $collection->account->code, 'debit' => $amount],
                        ['account_code' => '1200', 'credit' => $amount],
                    ],
                    $actor['actor_id'] ?? null,
                    $collection->payment_date,
                );
            }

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
        });
    }
}
