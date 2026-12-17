<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every customer got a credit limit of 50,000 — the column's default, never a figure anyone agreed with the
     * customer. A customer with no credit limit (null) now has unlimited credit, and that is what one created without a
     * limit (typed in or imported) gets. The customers still on exactly 50,000 are the ones that were never given a
     * limit, so they are set to unlimited.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->decimal('credit_limit', 14, 2)->nullable()->default(null)->change();
        });

        DB::table('customers')->where('credit_limit', 50000)->update(['credit_limit' => null]);
    }

    /**
     * Back to a limit of 50,000 for every customer without one.
     */
    public function down(): void
    {
        DB::table('customers')->whereNull('credit_limit')->update(['credit_limit' => 50000]);

        Schema::table('customers', function (Blueprint $table) {
            $table->decimal('credit_limit', 14, 2)->default(50000)->nullable(false)->change();
        });
    }
};
