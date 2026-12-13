<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The company's own number for an order (`po_number`, unique within the company), and the batch each line is
     * expected to arrive as, so receiving does not have to type it again.
     */
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('po_number', 40)->nullable()->after('tenant_id');
            $table->unique(['tenant_id', 'po_number']);
        });

        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->string('batch_no')->nullable()->after('product_id');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->dropColumn('batch_no');
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'po_number']);
            $table->dropColumn('po_number');
        });
    }
};
