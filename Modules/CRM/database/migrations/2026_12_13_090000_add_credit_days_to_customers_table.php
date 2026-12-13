<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\CRM\Support\PaymentTerms;

return new class extends Migration
{
    /**
     * `pay_terms` was free text, but only the exact word "Cash" made a customer a cash customer. Terms written any other
     * way ("cash only", "نقدي") counted as credit. They are now read down to Cash or Credit, and the days in "Net 30"
     * move to `credit_days`. This runs before the invoices' cash flag is filled from the customers' terms.
     */
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->unsignedSmallInteger('credit_days')->nullable()->after('pay_terms');
        });

        foreach (DB::table('customers')->whereNotNull('pay_terms')->distinct()->pluck('pay_terms') as $words) {
            $parsed = PaymentTerms::parse($words);

            if ($parsed === null) {
                continue;
            }

            DB::table('customers')->where('pay_terms', $words)->update(['pay_terms' => $parsed['terms'], 'credit_days' => $parsed['days']]);
        }
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('credit_days');
        });
    }
};
