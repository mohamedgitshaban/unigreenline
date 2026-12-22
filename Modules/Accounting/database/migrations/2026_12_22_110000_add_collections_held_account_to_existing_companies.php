<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Accounting\Database\Seeders\AccountSeeder;
use Modules\Core\Models\Tenant;

/**
 * Money a sales rep has collected but finance has not yet confirmed sits in "Collections Held by Sales Reps" (1130).
 * New companies get the account from the seeder; this adds it, and any other standard account that is missing, to the
 * companies that already exist. Safe to repeat: an account that exists is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Tenant::query()->each(fn (Tenant $tenant) => (new AccountSeeder)->seedTenant($tenant));
    }

    public function down(): void
    {
        // Accounts with postings cannot be taken away; an empty one is harmless.
    }
};
