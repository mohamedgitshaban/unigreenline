<?php

namespace Modules\Inventory\Support;

use Modules\Core\Support\BusinessDate;

/**
 * The one rule for the dates on goods that come into stock, whichever way they arrive (a purchase order, a manual
 * receipt, a free gift): they have to be sellable and could really have been made. Goods that expire today are already
 * unsellable (a batch is good up to the day before its expiry date), so the expiry has to be later than today, and
 * nothing can have been made after today or after it expires. Nothing is ever defaulted: the real dates are required.
 */
final class BatchDateRules
{
    /**
     * @return array<int, string>
     */
    public static function expiry(): array
    {
        return ['required', 'date', 'after:'.BusinessDate::todayString()];
    }

    /**
     * @param  string  $expiryField  The request field holding the expiry date it is compared with, e.g. `receipts.*.exp_date`.
     * @return array<int, string>
     */
    public static function manufactured(string $expiryField): array
    {
        return ['nullable', 'date', "before_or_equal:{$expiryField}", 'before_or_equal:'.BusinessDate::todayString()];
    }
}
