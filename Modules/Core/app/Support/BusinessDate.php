<?php

namespace Modules\Core\Support;

use Carbon\CarbonImmutable;

/**
 * Today's date for the business, which is not today's date on the server.
 *
 * The server keeps its clock in UTC (`app.timezone`), but invoices, deliveries, collections, returns and journal
 * entries are dated by the day it is where the company works (`app.business_timezone`, Cairo). Between midnight and
 * 2 or 3 AM there the server is still on the day before, so a document made in the small hours was dated yesterday.
 * Use this wherever a document date defaults to "today"; timestamps (`created_at`, `delivered_at`) stay in UTC.
 */
class BusinessDate
{
    /**
     * Today's date in the business timezone, at midnight.
     */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(self::todayString());
    }

    /**
     * Today's date in the business timezone as `Y-m-d`.
     */
    public static function todayString(): string
    {
        return CarbonImmutable::now(config('app.business_timezone'))->toDateString();
    }
}
