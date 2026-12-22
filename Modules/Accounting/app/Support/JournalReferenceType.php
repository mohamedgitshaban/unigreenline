<?php

namespace Modules\Accounting\Support;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One kind of document a journal entry can come from (an invoice, a payroll run...): what to call it, which model
 * and API resource show it, the permission that lets someone see it, and the relations its resource needs loaded.
 */
final readonly class JournalReferenceType
{
    /**
     * @param  class-string<Model>  $model
     * @param  class-string<JsonResource>  $resource
     * @param  array<int, string>  $with  Relations the resource reads.
     * @param  (Closure(Model): ?string)|null  $number  What identifies the document to a reader; its `number` column when left out.
     */
    public function __construct(
        public string $type,
        public string $labelKey,
        public string $model,
        public string $resource,
        public string $permission,
        public array $with = [],
        public ?Closure $number = null,
    ) {}

    public function numberOf(Model $document): ?string
    {
        $number = $this->number === null ? $document->getAttribute('number') : ($this->number)($document);

        return $number === null ? null : (string) $number;
    }
}
