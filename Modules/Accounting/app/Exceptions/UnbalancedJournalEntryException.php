<?php

namespace Modules\Accounting\Exceptions;

use RuntimeException;

class UnbalancedJournalEntryException extends RuntimeException
{
    public function __construct(public readonly float $totalDebits, public readonly float $totalCredits)
    {
        parent::__construct(
            __('accounting.errors.journal_unbalanced', ['debits' => $totalDebits, 'credits' => $totalCredits])
        );
    }
}
