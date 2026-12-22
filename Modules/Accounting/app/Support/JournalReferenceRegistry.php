<?php

namespace Modules\Accounting\Support;

/**
 * Which kinds of document journal entries come from. Every module registers its own in its service provider's
 * boot(), so Accounting never has to know the other modules:
 *
 *     app(JournalReferenceRegistry::class)->register(new JournalReferenceType(
 *         type: 'invoice', labelKey: 'accounting.journal_types.invoice', model: Invoice::class,
 *         resource: InvoiceResource::class, permission: 'invoices.view', with: ['customer'],
 *     ));
 *
 * An entry names its kind in `ref_type`; {@see JournalReferenceResolver} turns that and `ref` into the document.
 */
class JournalReferenceRegistry
{
    /** @var array<string, JournalReferenceType> */
    private array $types = [];

    public function register(JournalReferenceType $type): void
    {
        $this->types[$type->type] = $type;
    }

    public function find(string $type): ?JournalReferenceType
    {
        return $this->types[$type] ?? null;
    }

    /**
     * @return array<string, JournalReferenceType>
     */
    public function all(): array
    {
        return $this->types;
    }
}
