<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An expense names the payment method it is paid by (GET /collections/payment-methods) instead of `cash` or `bank`;
 * approving it credits that method's account. Existing expenses get the company's Cash method for `cash` and its Bank
 * Transfer method for `bank`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignUlid('payment_method_id')->nullable()->after('status')->constrained('payment_methods')->restrictOnDelete();
        });

        foreach (DB::table('payment_methods')->orderBy('created_at')->orderBy('id')->get()->groupBy('tenant_id') as $tenantId => $methods) {
            $cash = $methods->firstWhere('kind', 'cash')?->id;
            $bank = ($methods->firstWhere('name', 'Bank Transfer') ?? $methods->firstWhere('kind', 'bank_transfer'))?->id;

            DB::table('expenses')->where('tenant_id', $tenantId)->where('payment_method', 'cash')->update(['payment_method_id' => $cash]);
            DB::table('expenses')->where('tenant_id', $tenantId)->where('payment_method', 'bank')->update(['payment_method_id' => $bank]);
        }

        Schema::table('expenses', fn (Blueprint $table) => $table->dropColumn('payment_method'));
    }

    public function down(): void
    {
        Schema::table('expenses', fn (Blueprint $table) => $table->enum('payment_method', ['cash', 'bank'])->default('bank')->after('status'));

        DB::table('expenses')->whereIn('payment_method_id', DB::table('payment_methods')->where('kind', 'cash')->select('id'))->update(['payment_method' => 'cash']);

        Schema::table('expenses', fn (Blueprint $table) => $table->dropConstrainedForeignId('payment_method_id'));
    }
};
