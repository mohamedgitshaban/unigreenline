<?php

namespace Modules\Inventory\Support;

use Modules\Inventory\Models\Warehouse;

/**
 * The warehouse that stock and orders go to when a sheet (or a person) does not say which: the active warehouse
 * called "Main Warehouse", else the first active one, else a "Main Warehouse" created on the spot.
 */
final class DefaultWarehouse
{
    public const NAME = 'Main Warehouse';

    public static function id(string $tenantId): string
    {
        return Warehouse::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->orderByRaw('name = ? desc', [self::NAME])
            ->orderBy('id')
            ->value('id')
            ?? Warehouse::create(['tenant_id' => $tenantId, 'name' => self::NAME, 'city' => '', 'governorate' => ''])->id;
    }
}
