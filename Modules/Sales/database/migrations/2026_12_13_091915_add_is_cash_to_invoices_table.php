<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A cash customer's invoice is money still to be picked up, not debt. `is_cash` marks it: it stays open until a
     * collection settles it, but it never turns overdue and the debt totals leave it out.
     *
     * Existing invoices are flagged from their sales order (pay type cash), or from the customer's payment terms when
     * they came in without an order. A cash invoice already marked overdue goes back to what it really is.
     */
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->boolean('is_cash')->default(false)->after('status');
        });

        DB::table('invoices')
            ->whereIn('so_id', DB::table('sales_orders')->where('pay_type', 'cash')->select('id'))
            ->update(['is_cash' => true]);

        DB::table('invoices')
            ->whereNull('so_id')
            ->whereIn('customer_id', DB::table('customers')->where('pay_terms', 'Cash')->select('id'))
            ->update(['is_cash' => true]);

        DB::table('invoices')->where('is_cash', true)->where('status', 'overdue')->where('paid', '>', 0)->update(['status' => 'partial']);
        DB::table('invoices')->where('is_cash', true)->where('status', 'overdue')->update(['status' => 'outstanding']);
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('is_cash');
        });
    }
};
