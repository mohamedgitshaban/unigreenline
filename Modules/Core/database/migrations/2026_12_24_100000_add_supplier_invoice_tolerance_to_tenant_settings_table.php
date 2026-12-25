<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            // How far, in percent of the purchase order's total, a supplier's invoice may differ from it when goods are received. 0: it has to match.
            $table->decimal('supplier_invoice_tolerance_pct', 5, 2)->default(0)->after('shipping_cost_paid_by_company');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn('supplier_invoice_tolerance_pct');
        });
    }
};
