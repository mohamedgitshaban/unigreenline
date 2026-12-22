<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Notification;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\Collection;
use Modules\Sales\Models\Invoice;
use Modules\Sales\Models\SalesOrder;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * What a sales rep collects is only a request until finance confirms it received the money: the invoice is settled at
 * once, but the money sits in "Collections Held by Sales Reps" (1130), on the rep's balance, instead of in cash or bank.
 * Finance confirms to move it where the customer paid, or rejects to undo the collection. Collections made by finance
 * themselves need no confirmation.
 */
class CollectionConfirmationTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Customer $customer;

    private User $rep;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['balance' => 1000]);
        $this->rep = $this->user('Sales Rep');
        $this->invoice = $this->invoiceOwnedBy($this->rep);
    }

    public function test_a_sales_reps_collection_is_pending_and_the_money_is_held_instead_of_banked(): void
    {
        Sanctum::actingAs($this->rep);

        $this->collect($this->invoice, 400, 'Bank Transfer')
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.confirmed_at', null)
            ->assertJsonPath('data.collected_by.id', $this->rep->id);

        $this->assertSame('400.00', $this->balance('1130'));
        $this->assertSame('0.00', $this->balance('1120'), 'the bank has not received it');
        $this->assertSame('-400.00', $this->balance('1200'));
        $invoice = $this->invoice->fresh();
        $this->assertSame('400.00', $invoice->paid);
        $this->assertSame('600.00', $invoice->balance);
        $this->assertSame('partial', $invoice->status);
        $this->assertSame('600.00', $this->customer->fresh()->balance);
    }

    #[TestWith(['Accountant'])]
    #[TestWith(['Administrator'])]
    public function test_a_collection_made_by_finance_needs_no_confirmation(string $role): void
    {
        Sanctum::actingAs($this->user($role));

        $this->collect($this->invoice, 400, 'Bank Transfer')
            ->assertCreated()
            ->assertJsonPath('data.status', 'confirmed');

        $this->assertSame('0.00', $this->balance('1130'));
        $this->assertSame('400.00', $this->balance('1120'));
    }

    public function test_finance_confirming_moves_the_money_to_where_the_customer_paid(): void
    {
        $collectionId = $this->repCollects(400, 'Bank Transfer');
        $accountant = $this->user('Accountant');
        Sanctum::actingAs($accountant);

        $this->postJson("/api/v1/collections/{$collectionId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.confirmed_by.id', $accountant->id);

        $this->assertNotNull(Collection::query()->findOrFail($collectionId)->confirmed_at);
        $this->assertSame('0.00', $this->balance('1130'));
        $this->assertSame('400.00', $this->balance('1120'));
        $number = Collection::query()->findOrFail($collectionId)->number;
        $this->assertDatabaseHas('journal_entries', [
            'ref' => $collectionId, 'ref_type' => 'collection', 'description' => "Collection {$number} confirmed received by finance",
            'description_key' => 'accounting.journal.collection_confirmed',
        ]);
    }

    public function test_the_sales_team_cannot_confirm_or_reject_their_own_collections(): void
    {
        $collectionId = $this->repCollects(400);
        Sanctum::actingAs($this->user('Sales Manager'));

        $this->postJson("/api/v1/collections/{$collectionId}/confirm")->assertForbidden();
        Sanctum::actingAs($this->rep);
        $this->postJson("/api/v1/collections/{$collectionId}/confirm")->assertForbidden();
        $this->postJson("/api/v1/collections/{$collectionId}/reject", ['reason' => 'Not mine'])->assertForbidden();

        $this->assertSame('pending', Collection::query()->findOrFail($collectionId)->status);
    }

    public function test_only_a_pending_collection_can_be_confirmed_or_rejected(): void
    {
        $collectionId = $this->repCollects(400);
        Sanctum::actingAs($this->user('Accountant'));
        $this->postJson("/api/v1/collections/{$collectionId}/confirm")->assertOk();

        $this->postJson("/api/v1/collections/{$collectionId}/confirm")
            ->assertUnprocessable()->assertJsonPath('message', 'Only a pending collection can be confirmed or rejected.');
        $this->postJson("/api/v1/collections/{$collectionId}/reject", ['reason' => 'Too late'])->assertUnprocessable();
        $this->assertSame('400.00', $this->balance('1110'));
    }

    public function test_rejecting_undoes_the_collection_everywhere(): void
    {
        $collectionId = $this->repCollects(400, 'Bank Transfer');
        $accountant = $this->user('Accountant');
        Sanctum::actingAs($accountant);

        $this->postJson("/api/v1/collections/{$collectionId}/reject", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/collections/{$collectionId}/reject", ['reason' => 'The rep never handed it in'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'The rep never handed it in')
            ->assertJsonPath('data.rejected_by.id', $accountant->id);

        $invoice = $this->invoice->fresh();
        $this->assertSame('0.00', $invoice->paid);
        $this->assertSame('1000.00', $invoice->balance);
        $this->assertSame('outstanding', $invoice->status);
        $this->assertSame('1000.00', $this->customer->fresh()->balance, 'what the customer owes is back');
        $this->assertSame('0.00', $this->balance('1130'));
        $this->assertSame('0.00', $this->balance('1200'));
        $this->assertSame('0.00', $this->balance('1120'));
        $this->postJson("/api/v1/collections/{$collectionId}/confirm")->assertUnprocessable();
        $this->assertDatabaseHas('journal_entries', ['ref' => $collectionId, 'description_key' => 'accounting.journal.collection_rejected']);
    }

    public function test_rejecting_a_collection_on_a_cash_invoice_leaves_the_customers_credit_balance_alone(): void
    {
        $cashInvoice = $this->invoiceOwnedBy($this->rep, ['payment_method_id' => $this->paymentMethodId($this->tenant)]);
        Sanctum::actingAs($this->rep);
        $collectionId = $this->collect($cashInvoice, 1000)->assertCreated()->json('data.id');
        $this->assertSame('1000.00', $this->customer->fresh()->balance, 'a cash invoice never raised it');
        Sanctum::actingAs($this->user('Accountant'));

        $this->postJson("/api/v1/collections/{$collectionId}/reject", ['reason' => 'Bounced'])->assertOk();

        $this->assertSame('1000.00', $this->customer->fresh()->balance);
        $this->assertSame('1000.00', $cashInvoice->fresh()->balance);
    }

    public function test_what_each_rep_holds_is_their_balance_until_finance_confirms(): void
    {
        $otherRep = $this->user('Sales Rep');
        $first = $this->repCollects(300);
        $second = $this->repCollects(200);
        Sanctum::actingAs($otherRep);
        $this->collect($this->invoiceOwnedBy($otherRep), 150)->assertCreated();
        Sanctum::actingAs($this->user('Accountant'));
        $this->postJson("/api/v1/collections/{$second}/confirm")->assertOk();

        $held = $this->getJson('/api/v1/collections/held')
            ->assertOk()
            ->assertJsonPath('total', '450.00')
            ->assertJsonCount(2, 'data');
        $this->assertSame(
            [$this->rep->id => '300.00', $otherRep->id => '150.00'],
            collect($held->json('data'))->mapWithKeys(fn (array $row) => [$row['collected_by']['id'] => $row['total']])->all(),
        );
        $this->assertSame([1, 1], collect($held->json('data'))->pluck('collections_count')->all());

        Sanctum::actingAs($this->rep);
        $this->getJson('/api/v1/collections/held')
            ->assertOk()
            ->assertJsonPath('total', '300.00')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.collected_by.id', $this->rep->id);
        $this->assertSame('pending', Collection::query()->findOrFail($first)->status);
    }

    public function test_pending_collections_can_be_listed_by_status(): void
    {
        $pending = $this->repCollects(300);
        Sanctum::actingAs($this->user('Accountant'));
        $this->collect($this->invoiceOwnedBy($this->rep), 100)->assertCreated();

        $this->getJson('/api/v1/collections?filter[status]=pending')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $pending);
    }

    public function test_finance_is_asked_to_confirm_and_the_rep_is_not(): void
    {
        $accountant = $this->user('Accountant');
        $collectionId = $this->repCollects(400);

        $this->assertDatabaseHas('notifications', ['user_id' => $accountant->id, 'type' => 'collection.pending', 'link_id' => $collectionId]);
        $this->assertDatabaseMissing('notifications', ['user_id' => $this->rep->id, 'type' => 'collection.pending']);

        Sanctum::actingAs($accountant);
        $this->collect($this->invoiceOwnedBy($this->rep), 100)->assertCreated();
        $this->assertSame(1, Notification::query()->where('user_id', $accountant->id)->where('type', 'collection.pending')->count(), 'finance\'s own collection asks nobody');
    }

    public function test_a_customer_payment_taken_by_a_rep_is_pending_on_each_invoice_it_pays(): void
    {
        $this->customer->update(['sales_rep_id' => $this->rep->id]);
        $second = $this->invoiceOwnedBy($this->rep, ['total' => 500, 'balance' => 500, 'due_date' => now()->addDays(60)->toDateString()]);
        Sanctum::actingAs($this->rep);

        $this->postJson("/api/v1/customers/{$this->customer->id}/collections", ['amount' => 1200])->assertCreated();

        $this->assertSame(2, Collection::query()->where('status', 'pending')->count());
        $this->assertSame('1200.00', $this->balance('1130'));
        $this->assertSame('0.00', $this->balance('1110'));
        $this->assertSame('paid', $this->invoice->fresh()->status);
        $this->assertSame('300.00', $second->fresh()->balance);
    }

    private function user(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invoiceOwnedBy(User $rep, array $overrides = []): Invoice
    {
        $order = SalesOrder::factory()->recycle([$this->tenant, $this->customer])->create(['sales_rep_id' => $rep->id]);

        return Invoice::factory()->recycle([$this->tenant, $this->customer])->create($overrides + [
            'so_id' => $order->id, 'total' => 1000, 'balance' => 1000, 'paid' => 0,
        ]);
    }

    private function collect(Invoice $invoice, float $amount, string $method = 'Cash'): TestResponse
    {
        return $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => $amount, 'payment_method_id' => $this->paymentMethodId($this->tenant, $method)]);
    }

    private function repCollects(float $amount, string $method = 'Cash'): string
    {
        Sanctum::actingAs($this->rep);

        return $this->collect($this->invoiceOwnedBy($this->rep), $amount, $method)->assertCreated()->json('data.id');
    }

    private function balance(string $code): string
    {
        return Account::query()->where('tenant_id', $this->tenant->id)->where('code', $code)->firstOrFail()->balance;
    }
}
