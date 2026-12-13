<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marks the asset accounts money is received into — the choices a collection can be paid into. The system Cash
 * (1110) and Bank (1120) accounts are the two every company already has.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->boolean('accepts_payments')->default(false)->after('active');
        });

        DB::table('chart_of_accounts')->whereIn('code', ['1110', '1120'])->update(['accepts_payments' => true]);
    }

    public function down(): void
    {
        Schema::table('chart_of_accounts', function (Blueprint $table) {
            $table->dropColumn('accepts_payments');
        });
    }
};
