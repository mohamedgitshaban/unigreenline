<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_order_lines', function (Blueprint $table) {
            // What is left of the quantity after the whole cartons (qty_cartons): fewer packs than one carton holds.
            $table->unsignedInteger('qty_packs')->default(0)->after('qty_cartons');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->dropColumn('qty_packs');
        });
    }
};
