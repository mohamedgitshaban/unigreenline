<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Names the chart account a collection was paid into. Collections already recorded take the account their journal
 * entry debited, so the history reads the same as the books.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collections', function (Blueprint $table) {
            $table->foreignUlid('account_id')->nullable()->after('customer_id')->constrained('chart_of_accounts')->nullOnDelete();
        });

        DB::statement(
            'UPDATE collections c '.
            'JOIN journal_entries je ON je.ref = c.id AND je.tenant_id = c.tenant_id AND je.type = \'system\' AND je.reversal_of IS NULL '.
            'JOIN journal_lines jl ON jl.journal_entry_id = je.id AND jl.debit > 0 '.
            'SET c.account_id = jl.account_id'
        );
    }

    public function down(): void
    {
        Schema::table('collections', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_id');
        });
    }
};
