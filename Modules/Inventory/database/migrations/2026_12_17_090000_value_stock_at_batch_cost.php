<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stock was valued at the product's own cost, which imported products never had (0), so warehouse stock values
     * fell far below the ledger's Inventory account. A warehouse's stock value is now what its batches cost, and a
     * product with no cost of its own takes the cost of the batch received most recently. Products that already have
     * a cost are left alone.
     */
    public function up(): void
    {
        DB::table('products')->where('pack_cost_price', 0)->chunkById(200, function ($products) {
            foreach ($products as $product) {
                $cost = DB::table('inventory_batches')
                    ->where('product_id', $product->id)
                    ->where('is_free_gift', false)
                    ->where('cost_per_carton', '>', 0)
                    ->orderByDesc('rcv_date')
                    ->orderByDesc('created_at')
                    ->value('cost_per_carton');

                if ($cost !== null) {
                    // The carton size was a column of the product then; it is now the largest of its units.
                    $cartonQty = Schema::hasColumn('products', 'carton_qty') ? $product->carton_qty : DB::table('product_units')->where('product_id', $product->id)->max('base_qty');

                    DB::table('products')->where('id', $product->id)->update(['pack_cost_price' => round((float) $cost / max(1, (int) $cartonQty), 2)]);
                }
            }
        });

        DB::statement('UPDATE warehouses SET stock_value = COALESCE((SELECT SUM(inventory_batches.qty_cartons * inventory_batches.cost_per_carton) FROM inventory_batches WHERE inventory_batches.warehouse_id = warehouses.id), 0)');
    }

    /**
     * A repair of derived figures: there is nothing to put back.
     */
    public function down(): void {}
};
