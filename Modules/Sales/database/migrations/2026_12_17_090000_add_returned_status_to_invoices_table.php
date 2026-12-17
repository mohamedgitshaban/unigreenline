<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const WITH = "'outstanding', 'partial', 'paid', 'overdue', 'void', 'returned'";

    private const WITHOUT = "'outstanding', 'partial', 'paid', 'overdue', 'void'";

    /**
     * An invoice whose whole value came back as returned goods before anything was paid on it used to be called
     * "paid" with 0 paid, as if it had been collected. It is now "returned": nothing is owed on it and nothing was
     * collected. Invoices already in that state are moved over.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE invoices MODIFY status ENUM('.self::WITH.") NOT NULL DEFAULT 'outstanding'");

        DB::table('invoices')->where('status', 'paid')->where('paid', 0)->where('total', '>', 0)->where('returned_total', '>=', DB::raw('total'))->update(['status' => 'returned']);
    }

    public function down(): void
    {
        DB::table('invoices')->where('status', 'returned')->update(['status' => 'paid']);

        DB::statement('ALTER TABLE invoices MODIFY status ENUM('.self::WITHOUT.") NOT NULL DEFAULT 'outstanding'");
    }
};
