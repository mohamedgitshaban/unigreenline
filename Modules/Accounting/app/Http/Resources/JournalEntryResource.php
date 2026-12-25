<?php

namespace Modules\Accounting\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Http\Resources\UserResource;

class JournalEntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'created_by' => UserResource::make($this->createdBy),
            'ref' => $this->ref,
            // Set by JournalReferenceResolver: the kind of document, its number and the document itself, or null.
            'reference' => $this->resource->getAttribute('reference'),
            'description' => $this->localizedDescription(),
            // What the entry's own lines debit (= credit), so it never follows the document the entry points at.
            'amount' => number_format((float) $this->totalDebit(), 2, '.', ''),
            'entry_date' => $this->entry_date->toDateString(),
            'type' => $this->type,
            'posted' => $this->posted,
            'reversal_of' => $this->reversal_of,
            'reversed_at' => $this->reversed_at,
            // Paginated at GET /journal-entries/{id}/lines.
            'lines_count' => $this->whenCounted('lines'),
        ];
    }

    /**
     * The sum of the entry's debit lines: the one the query already added up, or, for an entry loaded on its own
     * (a new or reversed one), asked for here. An entry without lines has the sum 0 and is not asked again.
     */
    private function totalDebit(): float|string|null
    {
        $attributes = $this->resource->getAttributes();

        return array_key_exists('total_debit', $attributes) ? $attributes['total_debit'] : $this->resource->lines()->sum('debit');
    }
}
