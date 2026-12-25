<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A warehouse's stock value counted only the whole cartons of its batches, so every loose pack was missing from it
     * (5 packs of a 480 carton of 10 are 240) and the value fell short of the ledger's Inventory account. It is now
     * worked out with the loose packs again, for every warehouse. Nothing but this derived figure is touched.
     */
    public function up(): void
    {
        DB::statement('UPDATE warehouses SET stock_value = COALESCE((
            SELECT SUM((inventory_batches.qty_cartons * products.carton_qty + inventory_batches.qty_packs) * inventory_batches.cost_per_carton / GREATEST(products.carton_qty, 1))
            FROM inventory_batches
            JOIN products ON products.id = inventory_batches.product_id
            WHERE inventory_batches.warehouse_id = warehouses.id
        ), 0)');
    }

    /**
     * A repair of a derived figure: there is nothing to put back.
     */
    public function down(): void {}
};
