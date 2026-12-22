<?php

namespace Modules\Sales\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\PaymentMethod;
use Modules\Core\Database\Seeders\RolePermissionSeeder;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Modules\CRM\Models\Customer;
use Modules\Sales\Models\Invoice;
use Tests\Concerns\EnsuresLedgerAccounts;
use Tests\TestCase;

/**
 * A collection is paid by one of the company's payment methods, each tied to a chart account. The forms list them at
 * GET /collections/payment-methods and the money is booked to the account of the one chosen; with none named on the
 * quick "collect" call, it is the company's cash method.
 */
class CollectionPaymentMethodsTest extends TestCase
{
    use EnsuresLedgerAccounts, RefreshDatabase;

    private Tenant $tenant;

    private Customer $customer;

    private Account $bank;

    private PaymentMethod $cib;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->ensureLedgerAccounts($this->tenant);
        $this->customer = Customer::factory()->recycle($this->tenant)->create(['balance' => 0]);
        $this->bank = $this->account('1125', 'CIB Bank');
        $this->cib = PaymentMethod::factory()->create(['tenant_id' => $this->tenant->id, 'account_id' => $this->bank->id, 'name' => 'CIB transfer', 'kind' => 'bank_transfer']);
        $this->actingAsRole('Accountant');
    }

    public function test_the_list_is_the_companys_active_methods_each_with_its_account(): void
    {
        PaymentMethod::query()->where('tenant_id', $this->tenant->id)->where('name', 'Other')->update(['active' => false]);
        PaymentMethod::factory()->create(['name' => 'Someone elses']);

        $response = $this->getJson('/api/v1/collections/payment-methods')->assertOk();

        $this->assertSame(['Bank Transfer', 'Cash', 'Cheque', 'CIB transfer', 'Credit Card'], array_column($response->json('data'), 'name'));
        $this->assertSame([false, true, false, false, false], array_column($response->json('data'), 'default'));
        $this->assertSame(['1120', '1110', '1120', '1125', '1120'], array_column(array_column($response->json('data'), 'account'), 'code'));
        $this->assertSame($this->cib->id, $response->json('data.3.id'));
        $this->assertSame('bank_transfer', $response->json('data.3.kind'));
    }

    public function test_collecting_by_a_method_books_the_money_to_its_account_and_names_both(): void
    {
        $invoice = $this->invoice();

        $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 100, 'payment_method_id' => $this->cib->id])
            ->assertCreated()
            ->assertJsonPath('data.payment_method.id', $this->cib->id)
            ->assertJsonPath('data.payment_method.name', 'CIB transfer')
            ->assertJsonPath('data.account.code', '1125');

        $this->assertEquals(100, $this->bank->fresh()->balance);
        $this->assertEquals(0, $this->balanceOf('1120'));
        $this->assertEquals(0, $this->balanceOf('1110'));
    }

    public function test_methods_on_the_same_account_book_to_it_and_keep_their_own_name(): void
    {
        $invoice = $this->invoice();

        $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 20, 'payment_method_id' => $this->paymentMethodId($this->tenant, 'Cheque')])
            ->assertCreated()
            ->assertJsonPath('data.payment_method.name', 'Cheque')
            ->assertJsonPath('data.account.code', '1120');

        $this->assertEquals(20, $this->balanceOf('1120'));
    }

    public function test_collecting_with_no_method_named_uses_the_cash_method(): void
    {
        $invoice = $this->invoice();

        $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 30])
            ->assertCreated()
            ->assertJsonPath('data.payment_method.name', 'Cash')
            ->assertJsonPath('data.account.code', '1110');

        $this->assertEquals(30, $this->balanceOf('1110'));
    }

    public function test_a_method_that_is_retired_unknown_or_another_companys_is_refused(): void
    {
        $invoice = $this->invoice();
        $retired = PaymentMethod::factory()->inactive()->create(['tenant_id' => $this->tenant->id]);
        $foreign = PaymentMethod::factory()->create();

        foreach ([$retired->id, $foreign->id, 'not-a-method'] as $id) {
            $this->postJson("/api/v1/invoices/{$invoice->id}/collect", ['amount' => 10, 'payment_method_id' => $id])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('payment_method_id');
        }

        $this->assertDatabaseCount('collections', 0);
    }

    public function test_the_old_method_and_account_fields_are_ignored(): void
    {
        $invoice = $this->invoice();

        $this->postJson('/api/v1/collections', ['invoice_id' => $invoice->id, 'amount' => 40, 'method' => 'Bank Transfer', 'account_id' => $this->bank->id])
            ->assertCreated()
            ->assertJsonPath('data.account.code', '1110');

        $this->assertEquals(0, $this->bank->fresh()->balance, 'the account named in the old field is ignored; with no method named it is the cash method');
    }

    public function test_a_collection_names_its_payment_method(): void
    {
        $invoice = $this->invoice();

        $this->postJson('/api/v1/collections', ['invoice_id' => $invoice->id, 'amount' => 40, 'payment_method_id' => $this->cib->id])
            ->assertCreated()
            ->assertJsonPath('data.payment_method.name', 'CIB transfer')
            ->assertJsonPath('data.account.code', '1125');
    }

    public function test_a_payment_from_the_customer_is_booked_to_the_methods_account_for_every_invoice_it_settles(): void
    {
        $this->invoice(['due_date' => '2026-01-01']);
        $this->invoice(['due_date' => '2026-02-01']);

        $response = $this->postJson("/api/v1/customers/{$this->customer->id}/collections", ['amount' => 1500, 'payment_method_id' => $this->cib->id])->assertCreated();

        $this->assertCount(2, $response->json('data'));
        $this->assertSame([$this->bank->id, $this->bank->id], array_column(array_column($response->json('data'), 'account'), 'id'));
        $this->assertSame([$this->cib->id, $this->cib->id], array_column(array_column($response->json('data'), 'payment_method'), 'id'));
        $this->assertEquals(1500, $this->bank->fresh()->balance);
    }

    public function test_it_needs_a_login_and_a_user_without_collection_rights_gets_only_names(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/collections/payment-methods')->assertUnauthorized();

        $this->actingAsRole('Warehouse Employee');

        $response = $this->getJson('/api/v1/collections/payment-methods')->assertOk();

        $this->assertSame(['id', 'name'], array_keys($response->json('data.0')));
        $this->assertContains('Cash', array_column($response->json('data'), 'name'));
    }

    private function account(string $code, string $name): Account
    {
        return Account::factory()->recycle($this->tenant)->create(['code' => $code, 'name' => $name, 'type' => 'Asset', 'level' => 3]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invoice(array $attributes = []): Invoice
    {
        return Invoice::factory()->recycle([$this->tenant, $this->customer])->create($attributes + ['subtotal' => 1000, 'tax_amount' => 0, 'total' => 1000, 'balance' => 1000]);
    }

    private function balanceOf(string $code): float
    {
        return (float) Account::query()->where('tenant_id', $this->tenant->id)->where('code', $code)->value('balance');
    }

    private function actingAsRole(string $role): User
    {
        $user = User::factory()->recycle($this->tenant)->create();
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
