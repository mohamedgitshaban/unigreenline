<?php

namespace Modules\Sales\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\Models\Account;
use Modules\Core\Models\Tenant;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\CustomerCredit;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\ReturnRecord;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

class RepairReturnsTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
    }

    public function test_it_only_lists_what_it_would_do_unless_told_to_apply(): void
    {
        $invoice = $this->returnedAfterPayment(['payment_method_id' => $this->paymentMethodId($this->tenant)]);

        $this->artisan('returns:repair')->assertSuccessful()->expectsOutputToContain('run again with --apply');

        $this->assertDatabaseCount('customer_credits', 0);
        $this->assertDatabaseCount('journal_entries', 0);
        $this->assertSame('0.00', $invoice->customer->fresh()->credit_balance);
    }

    public function test_goods_returned_after_payment_move_from_receivables_to_customer_credit_once(): void
    {
        $invoice = $this->returnedAfterPayment(['payment_method_id' => $this->paymentMethodId($this->tenant)]);

        $this->artisan('returns:repair', ['--apply' => true])->assertSuccessful();
        $this->artisan('returns:repair', ['--apply' => true])->assertSuccessful()->expectsOutputToContain('nothing to repair');

        $this->assertDatabaseCount('customer_credits', 1);
        $this->assertDatabaseHas('customer_credits', ['customer_id' => $invoice->customer_id, 'amount' => '750.00', 'reference' => 'REPAIR-'.$invoice->number]);
        $this->assertSame('750.00', $invoice->customer->fresh()->credit_balance);
        $this->assertSame('0.00', $invoice->customer->fresh()->balance);
        $this->assertSame('750.00', $this->balanceOf('1200'));
        $this->assertSame('750.00', $this->balanceOf('2500'));
    }

    public function test_a_return_credited_beyond_what_the_invoice_billed_is_taken_back(): void
    {
        $customer = Customer::factory()->recycle($this->tenant)->create(['balance' => 4000]);
        $invoice = Invoice::factory()->recycle([$this->tenant, $customer])->create(['subtotal' => 0, 'tax_amount' => 0, 'total' => 0, 'paid' => 0, 'balance' => 0, 'returned_total' => 1000, 'status' => 'paid']);
        ReturnRecord::factory()->recycle($this->tenant)->create(['invoice_id' => $invoice->id, 'customer_id' => $customer->id, 'amount' => 1000]);

        $this->artisan('returns:repair', ['--apply' => true])->assertSuccessful();
        $this->artisan('returns:repair', ['--apply' => true])->assertSuccessful()->expectsOutputToContain('nothing to repair');

        $this->assertSame('0.00', $invoice->fresh()->returned_total);
        $this->assertSame('5000.00', $customer->fresh()->balance);
        $this->assertSame('0.00', $customer->fresh()->credit_balance);
        $this->assertSame('1000.00', $this->balanceOf('1200'));
        $this->assertSame('1000.00', $this->balanceOf('4100'));
        $this->assertDatabaseCount('customer_credits', 0);
    }

    public function test_a_return_that_already_became_customer_credit_is_left_alone(): void
    {
        $invoice = $this->returnedAfterPayment(['payment_method_id' => $this->paymentMethodId($this->tenant)]);
        CustomerCredit::factory()->recycle([$this->tenant, $invoice->customer])->create(['amount' => 750, 'reference' => ReturnRecord::query()->where('invoice_id', $invoice->id)->value('number')]);

        $this->artisan('returns:repair', ['--apply' => true])->assertSuccessful()->expectsOutputToContain('nothing to repair');

        $this->assertDatabaseCount('customer_credits', 1);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    public function test_a_credit_customer_whose_balance_cannot_take_the_correction_back_is_left_for_a_person(): void
    {
        $customer = Customer::factory()->recycle($this->tenant)->create(['balance' => 0]);
        $invoice = Invoice::factory()->recycle([$this->tenant, $customer])->create(['total' => 750, 'paid' => 750, 'balance' => 0, 'returned_total' => 750, 'status' => 'paid', 'payment_method_id' => null]);
        ReturnRecord::factory()->recycle($this->tenant)->create(['invoice_id' => $invoice->id, 'customer_id' => $customer->id, 'amount' => 750]);

        $this->artisan('returns:repair', ['--apply' => true])->assertSuccessful()->expectsOutputToContain('check by hand');

        $this->assertDatabaseCount('customer_credits', 0);
        $this->assertDatabaseCount('journal_entries', 0);
    }

    /**
     * A fully paid 750 invoice whose goods were all returned afterwards, booked the old way (no customer credit).
     *
     * @param  array<string, mixed>  $state
     */
    private function returnedAfterPayment(array $state): Invoice
    {
        $customer = Customer::factory()->recycle($this->tenant)->create(['balance' => 0]);
        $invoice = Invoice::factory()->recycle([$this->tenant, $customer])->create($state + ['total' => 750, 'paid' => 750, 'balance' => 0, 'returned_total' => 750, 'status' => 'paid']);
        ReturnRecord::factory()->recycle($this->tenant)->create(['invoice_id' => $invoice->id, 'customer_id' => $customer->id, 'amount' => 750]);

        return $invoice;
    }

    private function balanceOf(string $code): string
    {
        return Account::query()->where('tenant_id', $this->tenant->id)->where('code', $code)->first()->balance;
    }
}
