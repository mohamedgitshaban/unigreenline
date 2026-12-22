<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A collection a sales rep takes is a request until finance confirms it received the money. `status` is `pending`
 * (waiting for finance), `confirmed` (finance has the money) or `rejected` (finance did not get it; the collection was
 * undone). Every collection recorded before this is already in the books, so they all start confirmed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collections', function (Blueprint $table) {
            $table->string('status', 20)->default('confirmed')->after('amount');
            $table->foreignUlid('confirmed_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable()->after('confirmed_by');
            $table->foreignUlid('rejected_by')->nullable()->after('confirmed_at')->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable()->after('rejected_by');
            $table->text('rejection_reason')->nullable()->after('rejected_at');

            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('collections', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'status']);
            $table->dropConstrainedForeignId('confirmed_by');
            $table->dropConstrainedForeignId('rejected_by');
            $table->dropColumn(['status', 'confirmed_at', 'rejected_at', 'rejection_reason']);
        });
    }
};
