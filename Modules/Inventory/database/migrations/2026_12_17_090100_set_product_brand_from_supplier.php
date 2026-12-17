<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A product's brand is now its supplier's name. What people typed before ("-", "TEST", nothing) is replaced by it,
     * and a product with no supplier has no brand.
     */
    public function up(): void
    {
        DB::statement('UPDATE products SET brand = (SELECT suppliers.name FROM suppliers WHERE suppliers.id = products.supplier_id)');
    }

    /**
     * What was typed is not kept anywhere, so it cannot be put back.
     */
    public function down(): void {}
};
