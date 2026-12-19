<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\Invoice;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * Collecting an invoice without typing the payment out: POST /invoices/{id}/collect takes what is still owed, and a
 * collection entered by customer must name one of that customer's invoices.
 */
class InvoiceCollectTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['balance' => 300]);
        $this->ensureLedgerAccounts($this->tenant);
        $this->actingAsRole('Accountant');
    }

    public function test_collect_pays_the_remaining_balance_in_cash_by_default(): void
    {
        $this->travelTo('2026-12-10 09:00:00');
        $invoice = $this->invoice(['total' => 400, 'paid' => 100, 'balance' => 300, 'status' => 'partial']);

        $this->postJson("/api/v1/invoices/{$invoice->id}/collect")
            ->assertCreated()
            ->assertJsonPath('data.amount', '300.00')
            ->assertJsonPath('data.payment_method.name', 'Cash')
            ->assertJsonPath('data.payment_date', '2026-12-10')
            ->assertJsonPath('data.invoice.id', $invoice->id);

        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'status' => 'paid', 'balance' => '0.00', 'paid' => '400.00']);
        $this->assertSame('0.00', $this->customer->fresh()->balance);
    }

    public function test_collect_accepts_a_partial_amount_with_its_own_method_reference_and_date(): void
    {
        $invoice = $this->invoice(['total' => 500, 'balance' => 500]);

        $this->postJson("/api/v1/invoices/{$invoice->id}/collect", [
            'amount' => 120, 'payment_method_id' => $this->paymentMethodId($this->tenant, 'Bank Transfer'), 'reference' => 'TRX-9', 'payment_date' => '2026-12-01', 'notes' => 'first part',
        ])
            ->assertCreated()
            ->assertJsonPath('data.amount', '120.00')
            ->assertJsonPath('data.payment_method.name', 'Bank Transfer')
            ->assertJsonPath('data.reference', 'TRX-9')
            ->assertJsonPath('data.payment_date', '2026-12-01');

        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'status' => 'partial', 'balance' => '380.00']);
    }

    public function test_collect_on_a_paid_invoice_is_rejected(): void
    {
        $invoice = $this->invoice(['total' => 500, 'paid' => 500, 'balance' => 0, 'status' => 'paid']);

        $this->postJson("/api/v1/invoices/{$invoice->id}/collect")->assertUnprocessable();

        $this->assertDatabaseCount('collections', 0);
    }

    public function test_collect_for_more_than_the_balance_is_rejected(): void
    {
        $invoice = $this->invoice(['total' => 500, 'balance' => 500]);

        $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 500.01])->assertUnprocessable();

        $this->assertDatabaseHas('invoices', ['id' => $invoice->id, 'balance' => '500.00']);
    }

    public function test_collect_needs_the_permission_to_create_collections(): void
    {
        $invoice = $this->invoice();
        $this->actingAsRole('Auditor');

        $this->postJson("/api/v1/invoices/{$invoice->id}/collect")->assertForbidden();
    }

    public function test_another_companys_invoice_cannot_be_collected(): void
    {
        $foreign = Invoice::factory()->create();

        $this->postJson("/api/v1/invoices/{$foreign->id}/collect")->assertNotFound();
    }

    public function test_a_collection_names_the_customer_and_one_of_that_customers_invoices(): void
    {
        $invoice = $this->invoice(['total' => 200, 'balance' => 200]);

        $this->postJson('/api/v1/collections', ['customer_id' => $this->customer->id, 'invoice_id' => $invoice->id, 'amount' => 200, 'payment_method_id' => $this->paymentMethodId($this->tenant)])
            ->assertCreated()
            ->assertJsonPath('data.customer.id', $this->customer->id);
    }

    public function test_a_collection_for_an_invoice_of_another_customer_is_rejected(): void
    {
        $someoneElse = Customer::factory()->recycle($this->tenant)->create();
        $invoice = $this->invoice(['total' => 200, 'balance' => 200]);

        $this->postJson('/api/v1/collections', ['customer_id' => $someoneElse->id, 'invoice_id' => $invoice->id, 'amount' => 200, 'payment_method_id' => $this->paymentMethodId($this->tenant)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['invoice_id']);

        $this->assertDatabaseCount('collections', 0);
    }

    public function test_a_customers_open_invoices_lists_only_those_that_still_owe_something(): void
    {
        $owing = $this->invoice(['status' => 'outstanding']);
        $partial = $this->invoice(['status' => 'partial', 'paid' => 400, 'balance' => 600]);
        $overdue = $this->invoice(['status' => 'overdue']);
        $this->invoice(['status' => 'paid', 'paid' => 1000, 'balance' => 0]);
        $this->invoice(['status' => 'void', 'balance' => 0]);

        $ids = collect($this->getJson("/api/v1/customers/{$this->customer->id}/open-invoices")->assertOk()->json('data'))->pluck('id');

        $this->assertEqualsCanonicalizing([$owing->id, $partial->id, $overdue->id], $ids->all());
    }

    public function test_a_customers_open_invoices_come_oldest_due_date_first_and_undated_last(): void
    {
        $later = $this->invoice(['due_date' => '2026-03-01']);
        $undated = $this->invoice(['due_date' => null]);
        $earlier = $this->invoice(['due_date' => '2026-01-01']);

        $ids = collect($this->getJson("/api/v1/customers/{$this->customer->id}/open-invoices")->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$earlier->id, $later->id, $undated->id], $ids);
    }

    public function test_a_customers_open_invoices_need_the_permission_to_create_collections(): void
    {
        $this->actingAsRole('Auditor');

        $this->getJson("/api/v1/customers/{$this->customer->id}/open-invoices")->assertForbidden();
    }

    public function test_an_invoice_lists_its_collections(): void
    {
        $invoice = $this->invoice(['total' => 500, 'balance' => 500]);
        $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 100, 'payment_method_id' => $this->paymentMethodId($this->tenant, 'Cheque')])->assertCreated();
        $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 150])->assertCreated();

        $response = $this->getJson("/api/v1/invoices/{$invoice->id}")->assertOk()->assertJsonCount(2, 'data.collections');

        $this->assertEqualsCanonicalizing(['100.00', '150.00'], array_column($response->json('data.collections'), 'amount'));
        $this->assertEqualsCanonicalizing(['Cheque', 'Cash'], array_map(fn (array $collection) => $collection['payment_method']['name'], $response->json('data.collections')));
    }

    public function test_collections_can_be_searched_by_their_invoice_number(): void
    {
        $wanted = $this->invoice();
        $other = $this->invoice();
        Collection::factory()->recycle([$this->tenant, $this->customer, $wanted])->create(['amount' => 10]);
        Collection::factory()->recycle([$this->tenant, $this->customer, $other])->create(['amount' => 20]);

        $this->getJson('/api/v1/collections?search='.$wanted->number)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invoice.id', $wanted->id);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoice(array $attributes = []): Invoice
    {
        return Invoice::factory()->recycle([$this->tenant, $this->customer])->create($attributes);
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
