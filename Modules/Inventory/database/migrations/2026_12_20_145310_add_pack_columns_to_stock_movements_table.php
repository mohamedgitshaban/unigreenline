<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            // qty_cartons is what the batch's whole cartons changed by; qty_packs is what its loose packs changed by.
            // A sale of 250 packs from a full batch of 200-pack cartons is -2 cartons and +150 loose packs.
            $table->integer('qty_packs')->default(0)->after('qty_cartons');
            // The unit the order was placed in, and how many of it moved (negative when stock left). Null for the
            // movements that only ever deal in whole cartons.
            $table->foreignUlid('unit_id')->nullable()->after('qty_packs')->constrained('units')->nullOnDelete();
            $table->decimal('unit_qty', 14, 4)->nullable()->after('unit_id');
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unit_id');
            $table->dropColumn(['qty_packs', 'unit_qty']);
        });
    }
};
