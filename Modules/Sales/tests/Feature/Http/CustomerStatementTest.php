<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\CustomerCredit;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\ReturnRecord;
use Modules\Sales\Models\SalesOrder;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * GET /customers/{id}/statement — every movement on a customer's account in a date range, with the totals.
 */
class CustomerStatementTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->customer = Customer::factory()->recycle($this->tenant)->create();
    }

    public function test_it_lists_every_transaction_in_the_range_and_totals_the_invoices_issued_in_it(): void
    {
        $this->actingAsRole('Accountant');

        $invoiceA = $this->invoice(['issued_date' => '2026-11-05', 'total' => 1000, 'paid' => 400, 'returned_total' => 100, 'balance' => 500, 'status' => 'partial']);
        $invoiceB = $this->invoice(['issued_date' => '2026-11-20', 'total' => 600, 'paid' => 0, 'balance' => 600, 'status' => 'outstanding']);
        // Issued before the range: not in the summary, but still owed, and a payment on it inside the range is a transaction.
        $older = $this->invoice(['issued_date' => '2026-09-01', 'total' => 300, 'paid' => 0, 'balance' => 300, 'status' => 'overdue']);
        $this->invoice(['issued_date' => '2026-11-10', 'total' => 200, 'balance' => 0, 'status' => 'void']);

        $this->collection($invoiceA, ['amount' => 400, 'payment_date' => '2026-11-12', 'payment_method_id' => $this->paymentMethodId($this->tenant, 'Bank Transfer'), 'reference' => 'TRX-1']);
        $this->collection($older, ['amount' => 50, 'payment_date' => '2026-11-10']);
        $this->collection($invoiceB, ['amount' => 10, 'payment_date' => '2026-12-02']);

        ReturnRecord::factory()->recycle([$this->tenant, $this->customer, $invoiceA])->create([
            'customer_id' => $this->customer->id, 'invoice_id' => $invoiceA->id, 'amount' => 90, 'tax_amount' => 10, 'return_date' => '2026-11-15',
        ]);
        CustomerCredit::factory()->recycle([$this->tenant, $this->customer])->create(['amount' => 75, 'payment_date' => '2026-11-25']);

        $someoneElse = Customer::factory()->recycle($this->tenant)->create();
        Invoice::factory()->recycle([$this->tenant, $someoneElse])->create(['issued_date' => '2026-11-06']);

        $response = $this->getJson("/api/v1/customers/{$this->customer->id}/statement?from=2026-11-01&to=2026-11-30")
            ->assertOk()
            ->assertJsonPath('data.customer.id', $this->customer->id)
            ->assertJsonPath('data.from', '2026-11-01')
            ->assertJsonPath('data.to', '2026-11-30')
            ->assertJsonPath('data.summary', [
                'invoices_count' => 2,
                'invoiced_total' => '1600.00',
                // 400 on invoice A and 50 on the older invoice, both paid in the range; the 10 paid in December is not.
                'paid_total' => '450.00',
                'returned_total' => '100.00',
                'remaining_total' => '1100.00',
                'outstanding_total' => '1400.00',
                'awaiting_collection_total' => '0.00',
            ])
            ->assertJsonCount(6, 'data.transactions');

        $this->assertSame(
            ['invoice', 'collection', 'collection', 'return', 'invoice', 'credit'],
            array_column($response->json('data.transactions'), 'type'),
        );
        $response
            ->assertJsonPath('data.transactions.0.id', $invoiceA->id)
            ->assertJsonPath('data.transactions.0.debit', '1000.00')
            ->assertJsonPath('data.transactions.0.credit', '0.00')
            ->assertJsonPath('data.transactions.0.status', 'partial')
            ->assertJsonPath('data.transactions.1.invoice_number', $older->number)
            ->assertJsonPath('data.transactions.2.credit', '400.00')
            ->assertJsonPath('data.transactions.2.payment_method.name', 'Bank Transfer')
            ->assertJsonPath('data.transactions.2.reference', 'TRX-1')
            ->assertJsonPath('data.transactions.3.credit', '100.00')
            ->assertJsonPath('data.transactions.3.return_type', 'Sales Return')
            ->assertJsonPath('data.transactions.3.invoice_number', $invoiceA->number)
            ->assertJsonPath('data.transactions.5.credit', '75.00')
            ->assertJsonPath('data.transactions.5.invoice_id', null);
    }

    public function test_a_range_with_nothing_in_it_is_empty_but_still_shows_what_is_owed(): void
    {
        $this->actingAsRole('Accountant');
        $this->invoice(['issued_date' => '2026-09-01', 'total' => 300, 'balance' => 300, 'status' => 'overdue']);

        $this->getJson("/api/v1/customers/{$this->customer->id}/statement?from=2026-11-01&to=2026-11-30")
            ->assertOk()
            ->assertJsonPath('data.summary.invoices_count', 0)
            ->assertJsonPath('data.summary.invoiced_total', '0.00')
            ->assertJsonPath('data.summary.outstanding_total', '300.00')
            ->assertJsonPath('data.transactions', []);
    }

    public function test_the_range_is_required_and_must_run_forwards(): void
    {
        $this->actingAsRole('Accountant');

        $this->getJson("/api/v1/customers/{$this->customer->id}/statement")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['from', 'to']);

        $this->getJson("/api/v1/customers/{$this->customer->id}/statement?from=2026-11-30&to=2026-11-01")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to']);
    }

    public function test_a_role_without_the_permission_is_refused(): void
    {
        $this->actingAsRole('Customer Service');

        $this->getJson("/api/v1/customers/{$this->customer->id}/statement?from=2026-11-01&to=2026-11-30")->assertForbidden();
    }

    public function test_another_companys_customer_is_not_found(): void
    {
        $this->actingAsRole('Accountant');
        $foreign = Customer::factory()->create();

        $this->getJson("/api/v1/customers/{$foreign->id}/statement?from=2026-11-01&to=2026-11-30")->assertNotFound();
    }

    public function test_a_sales_rep_sees_only_their_own_customers_and_the_invoices_of_their_own_orders(): void
    {
        $rep = $this->actingAsRole('Sales Rep');
        $otherRep = User::factory()->recycle($this->tenant)->create();

        $theirCustomer = Customer::factory()->recycle($this->tenant)->create(['sales_rep_id' => $otherRep->id]);
        $this->getJson("/api/v1/customers/{$theirCustomer->id}/statement?from=2026-11-01&to=2026-11-30")->assertForbidden();

        $this->customer->update(['sales_rep_id' => $rep->id]);
        $own = $this->invoiceFromOrderOf($rep, ['issued_date' => '2026-11-05', 'total' => 100, 'balance' => 100]);
        $foreign = $this->invoiceFromOrderOf($otherRep, ['issued_date' => '2026-11-06', 'total' => 900, 'balance' => 900]);
        $this->collection($foreign, ['amount' => 20, 'payment_date' => '2026-11-07']);

        $response = $this->getJson("/api/v1/customers/{$this->customer->id}/statement?from=2026-11-01&to=2026-11-30")
            ->assertOk()
            ->assertJsonPath('data.summary.invoices_count', 1)
            ->assertJsonPath('data.summary.invoiced_total', '100.00')
            ->assertJsonPath('data.summary.paid_total', '0.00')
            ->assertJsonPath('data.summary.outstanding_total', '100.00')
            ->assertJsonCount(1, 'data.transactions');

        $this->assertSame([$own->id], array_column($response->json('data.transactions'), 'id'));
        $this->assertNotContains($foreign->id, array_column($response->json('data.transactions'), 'id'));
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoice(array $attributes = []): Invoice
    {
        return Invoice::factory()->recycle([$this->tenant, $this->customer])->create($attributes);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoiceFromOrderOf(User $rep, array $attributes = []): Invoice
    {
        $order = SalesOrder::factory()->recycle([$this->tenant, $this->customer])->create(['sales_rep_id' => $rep->id]);

        return $this->invoice(['so_id' => $order->id, ...$attributes]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function collection(Invoice $invoice, array $attributes): Collection
    {
        return Collection::factory()->recycle([$this->tenant, $this->customer, $invoice])->create($attributes);
    }
}
