<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sales stop keeping their own idea of "how it was paid": an order and its invoice name a payment method, or none
 * for a sale on credit (that replaces `sales_orders.pay_type` and `invoices.is_cash`), and a collection or customer
 * payment names the method it was paid by (that replaces their `method` name).
 *
 * Existing rows keep their meaning: a cash order or invoice gets the company's cash method; a collection gets the
 * method of its name that moves through the account it was booked to; a customer credit that came from a return
 * (reference RET-...) was never a payment, so it names no method.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales_orders' => 'status', 'invoices' => 'status', 'collections' => 'account_id', 'customer_credits' => 'customer_id'] as $table => $after) {
            Schema::table($table, function (Blueprint $blueprint) use ($after) {
                $blueprint->foreignUlid('payment_method_id')->nullable()->after($after)->constrained('payment_methods')->restrictOnDelete();
            });
        }

        $methodsByTenant = DB::table('payment_methods')->orderBy('created_at')->orderBy('id')->get()->groupBy('tenant_id');

        foreach ($methodsByTenant as $tenantId => $methods) {
            $cashId = $methods->firstWhere('kind', 'cash')?->id;
            $byName = $methods->pluck('id', 'name');

            if ($cashId !== null) {
                DB::table('sales_orders')->where('tenant_id', $tenantId)->where('pay_type', 'cash')->update(['payment_method_id' => $cashId]);
                DB::table('invoices')->where('tenant_id', $tenantId)->where('is_cash', true)->update(['payment_method_id' => $cashId]);
            }

            $pairs = DB::table('collections')->where('tenant_id', $tenantId)->select('method', 'account_id')->distinct()->get();

            foreach ($pairs as $pair) {
                $onAccount = $methods->where('account_id', $pair->account_id);
                $id = ($pair->account_id === null ? null : ($onAccount->firstWhere('name', $pair->method) ?? $onAccount->first())?->id)
                    ?? $byName[$pair->method]
                    ?? $cashId;

                DB::table('collections')->where('tenant_id', $tenantId)->where('method', $pair->method)
                    ->when($pair->account_id === null, fn ($query) => $query->whereNull('account_id'), fn ($query) => $query->where('account_id', $pair->account_id))
                    ->update(['payment_method_id' => $id]);
            }

            foreach (DB::table('customer_credits')->where('tenant_id', $tenantId)->select('method')->distinct()->pluck('method') as $method) {
                DB::table('customer_credits')->where('tenant_id', $tenantId)->where('method', $method)
                    ->where(fn ($query) => $query->where('method', '!=', 'Other')->orWhereNull('reference')->orWhere('reference', 'not like', 'RET-%'))
                    ->update(['payment_method_id' => $byName[$method] ?? $cashId]);
            }
        }

        Schema::table('sales_orders', fn (Blueprint $table) => $table->dropColumn('pay_type'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('is_cash'));
        Schema::table('collections', fn (Blueprint $table) => $table->dropColumn('method'));
        Schema::table('customer_credits', fn (Blueprint $table) => $table->dropColumn('method'));
    }

    public function down(): void
    {
        Schema::table('sales_orders', fn (Blueprint $table) => $table->enum('pay_type', ['cash', 'credit'])->default('credit')->after('status'));
        Schema::table('invoices', fn (Blueprint $table) => $table->boolean('is_cash')->default(false)->after('status'));
        Schema::table('collections', fn (Blueprint $table) => $table->enum('method', ['Cash', 'Bank Transfer', 'Cheque', 'Credit Card', 'Other'])->default('Cash')->after('amount'));
        Schema::table('customer_credits', fn (Blueprint $table) => $table->enum('method', ['Cash', 'Bank Transfer', 'Cheque', 'Credit Card', 'Other'])->default('Other')->after('amount'));

        DB::table('sales_orders')->whereNotNull('payment_method_id')->update(['pay_type' => 'cash']);
        DB::table('invoices')->whereNotNull('payment_method_id')->update(['is_cash' => true]);

        foreach (DB::table('payment_methods')->get() as $method) {
            $name = match ($method->kind) {
                'cash' => 'Cash', 'bank_transfer' => 'Bank Transfer', 'cheque' => 'Cheque', 'credit_card' => 'Credit Card', default => 'Other',
            };

            DB::table('collections')->where('payment_method_id', $method->id)->update(['method' => $name]);
            DB::table('customer_credits')->where('payment_method_id', $method->id)->update(['method' => $name]);
        }

        foreach (['sales_orders', 'invoices', 'collections', 'customer_credits'] as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropConstrainedForeignId('payment_method_id'));
        }
    }
};
