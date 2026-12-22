<?php

namespace Modules\Accounting\Support;

use Modules\Core\Support\TranslatableLine;

/**
 * The words of a journal entry as a language key and its values, plus the kind of document the entry's `ref` is.
 * The English text is rendered from it when the entry is posted, so what is stored cannot drift from the key.
 *
 * @see TranslatableLine for the values a label may carry.
 */
final readonly class JournalLabel
{
    /**
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        public string $key,
        public array $params = [],
        public ?string $refType = null,
    ) {}

    public function english(): string
    {
        return TranslatableLine::render($this->key, $this->params, 'en');
    }
}
