<?php

namespace Modules\Accounting\Console\Commands;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Support\JournalReferenceRegistry;
use Modules\Accounting\Support\LegacyJournalDescriptions;

/**
 * Brings journal entries posted before they kept a document type and a translatable wording up to date: finds the
 * document an entry's `ref` points at among the registered kinds, sets `ref_type`, and, when the old sentence is
 * recognised, sets the language key and values (and rewrites the stored English text with document numbers).
 *
 * Entries typed by hand are never touched. An entry whose sentence is not recognised keeps its text. Safe to run
 * again: only entries without a key are looked at, and nothing is written when nothing would change.
 */
class BackfillJournalReferences extends Command
{
    protected $signature = 'accounting:backfill-journal-references {--dry-run : Say what would change without writing anything}';

    protected $description = 'Give journal entries posted earlier their document type and a translatable wording';

    public function handle(JournalReferenceRegistry $registry): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $scanned = $updated = $typed = $worded = $unrecognised = 0;

        JournalEntry::query()
            ->where('type', '!=', 'manual')
            ->whereNull('description_key')
            ->chunkById(500, function (Collection $entries) use ($registry, $dryRun, &$scanned, &$updated, &$typed, &$worded, &$unrecognised) {
                $documents = $this->documentsOf($entries, $registry);
                $numbers = [];

                foreach ($entries as $entry) {
                    $scanned++;
                    $ref = (string) $entry->ref;
                    $found = $documents[$entry->tenant_id][$ref] ?? null;
                    $refType = $entry->ref_type ?? $found['type'] ?? null;
                    $numberOf = $this->numberLookup($entry->tenant_id, $registry, $numbers);
                    $label = LegacyJournalDescriptions::label($entry->description, $refType, $found['number'] ?? $ref, $numberOf);

                    $changes = [];

                    if ($entry->ref_type === null && $refType !== null) {
                        $changes['ref_type'] = $refType;
                        $typed++;
                    }

                    if ($label !== null) {
                        $changes += ['description' => $label->english(), 'description_key' => $label->key, 'description_params' => $label->params];
                        $worded++;
                    } else {
                        $unrecognised++;
                    }

                    if ($changes === []) {
                        continue;
                    }

                    $updated++;

                    if (! $dryRun) {
                        $entry->forceFill($changes)->saveQuietly();
                    }
                }
            });

        $this->info(sprintf(
            '%s %d of %d entries (document type set on %d, wording set on %d); wording not recognised on %d.',
            $dryRun ? 'Would update' : 'Updated', $updated, $scanned, $typed, $worded, $unrecognised,
        ));

        return self::SUCCESS;
    }

    /**
     * For each company and `ref` among these entries, the kind of document it is and that document's number: one
     * query per kind and company, however many entries there are.
     *
     * @param  Collection<int, JournalEntry>  $entries
     * @return array<string, array<string, array{type: string, number: string}>>
     */
    private function documentsOf(Collection $entries, JournalReferenceRegistry $registry): array
    {
        $refs = [];

        foreach ($entries as $entry) {
            if (preg_match('/^[0-9a-z]{26}$/i', (string) $entry->ref)) {
                $refs[$entry->tenant_id][$entry->ref] = $entry->ref;
            }
        }

        $found = [];

        foreach ($registry->all() as $type) {
            foreach ($refs as $tenantId => $ids) {
                foreach ($type->model::query()->where('tenant_id', $tenantId)->whereKey(array_values($ids))->get() as $document) {
                    $found[$tenantId][$document->getKey()] ??= ['type' => $type->type, 'number' => $type->numberOf($document) ?? $document->getKey()];
                }
            }
        }

        return $found;
    }

    /**
     * The number of the document of a kind and an id, remembered across entries; the id itself when there is no such document.
     *
     * @param  array<string, string>  $remembered
     * @return Closure(string, string): string
     */
    private function numberLookup(string $tenantId, JournalReferenceRegistry $registry, array &$remembered): Closure
    {
        return function (string $kind, string $id) use ($tenantId, $registry, &$remembered): string {
            $key = "{$tenantId}|{$kind}|{$id}";

            if (! array_key_exists($key, $remembered)) {
                $type = $registry->find($kind);
                $document = $type !== null && preg_match('/^[0-9a-z]{26}$/i', $id)
                    ? $type->model::query()->where('tenant_id', $tenantId)->whereKey($id)->first()
                    : null;
                $remembered[$key] = $document !== null ? ($type->numberOf($document) ?? $id) : $id;
            }

            return $remembered[$key];
        };
    }
}
