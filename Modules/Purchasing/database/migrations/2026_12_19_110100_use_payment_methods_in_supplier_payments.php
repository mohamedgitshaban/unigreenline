<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A supplier payment names the payment method it was paid by (GET /collections/payment-methods) instead of `cash` or
 * `bank`; the entry credits that method's account. Existing payments get the company's Cash method for `cash` and its
 * Bank Transfer method for `bank`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->foreignUlid('payment_method_id')->nullable()->after('amount')->constrained('payment_methods')->restrictOnDelete();
        });

        foreach (DB::table('payment_methods')->orderBy('created_at')->orderBy('id')->get()->groupBy('tenant_id') as $tenantId => $methods) {
            $cash = $methods->firstWhere('kind', 'cash')?->id;
            $bank = ($methods->firstWhere('name', 'Bank Transfer') ?? $methods->firstWhere('kind', 'bank_transfer'))?->id;

            DB::table('supplier_payments')->where('tenant_id', $tenantId)->where('method', 'cash')->update(['payment_method_id' => $cash]);
            DB::table('supplier_payments')->where('tenant_id', $tenantId)->where('method', 'bank')->update(['payment_method_id' => $bank]);
        }

        Schema::table('supplier_payments', fn (Blueprint $table) => $table->dropColumn('method'));
    }

    public function down(): void
    {
        Schema::table('supplier_payments', fn (Blueprint $table) => $table->enum('method', ['cash', 'bank'])->default('bank')->after('amount'));

        DB::table('supplier_payments')->whereIn('payment_method_id', DB::table('payment_methods')->where('kind', 'cash')->select('id'))->update(['method' => 'cash']);

        Schema::table('supplier_payments', fn (Blueprint $table) => $table->dropConstrainedForeignId('payment_method_id'));
    }
};
