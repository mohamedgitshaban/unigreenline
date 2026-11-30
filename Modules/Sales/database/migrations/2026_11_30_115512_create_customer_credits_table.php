<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A payment received that settles no invoice: the customer paid more than they owed (or owed nothing).
     * Each row adds to the customer's `credit_balance` and was posted Dr Cash/Bank / Cr Customer Credits (2500).
     */
    public function up(): void
    {
        Schema::create('customer_credits', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('customer_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('collected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 14, 2);
            $table->enum('method', ['Cash', 'Bank Transfer', 'Cheque', 'Credit Card', 'Other']);
            $table->string('reference')->nullable();
            $table->date('payment_date');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'customer_id']);
            $table->index(['tenant_id', 'reference']);
        });

        DB::statement('ALTER TABLE customer_credits ADD CONSTRAINT chk_customer_credits_amount_positive CHECK (amount > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_credits');
    }
};
