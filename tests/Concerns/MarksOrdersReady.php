<?php

namespace Tests\Concerns;

use Modules\Sales\Models\SalesOrderLine;

/**
 * An order placed through the API waits for the warehouse to say its items are ready before it can be invoiced.
 * Tests about what happens once it is invoiced (stock, accounting) say that step is done here, instead of walking
 * through the warehouse queue each time; the preparation itself is tested in OrderPreparationTest.
 */
trait MarksOrdersReady
{
    protected function markOrderReady(string $orderId): void
    {
        SalesOrderLine::query()->where('so_id', $orderId)->update(['fulfilment_status' => SalesOrderLine::FULFILMENT_READY]);
    }
}
