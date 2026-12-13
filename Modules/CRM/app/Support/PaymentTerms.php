<?php

namespace Modules\CRM\Support;

/**
 * A customer pays Cash or on Credit. Only the stored word decides how his sales are treated, so however the terms
 * are written ("cash only", "نقدي", "Account", "Net 45", "30 days") they are read down to one of the two, plus the
 * days a credit customer has to pay when the words say so.
 */
class PaymentTerms
{
    public const CASH = 'Cash';

    public const CREDIT = 'Credit';

    /**
     * @return array{terms: string, days: ?int}|null Null when the words mean neither cash nor credit.
     */
    public static function parse(string $words): ?array
    {
        $text = mb_strtolower(trim($words));

        if (str_contains($text, 'cash') || str_contains($text, 'نقد')) {
            return ['terms' => self::CASH, 'days' => null];
        }

        if (! preg_match('/\b(credit|account|net)\b|days?|آجل|اجل|أجل|يوم/u', $text)) {
            return null;
        }

        return ['terms' => self::CREDIT, 'days' => preg_match('/\d+/', $text, $days) ? (int) $days[0] : null];
    }
}
