<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A payment method is how money is paid or received, and the chart account it moves through: Cash goes through the
 * Cash account, Bank Transfer and Cheque through the Bank account, a till or wallet the company added through its own.
 * It replaces the fixed list of method names and the `accepts_payments` flag on accounts, so there is one list to pick
 * from (GET /collections/payment-methods) and every entry in it is tied to an account.
 *
 * Every company gets the five methods it always had on Cash (1110) and Bank (1120); each account that was flagged as
 * accepting payments and is not one of those two becomes a method of its own.
 */
return new class extends Migration
{
    private const DEFAULTS = [
        ['name' => 'Cash', 'kind' => 'cash', 'account' => '1110'],
        ['name' => 'Bank Transfer', 'kind' => 'bank_transfer', 'account' => '1120'],
        ['name' => 'Cheque', 'kind' => 'cheque', 'account' => '1120'],
        ['name' => 'Credit Card', 'kind' => 'credit_card', 'account' => '1120'],
        ['name' => 'Other', 'kind' => 'other', 'account' => '1120'],
    ];

    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('account_id')->constrained('chart_of_accounts')->restrictOnDelete();
            $table->string('name');
            $table->enum('kind', ['cash', 'bank_transfer', 'cheque', 'credit_card', 'other'])->default('other');
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
        });

        $now = now();

        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            $accounts = DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->pluck('id', 'code');

            foreach (self::DEFAULTS as $default) {
                if (isset($accounts[$default['account']])) {
                    DB::table('payment_methods')->insert([
                        'id' => strtolower((string) Str::ulid()), 'tenant_id' => $tenantId, 'account_id' => $accounts[$default['account']],
                        'name' => $default['name'], 'kind' => $default['kind'], 'active' => true, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            $taken = DB::table('payment_methods')->where('tenant_id', $tenantId)->pluck('name')->all();

            foreach (DB::table('chart_of_accounts')->where('tenant_id', $tenantId)->where('accepts_payments', true)->whereNotIn('code', ['1110', '1120'])->orderBy('code')->get() as $account) {
                $name = in_array($account->name, $taken, true) ? "{$account->name} ({$account->code})" : $account->name;
                $taken[] = $name;

                DB::table('payment_methods')->insert([
                    'id' => strtolower((string) Str::ulid()), 'tenant_id' => $tenantId, 'account_id' => $account->id,
                    'name' => $name, 'kind' => 'bank_transfer', 'active' => (bool) $account->active, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->dropColumn('accepts_payments');
        });
    }

    public function down(): void
    {
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->boolean('accepts_payments')->default(false)->after('active');
        });

        DB::table('chart_of_accounts')->whereIn('id', DB::table('payment_methods')->select('account_id'))->update(['accepts_payments' => true]);

        Schema::dropIfExists('payment_methods');
    }
};
