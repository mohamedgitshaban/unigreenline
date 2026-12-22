<?php

namespace Modules\Accounting\Services;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Exceptions\UnbalancedJournalEntryException;
use Modules\Accounting\Exceptions\UnknownAccountCodeException;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Support\JournalLabel;
use Modules\Core\Support\BusinessDate;

/**
 * Auto-posts balanced double-entry journal entries (spec §5.3). Business
 * events call post() with account codes, not account ids — the codes in
 * config('accounting.seed_codes') are the contract auto-posting logic
 * depends on staying stable.
 *
 * A description is plain text, or a {@see JournalLabel}: a language key with its values and the kind of document
 * `$ref` is. A label is stored as it is and its English text is kept in `description`.
 */
class JournalPostingService
{
    /**
     * @param  array<int, array{account_code: string, debit?: float, credit?: float}>  $lines
     */
    public function post(
        string $tenantId,
        string $ref,
        string|JournalLabel $description,
        array $lines,
        ?string $createdBy = null,
        ?DateTimeInterface $entryDate = null,
        string $type = 'system',
        ?string $reversalOf = null,
    ): JournalEntry {
        $totalDebits = round(array_sum(array_column($lines, 'debit')), 2);
        $totalCredits = round(array_sum(array_column($lines, 'credit')), 2);

        if ($totalDebits !== $totalCredits) {
            throw new UnbalancedJournalEntryException($totalDebits, $totalCredits);
        }

        $label = $description instanceof JournalLabel ? $description : null;

        return DB::transaction(function () use ($tenantId, $ref, $description, $label, $lines, $createdBy, $entryDate, $type, $reversalOf) {
            $entry = JournalEntry::create([
                'tenant_id' => $tenantId,
                'created_by' => $createdBy,
                'ref' => $ref,
                'ref_type' => $label?->refType,
                'type' => $type,
                'reversal_of' => $reversalOf,
                'description' => $label?->english() ?? $description,
                'description_key' => $label?->key,
                'description_params' => $label?->params,
                'entry_date' => $entryDate ?? BusinessDate::today(),
                'posted' => true,
            ]);

            foreach ($lines as $line) {
                $account = Account::query()
                    ->where('tenant_id', $tenantId)
                    ->where('code', $line['account_code'])
                    ->first();

                if (! $account) {
                    throw new UnknownAccountCodeException($line['account_code']);
                }

                $debit = $line['debit'] ?? 0;
                $credit = $line['credit'] ?? 0;

                $entry->lines()->create([
                    'account_id' => $account->id,
                    'account_code' => $account->code,
                    'account_name' => $account->name,
                    'debit' => $debit,
                    'credit' => $credit,
                ]);

                $account->applyPosting($debit, $credit);
            }

            return $entry->load('lines');
        });
    }
}
