<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The warehouse says, line by line, whether an order's items are ready before the order can be invoiced: `pending`
 * (not looked at yet), `ready`, or `short` (not enough in the warehouse, waiting for an administrator to move the
 * item to another one). Lines that already exist were handled before this step existed, so they start `ready`; the
 * order form puts new lines in as `pending`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_order_lines', function (Blueprint $table) {
            $table->string('fulfilment_status', 20)->default('ready')->after('subtotal');
            $table->text('fulfilment_note')->nullable()->after('fulfilment_status');
            $table->foreignUlid('fulfilment_by')->nullable()->after('fulfilment_note')->constrained('users')->nullOnDelete();
            $table->timestamp('fulfilment_at')->nullable()->after('fulfilment_by');

            $table->index('fulfilment_status');
        });
    }

    public function down(): void
    {
        Schema::table('sales_order_lines', function (Blueprint $table) {
            $table->dropIndex(['fulfilment_status']);
            $table->dropConstrainedForeignId('fulfilment_by');
            $table->dropColumn(['fulfilment_status', 'fulfilment_note', 'fulfilment_at']);
        });
    }
};
