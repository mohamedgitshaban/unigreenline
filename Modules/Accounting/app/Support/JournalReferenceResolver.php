<?php

namespace Modules\Accounting\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Accounting\Models\JournalEntry;
use Modules\Core\Models\User;

/**
 * Puts the source document on a page of journal entries: one query per kind of document, however many entries
 * there are. The document is the one the viewer's company owns, and is included only when the viewer may view it
 * (the kind's permission, and the model's policy where it has one); otherwise the kind, label and number still show.
 */
class JournalReferenceResolver
{
    public function __construct(private readonly JournalReferenceRegistry $registry) {}

    /**
     * Sets each entry's `reference` attribute: null, or `{type, type_label, id, number, document}`.
     *
     * @param  iterable<int, JournalEntry>  $entries
     */
    public function attach(iterable $entries, User $viewer): void
    {
        $entries = collect($entries);
        $documents = $this->documentsFor($entries, $viewer);

        foreach ($entries as $entry) {
            $entry->setAttribute('reference', $this->referenceFor($entry, $documents, $viewer));
        }
    }

    /**
     * @param  Collection<int, JournalEntry>  $entries
     * @return array<string, Collection<string, Model>> By kind, then by id.
     */
    private function documentsFor($entries, User $viewer): array
    {
        $documents = [];

        foreach ($entries->whereNotNull('ref_type')->groupBy('ref_type') as $typeName => $group) {
            $type = $this->registry->find($typeName);

            if ($type === null) {
                continue;
            }

            $documents[$typeName] = $type->model::query()
                ->where('tenant_id', $viewer->tenant_id)
                ->whereIn('id', $group->pluck('ref')->unique()->all())
                ->with($type->with)
                ->get()
                ->keyBy('id');
        }

        return $documents;
    }

    /**
     * @param  array<string, Collection<string, Model>>  $documents
     * @return array{type: string, type_label: string, id: string, number: ?string, document: mixed}|null
     */
    private function referenceFor(JournalEntry $entry, array $documents, User $viewer): ?array
    {
        if ($entry->ref_type === null) {
            return null;
        }

        $type = $this->registry->find($entry->ref_type);

        if ($type === null) {
            return ['type' => $entry->ref_type, 'type_label' => $entry->ref_type, 'id' => $entry->ref, 'number' => null, 'document' => null];
        }

        $document = $documents[$type->type][$entry->ref] ?? null;

        return [
            'type' => $type->type,
            'type_label' => __($type->labelKey),
            'id' => $entry->ref,
            'number' => $document === null ? null : $type->numberOf($document),
            'document' => $document !== null && $this->mayView($viewer, $type, $document) ? new ($type->resource)($document) : null,
        ];
    }

    private function mayView(User $viewer, JournalReferenceType $type, Model $document): bool
    {
        if (! $viewer->can($type->permission)) {
            return false;
        }

        return Gate::getPolicyFor($document) === null || Gate::forUser($viewer)->allows('view', $document);
    }
}
